<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025, revisión de seguridad M3 (2026-11-27): defensa en profundidad de
 * la pertenencia, además de la que ya hacen el servicio y la policy.
 *
 *   - `waste_treatment_executions_consistency` (BEFORE INSERT OR UPDATE): la
 *     sede es de `organization_id`; la habilitación coincide en organización,
 *     sede y tratamiento; en un UPDATE, `organization_id`, `branch_id`,
 *     `treatment_id` y `branch_treatment_id` no cambian.
 *   - Entradas: además de la línea confirmada, su grupo es del mismo gestor
 *     que el tratamiento (`g.gestor_organization_id = e.organization_id`) y su
 *     recepción es PLATFORM. También al cambiar de tratamiento.
 *   - Cierres: la línea es del gestor que cierra (`organization_id`) y de una
 *     recepción PLATFORM, y el tratamiento finalizado previo es de ese gestor.
 *
 * Rollback: vuelve a las funciones de `2026_11_29_000004`/`000005`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION waste_treatment_line_of_gestor(p_line_id bigint, p_organization_id bigint) RETURNS boolean AS $$
                SELECT EXISTS (
                    SELECT 1 FROM weight_distribution_lines l
                    JOIN weight_distributions d ON d.id = l.weight_distribution_id
                    JOIN unload_reception_group_items gi ON gi.id = l.unload_reception_group_item_id
                    JOIN unload_reception_groups g ON g.id = gi.unload_reception_group_id
                    JOIN unload_receptions r ON r.id = g.unload_reception_id
                    WHERE l.id = p_line_id
                      AND d.confirmed_at IS NOT NULL
                      AND (to_jsonb(d) ->> 'annulled_at') IS NULL
                      AND r.mode = 'PLATFORM'
                      AND g.gestor_organization_id = p_organization_id
                );
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION waste_treatment_executions_consistency() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'UPDATE' AND (
                    NEW.organization_id IS DISTINCT FROM OLD.organization_id
                    OR NEW.branch_id IS DISTINCT FROM OLD.branch_id
                    OR NEW.treatment_id IS DISTINCT FROM OLD.treatment_id
                    OR NEW.branch_treatment_id IS DISTINCT FROM OLD.branch_treatment_id
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_executions: la organización, la sede, el tratamiento y la habilitación no cambian (spec 025, M3)';
                END IF;

                IF NOT EXISTS (SELECT 1 FROM branches b WHERE b.id = NEW.branch_id AND b.organization_id = NEW.organization_id) THEN
                    RAISE EXCEPTION 'waste_treatment_executions: la sede no es de la organización del tratamiento (spec 025, M3)';
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM branch_treatments bt
                    WHERE bt.id = NEW.branch_treatment_id
                      AND bt.organization_id = NEW.organization_id
                      AND bt.branch_id = NEW.branch_id
                      AND bt.treatment_id = NEW.treatment_id
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_executions: la habilitación no coincide con la organización, la sede y el tratamiento (spec 025, M3)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER waste_treatment_executions_consistency
                BEFORE INSERT OR UPDATE ON waste_treatment_executions
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_executions_consistency();

            CREATE OR REPLACE FUNCTION waste_treatment_execution_inputs_confirmed_line() RETURNS trigger AS $$
            BEGIN
                IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                    RAISE EXCEPTION 'waste_treatment_execution_inputs: la entrada exige una línea de una distribución confirmada no anulada (spec 025, R1)';
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM weight_distribution_lines l
                    JOIN unload_reception_group_items gi ON gi.id = l.unload_reception_group_item_id
                    JOIN unload_reception_groups g ON g.id = gi.unload_reception_group_id
                    JOIN unload_receptions r ON r.id = g.unload_reception_id
                    WHERE l.id = NEW.weight_distribution_line_id AND r.mode = 'PLATFORM'
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_execution_inputs: la línea debe ser de una recepción PLATFORM (spec 025, M3)';
                END IF;

                IF NOT waste_treatment_line_of_gestor(
                    NEW.weight_distribution_line_id,
                    (SELECT e.organization_id FROM waste_treatment_executions e WHERE e.id = NEW.waste_treatment_execution_id)
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_execution_inputs: la línea debe ser del mismo gestor que el tratamiento (spec 025, M3)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS waste_treatment_execution_inputs_confirmed_line ON waste_treatment_execution_inputs;
            CREATE TRIGGER waste_treatment_execution_inputs_confirmed_line
                BEFORE INSERT OR UPDATE OF weight_distribution_line_id, waste_treatment_execution_id ON waste_treatment_execution_inputs
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_execution_inputs_confirmed_line();

            CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre de saldo es de solo inserción (spec 025, FR-010)';
                END IF;

                IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre exige una línea de una distribución confirmada no anulada (spec 025, R1)';
                END IF;

                IF NOT waste_treatment_line_of_gestor(NEW.weight_distribution_line_id, NEW.organization_id) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: la línea debe ser de una recepción PLATFORM del mismo gestor que cierra (spec 025, M3)';
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.weight_distribution_line_id = NEW.weight_distribution_line_id
                      AND e.finalized_at IS NOT NULL
                      AND e.organization_id = NEW.organization_id
                      AND i.quantity_kg > 0
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el residuo debe tener al menos un tratamiento finalizado antes de cerrar el saldo (spec 025, FR-010)';
                END IF;

                IF waste_treatment_line_overflow(NEW.weight_distribution_line_id, NEW.quantity_kg, NULL) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: lo cerrado supera lo distribuido del residuo (spec 025, FR-005, FR-010)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS waste_treatment_executions_consistency ON waste_treatment_executions;
            DROP FUNCTION IF EXISTS waste_treatment_executions_consistency();

            CREATE OR REPLACE FUNCTION waste_treatment_execution_inputs_confirmed_line() RETURNS trigger AS $$
            BEGIN
                IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                    RAISE EXCEPTION 'waste_treatment_execution_inputs: la entrada exige una línea de una distribución confirmada no anulada (spec 025, R1)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER IF EXISTS waste_treatment_execution_inputs_confirmed_line ON waste_treatment_execution_inputs;
            CREATE TRIGGER waste_treatment_execution_inputs_confirmed_line
                BEFORE INSERT OR UPDATE OF weight_distribution_line_id ON waste_treatment_execution_inputs
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_execution_inputs_confirmed_line();
        SQL);

        (require __DIR__.'/2026_11_29_000005_balance_closure_requires_finalized_treatment.php')->up();

        DB::unprepared('DROP FUNCTION IF EXISTS waste_treatment_line_of_gestor(bigint, bigint);');
    }
};
