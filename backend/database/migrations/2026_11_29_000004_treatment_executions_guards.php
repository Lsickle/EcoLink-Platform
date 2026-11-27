<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T003; research R2, R4 y R6; FR-005, FR-008, FR-010, FR-013;
 * RN-TRT-026, RN-TRT-037, RN-067, SC-002, SC-004). Defensa en profundidad de
 * `TreatmentExecutionService` (que bloquea las líneas `FOR UPDATE`):
 *
 *   - `waste_treatment_executions_guard`: sin DELETE; finalizado o anulado no
 *     cambia; al finalizar, ninguna línea queda con más tratado (finalizado) +
 *     cerrado que lo distribuido.
 *   - `waste_treatment_children_guard` (entradas, subproductos y evidencias):
 *     no cambian si el tratamiento está finalizado o anulado.
 *   - `waste_treatment_execution_inputs_confirmed_line`: solo líneas de una
 *     distribución confirmada y no anulada (R1).
 *   - `waste_treatment_balance_closures_guard`: solo inserción, sobre una
 *     línea confirmada y dentro de su saldo.
 *   - `weight_distributions_with_treatments`: una distribución no pasa a
 *     anulada si alguna línea tiene un tratamiento no anulado o un cierre de
 *     saldo (FR-013, R4). Lee `annulled_at` por `to_jsonb`, como la spec 021.
 *   - `document_sequences` admite `TREATMENT_EXECUTION` (`TRT-`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD','CONCILIATION','CERTIFICATE','TREATMENT_EXECUTION'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION waste_treatment_line_overflow(p_line_id bigint, p_extra numeric, p_exclude_execution bigint) RETURNS boolean AS $$
                SELECT COALESCE((
                    SELECT SUM(i.quantity_kg)
                    FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.weight_distribution_line_id = p_line_id
                      AND e.finalized_at IS NOT NULL
                      AND e.id IS DISTINCT FROM p_exclude_execution
                ), 0)
                + COALESCE((SELECT c.quantity_kg FROM waste_treatment_balance_closures c WHERE c.weight_distribution_line_id = p_line_id), 0)
                + p_extra
                > COALESCE((SELECT l.quantity_kg FROM weight_distribution_lines l WHERE l.id = p_line_id), 0);
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION waste_treatment_executions_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'waste_treatment_executions: no se borra un tratamiento; se anula con motivo (spec 025, FR-008)';
                END IF;

                IF OLD.finalized_at IS NOT NULL OR OLD.cancelled_at IS NOT NULL THEN
                    RAISE EXCEPTION 'waste_treatment_executions: el tratamiento finalizado o anulado no cambia (spec 025, FR-008, RN-TRT-026)';
                END IF;

                IF NEW.finalized_at IS NOT NULL AND EXISTS (
                    SELECT 1 FROM waste_treatment_execution_inputs i
                    WHERE i.waste_treatment_execution_id = NEW.id
                      AND waste_treatment_line_overflow(i.weight_distribution_line_id, i.quantity_kg, NEW.id)
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_executions: lo tratado supera lo distribuido de un residuo (spec 025, FR-005, RN-067)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER waste_treatment_executions_guard
                BEFORE UPDATE OR DELETE ON waste_treatment_executions
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_executions_guard();

            CREATE OR REPLACE FUNCTION waste_treatment_children_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') AND EXISTS (
                    SELECT 1 FROM waste_treatment_executions e
                    WHERE e.id = OLD.waste_treatment_execution_id AND (e.finalized_at IS NOT NULL OR e.cancelled_at IS NOT NULL)
                ) THEN
                    RAISE EXCEPTION '%: el tratamiento finalizado o anulado no cambia (spec 025, FR-008)', TG_TABLE_NAME;
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') AND EXISTS (
                    SELECT 1 FROM waste_treatment_executions e
                    WHERE e.id = NEW.waste_treatment_execution_id AND (e.finalized_at IS NOT NULL OR e.cancelled_at IS NOT NULL)
                ) THEN
                    RAISE EXCEPTION '%: el tratamiento finalizado o anulado no cambia (spec 025, FR-008)', TG_TABLE_NAME;
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER waste_treatment_execution_inputs_frozen
                BEFORE INSERT OR UPDATE OR DELETE ON waste_treatment_execution_inputs
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_children_guard();
            CREATE TRIGGER waste_treatment_outputs_frozen
                BEFORE INSERT OR UPDATE OR DELETE ON waste_treatment_outputs
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_children_guard();
            CREATE TRIGGER waste_treatment_execution_files_frozen
                BEFORE INSERT OR UPDATE OR DELETE ON waste_treatment_execution_files
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_children_guard();

            CREATE OR REPLACE FUNCTION waste_treatment_line_is_confirmed(p_line_id bigint) RETURNS boolean AS $$
                SELECT EXISTS (
                    SELECT 1 FROM weight_distribution_lines l
                    JOIN weight_distributions d ON d.id = l.weight_distribution_id
                    WHERE l.id = p_line_id
                      AND d.confirmed_at IS NOT NULL
                      AND (to_jsonb(d) ->> 'annulled_at') IS NULL
                );
            $$ LANGUAGE sql STABLE;

            CREATE OR REPLACE FUNCTION waste_treatment_execution_inputs_confirmed_line() RETURNS trigger AS $$
            BEGIN
                IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                    RAISE EXCEPTION 'waste_treatment_execution_inputs: la entrada exige una línea de una distribución confirmada no anulada (spec 025, R1)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER waste_treatment_execution_inputs_confirmed_line
                BEFORE INSERT OR UPDATE OF weight_distribution_line_id ON waste_treatment_execution_inputs
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_execution_inputs_confirmed_line();

            CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre de saldo es de solo inserción (spec 025, FR-010)';
                END IF;

                IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre exige una línea de una distribución confirmada no anulada (spec 025, R1)';
                END IF;

                IF waste_treatment_line_overflow(NEW.weight_distribution_line_id, NEW.quantity_kg, NULL) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: lo cerrado supera lo distribuido del residuo (spec 025, FR-005, FR-010)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER waste_treatment_balance_closures_guard
                BEFORE INSERT OR UPDATE OR DELETE ON waste_treatment_balance_closures
                FOR EACH ROW EXECUTE FUNCTION waste_treatment_balance_closures_guard();

            CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_no_truncate() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre de saldo es de solo inserción (spec 025, FR-010)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER waste_treatment_balance_closures_no_truncate
                BEFORE TRUNCATE ON waste_treatment_balance_closures
                FOR EACH STATEMENT EXECUTE FUNCTION waste_treatment_balance_closures_no_truncate();

            CREATE OR REPLACE FUNCTION weight_distributions_with_treatments() RETURNS trigger AS $$
            BEGIN
                IF (to_jsonb(OLD) ->> 'annulled_at') IS NULL AND (to_jsonb(NEW) ->> 'annulled_at') IS NOT NULL AND (
                    EXISTS (
                        SELECT 1
                        FROM weight_distribution_lines l
                        JOIN waste_treatment_execution_inputs i ON i.weight_distribution_line_id = l.id
                        JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                        WHERE l.weight_distribution_id = NEW.id AND e.cancelled_at IS NULL
                    ) OR EXISTS (
                        SELECT 1
                        FROM weight_distribution_lines l
                        JOIN waste_treatment_balance_closures c ON c.weight_distribution_line_id = l.id
                        WHERE l.weight_distribution_id = NEW.id
                    )
                ) THEN
                    RAISE EXCEPTION 'weight_distributions: la distribución tiene tratamientos registrados; no se puede anular (spec 025, FR-013)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER weight_distributions_with_treatments
                BEFORE UPDATE ON weight_distributions
                FOR EACH ROW EXECUTE FUNCTION weight_distributions_with_treatments();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS weight_distributions_with_treatments ON weight_distributions;
            DROP FUNCTION IF EXISTS weight_distributions_with_treatments();
            DROP TRIGGER IF EXISTS waste_treatment_balance_closures_no_truncate ON waste_treatment_balance_closures;
            DROP FUNCTION IF EXISTS waste_treatment_balance_closures_no_truncate();
            DROP TRIGGER IF EXISTS waste_treatment_balance_closures_guard ON waste_treatment_balance_closures;
            DROP FUNCTION IF EXISTS waste_treatment_balance_closures_guard();
            DROP TRIGGER IF EXISTS waste_treatment_execution_inputs_confirmed_line ON waste_treatment_execution_inputs;
            DROP FUNCTION IF EXISTS waste_treatment_execution_inputs_confirmed_line();
            DROP FUNCTION IF EXISTS waste_treatment_line_is_confirmed(bigint);
            DROP TRIGGER IF EXISTS waste_treatment_execution_files_frozen ON waste_treatment_execution_files;
            DROP TRIGGER IF EXISTS waste_treatment_outputs_frozen ON waste_treatment_outputs;
            DROP TRIGGER IF EXISTS waste_treatment_execution_inputs_frozen ON waste_treatment_execution_inputs;
            DROP FUNCTION IF EXISTS waste_treatment_children_guard();
            DROP TRIGGER IF EXISTS waste_treatment_executions_guard ON waste_treatment_executions;
            DROP FUNCTION IF EXISTS waste_treatment_executions_guard();
            DROP FUNCTION IF EXISTS waste_treatment_line_overflow(bigint, numeric, bigint);
        SQL);

        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD','CONCILIATION','CERTIFICATE')) NOT VALID");
    }
};
