<?php

namespace App\Services\Treatments;

use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T007; FR-001, FR-005, FR-010; research R1 y R6; RN-TRT-015,
 * RN-067): saldo de cada residuo distribuido (línea de distribución de pesos).
 *
 *   - distribuido = `weight_distribution_lines.quantity_kg`;
 *   - tratado = Σ entradas de tratamientos FINALIZADOS;
 *   - comprometido = Σ entradas de tratamientos pendientes o en proceso (no
 *     descuenta, pero no se puede asignar a otro tratamiento);
 *   - cerrado = cierre de saldo (`waste_treatment_balance_closures`);
 *   - saldo = distribuido − tratado − cerrado;
 *   - disponible = saldo − comprometido (lo que todavía se puede asignar).
 *
 * `$excludeExecutionId` saca del comprometido al tratamiento que se está
 * validando (su propia cantidad no compite consigo misma). Una consulta
 * agregada para todas las líneas, sin N+1. Cantidades en gramos con bcmath.
 */
final class TreatmentBalance
{
    /**
     * @param  list<int>  $lineIds
     * @return array<int, array{distributed_kg: string, treated_kg: string, committed_kg: string, closed_kg: string, balance_kg: string, available_kg: string}>
     */
    public static function forLines(array $lineIds, ?int $excludeExecutionId = null): array
    {
        if ($lineIds === []) {
            return [];
        }

        $rows = DB::table('weight_distribution_lines as l')
            ->leftJoin('waste_treatment_balance_closures as c', 'c.weight_distribution_line_id', '=', 'l.id')
            ->whereIn('l.id', array_values(array_unique($lineIds)))
            ->select([
                'l.id',
                DB::raw('COALESCE(l.quantity_kg, 0) as distributed_kg'),
                DB::raw('COALESCE(c.quantity_kg, 0) as closed_kg'),
                DB::raw('(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.weight_distribution_line_id = l.id AND e.finalized_at IS NOT NULL) as treated_kg'),
                DB::raw('(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.weight_distribution_line_id = l.id AND e.finalized_at IS NULL AND e.cancelled_at IS NULL
                    AND e.id IS DISTINCT FROM '.($excludeExecutionId === null ? 'NULL' : (int) $excludeExecutionId).') as committed_kg'),
            ])
            ->get();

        $balances = [];

        foreach ($rows as $row) {
            $distributed = self::kg($row->distributed_kg);
            $treated = self::kg($row->treated_kg);
            $committed = self::kg($row->committed_kg);
            $closed = self::kg($row->closed_kg);
            $balance = bcsub(bcsub($distributed, $treated, 3), $closed, 3);

            $balances[(int) $row->id] = [
                'distributed_kg' => $distributed,
                'treated_kg' => $treated,
                'committed_kg' => $committed,
                'closed_kg' => $closed,
                'balance_kg' => $balance,
                'available_kg' => bcsub($balance, $committed, 3),
            ];
        }

        return $balances;
    }

    /**
     * R6, SC-002: bloquea las distribuciones de las líneas `FOR SHARE` (mismo
     * orden distribución → línea que la anulación de la spec 020, que las
     * toma `FOR UPDATE`) y las líneas `FOR UPDATE` en orden de id. Dentro de
     * una transacción. Devuelve los ids bloqueados.
     *
     * @param  list<int>  $lineIds
     * @return list<int>
     */
    public static function lockLines(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        DB::table('weight_distributions as d')
            ->whereIn('d.id', fn ($query) => $query->select('weight_distribution_id')->from('weight_distribution_lines')->whereIn('id', $lineIds))
            ->orderBy('d.id')
            ->lock('for share of d')
            ->get(['d.id']);

        return DB::table('weight_distribution_lines')
            ->whereIn('id', $lineIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function kg(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 3);
    }
}
