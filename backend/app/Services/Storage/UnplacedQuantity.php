<?php

namespace App\Services\Storage;

use App\Models\ReceivedLot;
use App\Models\StorageMovement;
use App\Services\ReceivedLots\GroupCap;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Facades\DB;

/**
 * Spec 027 (research R2; FR-003, Clarification 18): lo que un grupo recibido
 * tiene físicamente fuera del almacenamiento ("Por ubicar"), por grupo:
 *
 *   por_ubicar = tope − Σ PLACE + Σ RETURN a Por ubicar − tratado_directo,
 *
 * con `tratado_directo` = Σ entradas de tratamientos no anulados de los lotes
 * del grupo − lo que esos tratamientos sacaron del almacenamiento (Σ TREATMENT
 * − Σ RETURN), nunca negativo. Los traslados no cuentan; la entrega y la
 * merma solo salen del inventario (Clarification 16). Agrupado: es del único
 * lote. Por residuo (Clarification 26): el tope del grupo se sigue
 * aplicando y cada residuo tiene además su propio remanente
 * (`rawForPerWasteLots`); `forLots()` da el menor de los dos. Nunca negativo.
 */
final class UnplacedQuantity
{
    /**
     * @param  list<int>  $groupIds
     * @return array<int, string>
     */
    public static function forGroups(array $groupIds): array
    {
        return array_map(fn (string $kg) => self::atLeastZero($kg), self::rawForGroups($groupIds));
    }

    /**
     * Sin el piso en 0: negativo si el libro y los tratamientos dicen que salió
     * del grupo más de lo que tenía fuera del almacenamiento (lo usa
     * `StorageTreatmentSources` para rechazar un tratado directo imposible).
     *
     * @param  list<int>  $groupIds
     * @return array<int, string>
     */
    public static function rawForGroups(array $groupIds): array
    {
        $groupIds = array_values(array_unique(array_map('intval', $groupIds)));

        if ($groupIds === []) {
            return [];
        }

        $sum = fn ($query) => $query->groupBy('l.unload_reception_group_id')
            ->selectRaw('l.unload_reception_group_id as group_id, SUM(m.quantity_kg) as kg')
            ->get()->mapWithKeys(fn (object $row) => [(int) $row->group_id => TreatmentBalance::kg($row->kg)]);
        $movements = fn () => DB::table('storage_movements as m')->join('received_lots as l', 'l.id', '=', 'm.received_lot_id')->whereIn('l.unload_reception_group_id', $groupIds);
        $liveExecution = fn ($query) => $query->join('waste_treatment_executions as e', 'e.id', '=', 'm.waste_treatment_execution_id')->whereNull('e.cancelled_at');

        $placed = $sum($movements()->where('m.type', StorageMovement::PLACE));
        $returnedUnplaced = $sum($movements()->where('m.type', StorageMovement::RETURN)->whereNull('m.to_location_id'));
        $takenOut = $sum($liveExecution($movements()->where('m.type', StorageMovement::TREATMENT)));
        $returned = $sum($liveExecution($movements()->where('m.type', StorageMovement::RETURN)));
        $inputs = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->join('received_lots as l', 'l.id', '=', 'i.received_lot_id')
            ->whereIn('l.unload_reception_group_id', $groupIds)
            ->whereNull('e.cancelled_at')
            ->groupBy('l.unload_reception_group_id')
            ->selectRaw('l.unload_reception_group_id as group_id, SUM(i.quantity_kg) as kg')
            ->get()->mapWithKeys(fn (object $row) => [(int) $row->group_id => TreatmentBalance::kg($row->kg)]);
        $caps = GroupCap::forGroups($groupIds);

        $result = [];

        foreach ($groupIds as $groupId) {
            $fromStorage = bcsub($takenOut[$groupId] ?? '0', $returned[$groupId] ?? '0', 3);
            $direct = self::atLeastZero(bcsub($inputs[$groupId] ?? '0', $fromStorage, 3));
            $result[$groupId] = bcsub(bcadd(bcsub($caps[$groupId] ?? '0', $placed[$groupId] ?? '0', 3), $returnedUnplaced[$groupId] ?? '0', 3), $direct, 3);
        }

        return $result;
    }

    /**
     * Clarification 25: lo ubicado de más cuando una conciliación acordada
     * bajó el tope por debajo de lo ya ubicado (Por ubicar queda en 0). Las
     * mermas del grupo lo compensan: el operador la ajusta con una merma.
     *
     * @param  list<int>  $groupIds
     * @return array<int, string>
     */
    public static function overPlacedForGroups(array $groupIds): array
    {
        $raw = self::rawForGroups($groupIds);
        $shrinkage = $raw === [] ? collect() : DB::table('storage_movements as m')->join('received_lots as l', 'l.id', '=', 'm.received_lot_id')
            ->whereIn('l.unload_reception_group_id', array_keys($raw))->where('m.type', StorageMovement::SHRINKAGE)
            ->groupBy('l.unload_reception_group_id')
            ->selectRaw('l.unload_reception_group_id as group_id, SUM(m.quantity_kg) as kg')
            ->get()->mapWithKeys(fn (object $row) => [(int) $row->group_id => TreatmentBalance::kg($row->kg)]);

        return collect($raw)->map(fn (string $kg, int $groupId) => self::atLeastZero(bcsub(bcmul($kg, '-1', 3), $shrinkage[$groupId] ?? '0', 3)))->all();
    }

    /**
     * Lo ubicado de más de cada lote (el de su grupo).
     *
     * @param  list<int>  $lotIds
     * @return array<int, string>
     */
    public static function overPlacedForLots(array $lotIds): array
    {
        $groups = DB::table('received_lots')->whereIn('id', $lotIds)->pluck('unload_reception_group_id', 'id');
        $byGroup = self::overPlacedForGroups($groups->values()->map(fn ($id) => (int) $id)->unique()->values()->all());

        return $groups->mapWithKeys(fn ($groupId, $lotId) => [(int) $lotId => $byGroup[(int) $groupId] ?? '0.000'])->all();
    }

    /**
     * Revisión B2: el mismo cálculo que `rawForGroups()` en SQL, por fila de
     * `received_lots` (alias `$lot`) con su grupo (alias `$group`), para
     * filtrar en la base antes de calcular en PHP.
     */
    public static function rawSql(string $lot = 'l', string $group = 'g'): string
    {
        $movements = fn (string $where) => "COALESCE((SELECT SUM(m.quantity_kg) FROM storage_movements m JOIN received_lots ml ON ml.id = m.received_lot_id
            WHERE ml.unload_reception_group_id = {$lot}.unload_reception_group_id AND {$where}), 0)";
        $live = fn (string $type) => "COALESCE((SELECT SUM(m.quantity_kg) FROM storage_movements m JOIN received_lots ml ON ml.id = m.received_lot_id
            JOIN waste_treatment_executions me ON me.id = m.waste_treatment_execution_id
            WHERE ml.unload_reception_group_id = {$lot}.unload_reception_group_id AND m.type = '{$type}' AND me.cancelled_at IS NULL), 0)";
        $inputs = "COALESCE((SELECT SUM(i.quantity_kg) FROM waste_treatment_execution_inputs i JOIN waste_treatment_executions ie ON ie.id = i.waste_treatment_execution_id
            JOIN received_lots il ON il.id = i.received_lot_id
            WHERE il.unload_reception_group_id = {$lot}.unload_reception_group_id AND ie.cancelled_at IS NULL), 0)";

        return '('.GroupCap::sql($group)." - {$movements("m.type = 'PLACE'")} + {$movements("m.type = 'RETURN' AND m.to_location_id IS NULL")}
            - GREATEST(0, {$inputs} - ({$live('TREATMENT')} - {$live('RETURN')})))";
    }

    /**
     * Por ubicar de cada lote (el de su grupo).
     *
     * @param  list<int>  $lotIds
     * @return array<int, string>
     */
    public static function forLots(array $lotIds): array
    {
        $lots = DB::table('received_lots')->whereIn('id', $lotIds)->get(['id', 'kind', 'unload_reception_group_id']);
        $byGroup = self::rawForGroups($lots->pluck('unload_reception_group_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $perWaste = self::rawForPerWasteLots($lots->where('kind', ReceivedLot::KIND_PER_WASTE)->pluck('id')->map(fn ($id) => (int) $id)->values()->all());

        return $lots->mapWithKeys(function (object $lot) use ($byGroup, $perWaste) {
            $group = $byGroup[(int) $lot->unload_reception_group_id] ?? '0.000';
            // Clarification 26: Por residuo, lo suyo, sin pasar de lo del grupo.
            $own = $perWaste[(int) $lot->id] ?? null;

            return [(int) $lot->id => self::atLeastZero($own !== null && bccomp($own, $group, 3) === -1 ? $own : $group)];
        })->all();
    }

    /**
     * Clarification 26: remanente propio de cada lote Por residuo, sin piso en
     * 0 = su cantidad (lo distribuido si hay distribución confirmada; si no,
     * lo descargado, `received_lots.unloaded_kg`) − Σ PLACE + Σ RETURN a Por
     * ubicar − su tratado directo, todo del propio lote.
     *
     * @param  list<int>  $lotIds
     * @return array<int, string>
     */
    public static function rawForPerWasteLots(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        $sum = fn ($query) => $query->groupBy('m.received_lot_id')->selectRaw('m.received_lot_id as lot_id, SUM(m.quantity_kg) as kg')
            ->get()->mapWithKeys(fn (object $row) => [(int) $row->lot_id => TreatmentBalance::kg($row->kg)]);
        $movements = fn () => DB::table('storage_movements as m')->whereIn('m.received_lot_id', $lotIds);
        $live = fn ($query) => $query->join('waste_treatment_executions as e', 'e.id', '=', 'm.waste_treatment_execution_id')->whereNull('e.cancelled_at');

        $placed = $sum($movements()->where('m.type', StorageMovement::PLACE));
        $returnedUnplaced = $sum($movements()->where('m.type', StorageMovement::RETURN)->whereNull('m.to_location_id'));
        $takenOut = $sum($live($movements()->where('m.type', StorageMovement::TREATMENT)));
        $returned = $sum($live($movements()->where('m.type', StorageMovement::RETURN)));
        $inputs = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.received_lot_id', $lotIds)->whereNull('e.cancelled_at')
            ->groupBy('i.received_lot_id')->selectRaw('i.received_lot_id as lot_id, SUM(i.quantity_kg) as kg')
            ->get()->mapWithKeys(fn (object $row) => [(int) $row->lot_id => TreatmentBalance::kg($row->kg)]);
        $distributed = DB::table('received_lots as l')
            ->join('weight_distribution_lines as wl', 'wl.unload_reception_group_item_id', '=', 'l.unload_reception_group_item_id')
            ->join('weight_distributions as d', 'd.id', '=', 'wl.weight_distribution_id')
            ->whereIn('l.id', $lotIds)->whereNotNull('d.confirmed_at')->whereNull('d.annulled_at')
            ->groupBy('l.id')->selectRaw('l.id as lot_id, SUM(COALESCE(wl.quantity_kg, 0)) as kg')
            ->get()->mapWithKeys(fn (object $row) => [(int) $row->lot_id => TreatmentBalance::kg($row->kg)]);
        $unloaded = DB::table('received_lots')->whereIn('id', $lotIds)->pluck('unloaded_kg', 'id');

        $result = [];

        foreach ($lotIds as $lotId) {
            $own = $distributed[$lotId] ?? TreatmentBalance::kg($unloaded[$lotId] ?? '0');
            $fromStorage = bcsub($takenOut[$lotId] ?? '0', $returned[$lotId] ?? '0', 3);
            $direct = self::atLeastZero(bcsub($inputs[$lotId] ?? '0', $fromStorage, 3));
            $result[$lotId] = bcsub(bcadd(bcsub($own, $placed[$lotId] ?? '0', 3), $returnedUnplaced[$lotId] ?? '0', 3), $direct, 3);
        }

        return $result;
    }

    private static function atLeastZero(string $kg): string
    {
        return bccomp($kg, '0', 3) === -1 ? '0.000' : $kg;
    }
}
