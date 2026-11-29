<?php

namespace App\Services\Treatments;

use App\Models\ReceivedLot;
use App\Services\ReceivedLots\GroupCap;
use Illuminate\Support\Facades\DB;

/**
 * Saldo de cada lote recibido. Spec 025 (FR-005, FR-010; RN-TRT-015,
 * RN-067) reescrito por la spec 028 (research R2 y R3; FR-004, FR-005,
 * FR-012a, Clarifications 8, 9 y 17): los tratamientos ya no dependen de la
 * distribución de pesos.
 *
 * Por lote (`received_lots`) y por su grupo (tratamiento + gestor del
 * descargue):
 *   - tope del grupo = {@see GroupCap} (lo pesado; lo acordado tras la
 *     conciliación);
 *   - tratado = Σ entradas de tratamientos FINALIZADOS; en curso = Σ entradas
 *     de tratamientos pendientes o en proceso (no descuenta, pero no se
 *     asigna a otro); cerrado = Σ cierres de saldo (varios por lote);
 *   - control duro POR GRUPO (FR-005), solo para lo tratado (Clarification
 *     20): lo tratado y en curso de todos los lotes del grupo no supera su
 *     tope. `available_kg` = tope − (tratado + en curso) del grupo: lo que
 *     todavía se puede asignar a un lote del grupo. El cierre de saldo no
 *     cuenta contra el tope: se limita al saldo del lote (`balance_kg`);
 *   - `balance_kg` (lo que se muestra y define "Pendientes"): Agrupado, tope
 *     − tratado − cerrado del lote; Por residuo con distribución confirmada,
 *     lo distribuido a su residuo − tratado − cerrado (negativo = se trató de
 *     más: diferencia, Clarification 9); Por residuo sin distribución, el
 *     remanente del grupo (tope − tratado del grupo);
 *   - `difference_kg` (FR-012a): Por residuo con distribución, lo tratado y
 *     cerrado por encima de lo distribuido; si no, 0.
 *
 * `$excludeExecutionId` saca del "en curso" al tratamiento que se valida (su
 * cantidad no compite consigo misma). Consultas agregadas para todos los
 * lotes (sin N+1). Cantidades en kg con bcmath.
 */
final class TreatmentBalance
{
    public const DISTRIBUTION_CONFIRMED = 'CONFIRMED';

    public const DISTRIBUTION_PENDING = 'PENDING';

    /**
     * @param  list<int>  $lotIds
     * @return array<int, array{lot_id: int, kind: string, group_id: int, cap_kg: string, distributed_kg: ?string, distribution: string, treated_kg: string, in_progress_kg: string, closed_kg: string, balance_kg: string, available_kg: string, difference_kg: string, group_treated_kg: string, group_closed_kg: string, group_in_progress_kg: string}>
     */
    public static function forLots(array $lotIds, ?int $excludeExecutionId = null): array
    {
        $lotIds = array_values(array_unique(array_map('intval', $lotIds)));

        if ($lotIds === []) {
            return [];
        }

        $lots = DB::table('received_lots')->whereIn('id', $lotIds)->get(['id', 'kind', 'unload_reception_group_id', 'unload_reception_group_item_id']);
        $groupIds = $lots->pluck('unload_reception_group_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $sums = self::sumsByLot($groupIds, $excludeExecutionId);
        $caps = GroupCap::forGroups($groupIds);
        $distributed = self::distributedByLot($lots->all());

        $groupTotals = [];

        foreach ($sums as $row) {
            $groupId = $row['group_id'];
            $groupTotals[$groupId] ??= ['treated' => '0.000', 'closed' => '0.000', 'in_progress' => '0.000'];
            $groupTotals[$groupId]['treated'] = bcadd($groupTotals[$groupId]['treated'], $row['treated'], 3);
            $groupTotals[$groupId]['closed'] = bcadd($groupTotals[$groupId]['closed'], $row['closed'], 3);
            $groupTotals[$groupId]['in_progress'] = bcadd($groupTotals[$groupId]['in_progress'], $row['in_progress'], 3);
        }

        $balances = [];

        foreach ($lots as $lot) {
            $lotId = (int) $lot->id;
            $groupId = (int) $lot->unload_reception_group_id;
            $own = $sums[$lotId] ?? ['treated' => '0.000', 'closed' => '0.000', 'in_progress' => '0.000'];
            $group = $groupTotals[$groupId] ?? ['treated' => '0.000', 'closed' => '0.000', 'in_progress' => '0.000'];
            $cap = $caps[$groupId] ?? '0.000';
            $lotDistributed = $distributed[$lotId] ?? null;
            $done = bcadd($own['treated'], $own['closed'], 3);
            // Clarification 20: el tope del grupo controla solo lo tratado.
            $groupRemaining = bcsub($cap, $group['treated'], 3);

            $balance = match (true) {
                $lot->kind === ReceivedLot::KIND_GROUPED => bcsub($cap, $done, 3),
                $lotDistributed !== null => bcsub($lotDistributed, $done, 3),
                default => $groupRemaining,
            };
            $difference = $lot->kind === ReceivedLot::KIND_PER_WASTE && $lotDistributed !== null && bccomp($done, $lotDistributed, 3) === 1
                ? bcsub($done, $lotDistributed, 3)
                : '0.000';

            $balances[$lotId] = [
                'lot_id' => $lotId,
                'kind' => (string) $lot->kind,
                'group_id' => $groupId,
                'cap_kg' => $cap,
                'distributed_kg' => $lotDistributed,
                'distribution' => $lotDistributed === null ? self::DISTRIBUTION_PENDING : self::DISTRIBUTION_CONFIRMED,
                'treated_kg' => $own['treated'],
                'in_progress_kg' => $own['in_progress'],
                'closed_kg' => $own['closed'],
                'balance_kg' => $balance,
                'available_kg' => self::atLeastZero(bcsub($groupRemaining, $group['in_progress'], 3)),
                'difference_kg' => $difference,
                'group_treated_kg' => $group['treated'],
                'group_closed_kg' => $group['closed'],
                'group_in_progress_kg' => $group['in_progress'],
            ];
        }

        return $balances;
    }

    /**
     * Cantidad con la que nace un lote en un tratamiento (contracts §2): lo
     * que le queda por tratar, sin pasar de lo que el grupo todavía admite.
     * Por residuo con distribución: lo distribuido menos lo tratado, cerrado y
     * en curso del lote; si no, lo disponible del grupo.
     *
     * @param  array<string, mixed>  $balance  de {@see self::forLots()}
     */
    public static function defaultQuantity(array $balance, string $groupAvailable): string
    {
        $own = $balance['kind'] === ReceivedLot::KIND_PER_WASTE && $balance['distributed_kg'] !== null
            ? self::atLeastZero(bcsub($balance['balance_kg'], $balance['in_progress_kg'], 3))
            : $groupAvailable;

        return bccomp($own, $groupAvailable, 3) === 1 ? self::atLeastZero($groupAvailable) : $own;
    }

    /**
     * Orden de bloqueo global de la spec 028 (ver `TreatmentExecutionService`):
     * con `$shareDistributions`, primero las distribuciones confirmadas de
     * los ítems de esos grupos `FOR SHARE` (mismo orden distribución →
     * manejo que la emisión de certificados; la anulación de la spec 020 las
     * toma `FOR UPDATE`); después los `reception_group_handlings` de los
     * grupos de los lotes `FOR UPDATE` en orden de id. Dentro de una
     * transacción. Devuelve los ids de manejo bloqueados.
     *
     * @param  list<int>  $lotIds
     * @return list<int>
     */
    public static function lockForLots(array $lotIds, bool $shareDistributions = false): array
    {
        if ($lotIds === []) {
            return [];
        }

        $groupIds = DB::table('received_lots')->whereIn('id', $lotIds)->select('unload_reception_group_id');

        if ($shareDistributions) {
            DB::table('weight_distributions as d')
                ->whereIn('d.id', fn ($query) => $query->select('wl.weight_distribution_id')->from('weight_distribution_lines as wl')
                    ->join('unload_reception_group_items as gi', 'gi.id', '=', 'wl.unload_reception_group_item_id')
                    ->whereIn('gi.unload_reception_group_id', $groupIds))
                ->orderBy('d.id')
                ->lock('for share of d')
                ->get(['d.id']);
        }

        return DB::table('reception_group_handlings')
            ->whereIn('unload_reception_group_id', $groupIds)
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

    private static function atLeastZero(string $kg): string
    {
        return bccomp($kg, '0', 3) === -1 ? '0.000' : $kg;
    }

    /**
     * Tratado, cerrado y en curso de cada lote de los grupos dados.
     *
     * @param  list<int>  $groupIds
     * @return array<int, array{group_id: int, treated: string, closed: string, in_progress: string}>
     */
    private static function sumsByLot(array $groupIds, ?int $excludeExecutionId): array
    {
        $exclude = $excludeExecutionId === null ? 'NULL' : (string) (int) $excludeExecutionId;

        return DB::table('received_lots as l')
            ->whereIn('l.unload_reception_group_id', $groupIds)
            ->get([
                'l.id', 'l.unload_reception_group_id',
                DB::raw('(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.received_lot_id = l.id AND e.finalized_at IS NOT NULL) as treated_kg'),
                DB::raw("(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.received_lot_id = l.id AND e.finalized_at IS NULL AND e.cancelled_at IS NULL
                    AND e.id IS DISTINCT FROM {$exclude}) as in_progress_kg"),
                DB::raw('(SELECT COALESCE(SUM(c.quantity_kg), 0) FROM waste_treatment_balance_closures c WHERE c.received_lot_id = l.id) as closed_kg'),
            ])
            ->mapWithKeys(fn (object $row) => [(int) $row->id => [
                'group_id' => (int) $row->unload_reception_group_id,
                'treated' => self::kg($row->treated_kg),
                'closed' => self::kg($row->closed_kg),
                'in_progress' => self::kg($row->in_progress_kg),
            ]])
            ->all();
    }

    /**
     * Lo distribuido a cada lote en distribuciones confirmadas no anuladas:
     * Por residuo, la línea de su ítem; Agrupado, la suma de las líneas del
     * grupo. `null` sin distribución confirmada.
     *
     * @param  list<object>  $lots
     * @return array<int, string>
     */
    private static function distributedByLot(array $lots): array
    {
        $confirmed = fn ($query) => $query
            ->join('weight_distributions as d', 'd.id', '=', 'wl.weight_distribution_id')
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at');

        $itemIds = collect($lots)->where('kind', ReceivedLot::KIND_PER_WASTE)->pluck('unload_reception_group_item_id')->map(fn ($id) => (int) $id)->all();
        $groupIds = collect($lots)->where('kind', ReceivedLot::KIND_GROUPED)->pluck('unload_reception_group_id')->map(fn ($id) => (int) $id)->all();

        $byItem = $itemIds === [] ? collect() : $confirmed(DB::table('weight_distribution_lines as wl'))
            ->whereIn('wl.unload_reception_group_item_id', $itemIds)
            ->groupBy('wl.unload_reception_group_item_id')
            ->selectRaw('wl.unload_reception_group_item_id as k, SUM(COALESCE(wl.quantity_kg, 0)) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->k => $row->kg]);

        $byGroup = $groupIds === [] ? collect() : $confirmed(DB::table('weight_distribution_lines as wl'))
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'wl.unload_reception_group_item_id')
            ->whereIn('gi.unload_reception_group_id', $groupIds)
            ->groupBy('gi.unload_reception_group_id')
            ->selectRaw('gi.unload_reception_group_id as k, SUM(COALESCE(wl.quantity_kg, 0)) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->k => $row->kg]);

        $result = [];

        foreach ($lots as $lot) {
            $value = $lot->kind === ReceivedLot::KIND_GROUPED ? $byGroup->get($lot->unload_reception_group_id) : $byItem->get($lot->unload_reception_group_item_id);

            if ($value !== null) {
                $result[(int) $lot->id] = self::kg($value);
            }
        }

        return $result;
    }
}
