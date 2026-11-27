<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (decisión 3 del usuario, 2026-11-27; FR-010): el cierre de saldo
 * exige que la línea tenga al menos un tratamiento FINALIZADO con cantidad
 * mayor que 0, para que todo residuo certificado tenga fechas y método
 * reales. Defensa en profundidad de `TreatmentExecutionService::
 * closeBalance()` (422 `NO_TREATMENT_YET`): reemplaza la función del
 * trigger `waste_treatment_balance_closures_guard` (2026_11_29_000004).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(self::guard(withTreatmentCheck: true));
    }

    public function down(): void
    {
        DB::unprepared(self::guard(withTreatmentCheck: false));
    }

    private static function guard(bool $withTreatmentCheck): string
    {
        $treatmentCheck = $withTreatmentCheck ? <<<'SQL'
                IF NOT EXISTS (
                    SELECT 1 FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.weight_distribution_line_id = NEW.weight_distribution_line_id
                      AND e.finalized_at IS NOT NULL
                      AND i.quantity_kg > 0
                ) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el residuo debe tener al menos un tratamiento finalizado antes de cerrar el saldo (spec 025, FR-010)';
                END IF;
SQL : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_guard() RETURNS trigger AS \$\$
            BEGIN
                IF TG_OP <> 'INSERT' THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre de saldo es de solo inserción (spec 025, FR-010)';
                END IF;

                IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre exige una línea de una distribución confirmada no anulada (spec 025, R1)';
                END IF;
        {$treatmentCheck}
                IF waste_treatment_line_overflow(NEW.weight_distribution_line_id, NEW.quantity_kg, NULL) THEN
                    RAISE EXCEPTION 'waste_treatment_balance_closures: lo cerrado supera lo distribuido del residuo (spec 025, FR-005, FR-010)';
                END IF;

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;
        SQL;
    }
};
