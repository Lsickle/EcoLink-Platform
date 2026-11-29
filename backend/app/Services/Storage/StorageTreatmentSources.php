<?php

namespace App\Services\Storage;

use App\Exceptions\CodedUnprocessable;
use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 027 (T014; research R5; FR-010, FR-011, FR-012a, Clarifications 11, 15
 * y 18): lo que un tratamiento saca del almacenamiento y lo que regresa.
 *
 * `apply()` recibe, por lote, la cantidad del tratamiento antes y después
 * del cambio y las fuentes que mandó el usuario (`storage_sources`):
 *
 *   - **Crece** la cantidad de un lote: de cada estancia indicada sale lo
 *     pedido (movimiento TREATMENT). Si `storage_sources` no llegó y algún
 *     residuo almacenado crece → 422 `STORAGE_SOURCES_REQUIRED` con todos
 *     ellos (`lots`); si llegó, también para los almacenados sin fuentes
 *     propias de un grupo que no alcanza en Por ubicar. La suma de las fuentes
 *     de un lote no supera lo que crece (422 `STORAGE_SOURCES_EXCEEDED`). Lo
 *     que crece sin salir de un espacio es tratado directo: sale de Por
 *     ubicar y no puede dejarlo negativo (422 `UNPLACED_EXCEEDED`), solo si el
 *     grupo usa el almacenamiento.
 *   - **Baja** o **se quita** el lote (o se anula el tratamiento): lo neto
 *     que salió de cada espacio hacia ese tratamiento (TREATMENT − RETURN)
 *     regresa, empezando por lo último que salió (R5), al mismo espacio si
 *     cabe y su sede está activa (Clarification 21); si no, a Por ubicar
 *     (RETURN con destino NULL; FR-012a).
 *
 * Clarification 24 (revisión M2): es una excepción explícita a "solo
 * OPERACIONES y ADMINISTRADOR operan el inventario": quien registra el
 * tratamiento (`treatments.executions.manage`, también el TÉCNICO AMBIENTAL)
 * indica las fuentes sin `storage_inventory.operate`. No le permite ubicar,
 * trasladar, entregar, mermar ni tratar desde el mapa.
 *
 * Lo llama `TreatmentExecutionService` con el orden de bloqueo global ya
 * tomado: manejos (`TreatmentBalance::lockForLots`) → áreas (`lockFor()`) →
 * tratamiento.
 */
final class StorageTreatmentSources
{
    public const STORAGE_SOURCES_REQUIRED = 'STORAGE_SOURCES_REQUIRED';

    public const STORAGE_SOURCES_EXCEEDED = 'STORAGE_SOURCES_EXCEEDED';

    public const UNKNOWN_PLACEMENT = 'UNKNOWN_PLACEMENT';

    /** @var list<array{space: array{id: int, name: string}, quantity_kg: string, quantity_l: ?string, to_unplaced: bool}> */
    private static array $returns = [];

    /**
     * Áreas a bloquear: las de las estancias con cantidad de los lotes y las
     * de los espacios de los que salió algo hacia el tratamiento.
     *
     * @param  list<int>  $lotIds
     * @return list<int>
     */
    public static function areasFor(array $lotIds, ?int $executionId): array
    {
        $stocked = $lotIds === [] ? collect() : DB::table('storage_placements')->whereIn('received_lot_id', $lotIds)->where('quantity_kg', '>', 0)->pluck('storage_area_id');
        $taken = $executionId === null ? collect() : DB::table('storage_movements as m')
            ->join('branch_locations as s', 's.id', '=', 'm.from_location_id')
            ->where('m.waste_treatment_execution_id', $executionId)
            ->pluck('s.storage_area_id');

        return $stocked->concat($taken)->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
    }

    /**
     * Bloquea las áreas involucradas (después de los manejos, antes del tratamiento).
     *
     * @param  list<int>  $lotIds
     */
    public static function lockFor(array $lotIds, ?int $executionId): void
    {
        StorageInventoryService::lockAreas(self::areasFor($lotIds, $executionId));
    }

    /**
     * @param  array<int, string>  $before  lote => kg en el tratamiento antes del cambio
     * @param  array<int, string>  $after  lote => kg después (un lote que falta se quitó)
     * @param  list<array<string, mixed>>|null  $sources  `[{placement_uuid, quantity_kg, quantity_l?}]`; null = no llegaron
     * @param  array{ip?: string|null, user_agent?: string|null}  $context  auditoría (revisión B6)
     * @return list<array{space: array{id: int, name: string}, quantity_kg: string, quantity_l: ?string, to_unplaced: bool}>
     */
    public static function apply(User $actor, WasteTreatmentExecution $execution, array $before, array $after, ?array $sources, array $context = []): array
    {
        $lotIds = array_values(array_unique([...array_keys($before), ...array_keys($after)]));
        $byLot = self::sourcesByLot($execution, $lotIds, $sources ?? []);
        $lots = ReceivedLot::query()->whereIn('id', $lotIds)->get()->keyBy('id');
        $deltas = [];

        foreach ($lotIds as $lotId) {
            $new = array_key_exists($lotId, $after) ? TreatmentBalance::kg($after[$lotId]) : null;
            $deltas[$lotId] = ['new' => $new, 'delta' => bcsub($new ?? '0', TreatmentBalance::kg($before[$lotId] ?? '0'), 3)];
        }

        // Pedido de la web: residuos almacenados que crecen sin fuentes propias (todos, no solo el primero).
        $missing = self::placementsOf(array_values(array_filter($lotIds, fn (int $lotId) => bccomp($deltas[$lotId]['delta'], '0', 3) === 1 && ! isset($byLot[$lotId]))));

        if ($sources === null && $missing !== []) {
            throw self::sourcesRequired($lots, $missing);
        }

        $returns = [];
        $directGroups = [];

        foreach ($lotIds as $lotId) {
            $lot = $lots[$lotId];
            ['new' => $new, 'delta' => $delta] = $deltas[$lotId];

            if ($new === null || bccomp($delta, '0', 3) === -1) {
                $returns = [...$returns, ...self::giveBack($actor, $execution, $lot, $new === null ? null : bcmul($delta, '-1', 3), $context)];
            }

            $increase = bccomp($delta, '0', 3) === 1 ? $delta : '0.000';
            $taken = self::take($actor, $execution, $lot, $increase, $byLot[$lotId] ?? [], $context);

            if (bccomp(bcsub($increase, $taken, 3), '0', 3) === 1) {
                $directGroups[] = (int) $lot->unload_reception_group_id;
            }
        }

        self::assertUnplacedCovers(array_values(array_unique($directGroups)), $lots, $missing);

        return $returns;
    }

    /**
     * Regresa lo neto que salió del almacenamiento hacia el tratamiento para
     * el lote: todo (`$amount` NULL) o hasta `$amount` kg.
     *
     * @return list<array{space: array{id: int, name: string}, quantity_kg: string, quantity_l: ?string, to_unplaced: bool}>
     */
    public static function giveBack(User $actor, WasteTreatmentExecution $execution, ReceivedLot $lot, ?string $amount = null, array $context = []): array
    {
        $remaining = $amount === null ? null : TreatmentBalance::kg($amount);
        $returns = [];

        foreach (self::netBySpace($execution->id, $lot->id) as $spaceId => $net) {
            if ($remaining !== null && bccomp($remaining, '0', 3) !== 1) {
                break;
            }

            $kg = $remaining === null || bccomp($net['kg'], $remaining, 3) !== 1 ? $net['kg'] : $remaining;
            $liters = $net['l'] === null ? null : (bccomp($kg, $net['kg'], 3) === 0 ? $net['l'] : bcdiv(bcmul($net['l'], $kg, 6), $net['kg'], 3));
            $remaining = $remaining === null ? null : bcsub($remaining, $kg, 3);

            $space = BranchLocation::query()->withTrashed()->findOrFail($spaceId);
            $used = StorageOccupancy::used([$space->id])[$space->id];
            $amountIn = $space->capacity_unit === BranchLocation::UNIT_LITERS ? (string) $liters : $kg;
            // Clarification 21: a una sede inactiva no regresa nada; revisión M1(c): tampoco si el espacio cambió de unidad.
            $sameUnit = ($space->capacity_unit === BranchLocation::UNIT_LITERS) === ($net['l'] !== null);
            $fits = $space->deleted_at === null && $sameUnit && StorageInventoryService::branchIsActive($space) && bccomp($amountIn, StorageOccupancy::free($used, $space->max_capacity), 3) !== 1;

            if ($fits) {
                StorageInventoryService::adjust(StorageInventoryService::lockedPlacement($lot, $space, $actor), $kg, $liters);
            }

            // RETURN: `from` = el espacio del que salió; `to` = ese espacio o NULL (Por ubicar).
            $movement = StorageInventoryService::record($actor, $lot, StorageMovement::RETURN, $space, $fits ? $space : null, $kg, $fits ? null : $liters, $fits ? $liters : null,
                executionId: $execution->id, balances: $fits ? ['to' => StorageInventoryService::balance($space, $used)] : []);
            StorageInventoryService::finish($context, 'STORAGE_RETURNED', $fits ? 'Residuo regresado a su espacio de almacenamiento.' : 'Residuo regresado a Por ubicar (no cabía en su espacio).', $actor, $movement, $fits ? [$space->id] : []);

            $returns[] = self::$returns[] = [
                'space' => ['id' => $space->id, 'name' => (string) $space->name],
                'quantity_kg' => $kg,
                'quantity_l' => $liters,
                'to_unplaced' => ! $fits,
            ];
        }

        return $returns;
    }

    /**
     * Regresos registrados desde `resetReturns()` (contracts §3: la respuesta
     * del tratamiento trae `storage_returns`).
     *
     * @return list<array{space: array{id: int, name: string}, quantity_kg: string, quantity_l: ?string, to_unplaced: bool}>
     */
    public static function pullReturns(): array
    {
        $returns = self::$returns;
        self::$returns = [];

        return $returns;
    }

    public static function resetReturns(): void
    {
        self::$returns = [];
    }

    /**
     * Saca de las estancias indicadas; devuelve los kg que salieron.
     *
     * @param  list<array<string, mixed>>  $sources
     * @param  array{ip?: string|null, user_agent?: string|null}  $context
     */
    private static function take(User $actor, WasteTreatmentExecution $execution, ReceivedLot $lot, string $increase, array $sources, array $context): string
    {
        $requested = array_reduce($sources, fn (string $carry, array $source) => bcadd($carry, TreatmentBalance::kg($source['quantity_kg']), 3), '0.000');

        if (bccomp($requested, $increase, 3) === 1) {
            throw CodedUnprocessable::because(self::STORAGE_SOURCES_EXCEEDED, 'storage_sources', "Lo que sale de los espacios no puede superar lo que aumenta el residuo en el tratamiento ({$increase} kg).", [
                'lot_uuid' => $lot->uuid,
                'increase_kg' => $increase,
            ]);
        }

        foreach ($sources as $source) {
            $placement = StoragePlacement::query()->whereKey($source['placement']->id)->lockForUpdate()->firstOrFail();
            $space = BranchLocation::query()->findOrFail($placement->branch_location_id);
            $kg = TreatmentBalance::kg($source['quantity_kg']);
            $before = StorageOccupancy::used([$space->id])[$space->id];
            $liters = StorageInventoryService::litersOut($space, $placement, $kg, isset($source['quantity_l']) ? (string) $source['quantity_l'] : null, "storage_sources.{$source['index']}.quantity_l");

            StorageInventoryService::adjust($placement, bcmul($kg, '-1', 3), $liters === null ? null : bcmul($liters, '-1', 3));
            $movement = StorageInventoryService::record($actor, $lot, StorageMovement::TREATMENT, $space, null, $kg, $liters, null, executionId: $execution->id,
                balances: ['from' => StorageInventoryService::balance($space, $before)]);
            StorageInventoryService::finish($context, 'STORAGE_TO_TREATMENT', 'Residuo sacado del almacenamiento a un tratamiento.', $actor, $movement, [$space->id]);
        }

        return $requested;
    }

    /**
     * Estancias con cantidad de los lotes, por lote (solo los que tienen).
     *
     * @param  list<int>  $lotIds
     * @return array<int, list<array<string, mixed>>>
     */
    private static function placementsOf(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        return StoragePlacement::query()->whereIn('received_lot_id', $lotIds)->where('quantity_kg', '>', 0)->with('space:id,name')->orderBy('id')->get()
            ->groupBy('received_lot_id')
            ->map(fn ($placements) => $placements->map(fn (StoragePlacement $placement) => [
                'placement_uuid' => $placement->uuid,
                'space' => ['id' => $placement->branch_location_id, 'name' => $placement->space?->name],
                'quantity_kg' => TreatmentBalance::kg($placement->quantity_kg),
                'quantity_l' => $placement->quantity_l === null ? null : TreatmentBalance::kg($placement->quantity_l),
            ])->values()->all())
            ->mapWithKeys(fn ($rows, $lotId) => [(int) $lotId => $rows])->all();
    }

    /**
     * 422 `STORAGE_SOURCES_REQUIRED` con todos los residuos que faltan
     * (`lots`); `lot_uuid` y `placements` repiten el primero (contrato inicial).
     *
     * @param  Collection<int, ReceivedLot>  $lots
     * @param  array<int, list<array<string, mixed>>>  $missing
     */
    private static function sourcesRequired($lots, array $missing): CodedUnprocessable
    {
        $rows = collect($missing)->map(fn (array $placements, int $lotId) => ['lot_uuid' => $lots[$lotId]->uuid, 'placements' => $placements])->values()->all();

        return CodedUnprocessable::because(self::STORAGE_SOURCES_REQUIRED, 'storage_sources', 'Hay residuos con cantidad almacenada: indique de qué espacio(s) sale cada uno.', [
            'lot_uuid' => $rows[0]['lot_uuid'],
            'placements' => $rows[0]['placements'],
            'lots' => $rows,
        ]);
    }

    /**
     * Fuentes agrupadas por lote. Cada estancia debe ser de un lote del
     * tratamiento (y, por tanto, del gestor); si no, 422 `UNKNOWN_PLACEMENT`.
     *
     * @param  list<int>  $lotIds
     * @param  list<array<string, mixed>>  $sources
     * @return array<int, list<array<string, mixed>>>
     */
    private static function sourcesByLot(WasteTreatmentExecution $execution, array $lotIds, array $sources): array
    {
        $byLot = [];

        foreach (array_values($sources) as $index => $source) {
            $placement = StoragePlacement::query()->where('uuid', (string) $source['placement_uuid'])
                ->where('organization_id', $execution->organization_id)->whereIn('received_lot_id', $lotIds)->first();

            if ($placement === null) {
                throw CodedUnprocessable::because(self::UNKNOWN_PLACEMENT, "storage_sources.{$index}.placement_uuid", 'Esa ubicación no es de un residuo de este tratamiento.');
            }

            $byLot[(int) $placement->received_lot_id][] = [...$source, 'index' => $index, 'placement' => $placement];
        }

        return $byLot;
    }

    /**
     * Clarification 18: lo tratado directo sale de Por ubicar; si el grupo
     * usa el almacenamiento, no puede dejarlo negativo. Si en un grupo que no
     * alcanza hay residuos almacenados que crecen sin fuentes propias, se
     * piden sus fuentes (`STORAGE_SOURCES_REQUIRED`) en vez de
     * `UNPLACED_EXCEEDED`.
     *
     * @param  list<int>  $groupIds
     * @param  Collection<int, ReceivedLot>  $lots
     * @param  array<int, list<array<string, mixed>>>  $missing
     */
    private static function assertUnplacedCovers(array $groupIds, $lots, array $missing): void
    {
        $used = $groupIds === [] ? [] : DB::table('storage_movements as m')->join('received_lots as l', 'l.id', '=', 'm.received_lot_id')
            ->whereIn('l.unload_reception_group_id', $groupIds)->distinct()->pluck('l.unload_reception_group_id')->map(fn ($id) => (int) $id)->all();
        $short = array_keys(array_filter($used === [] ? [] : UnplacedQuantity::rawForGroups($used), fn (string $raw) => bccomp($raw, '0', 3) === -1));

        if ($short === []) {
            return;
        }

        $missingInShort = array_filter($missing, fn (array $placements, int $lotId) => in_array((int) $lots[$lotId]->unload_reception_group_id, $short, true), ARRAY_FILTER_USE_BOTH);

        if ($missingInShort !== []) {
            throw self::sourcesRequired($lots, $missingInShort);
        }

        $excess = bcmul(UnplacedQuantity::rawForGroups([$short[0]])[$short[0]], '-1', 3);

        throw CodedUnprocessable::because(StorageInventoryService::UNPLACED_EXCEEDED, 'storage_sources',
            "Lo que no sale de un espacio debe estar por ubicar: faltan {$excess} kg fuera del almacenamiento. Indique de qué espacio(s) sale.",
            ['excess_kg' => $excess]);
    }

    /**
     * Neto por espacio (TREATMENT − RETURN), lo último que salió primero.
     *
     * @return array<int, array{kg: string, l: ?string}>
     */
    private static function netBySpace(int $executionId, int $lotId): array
    {
        $rows = DB::table('storage_movements')
            ->where('waste_treatment_execution_id', $executionId)
            ->where('received_lot_id', $lotId)
            ->whereIn('type', [StorageMovement::TREATMENT, StorageMovement::RETURN])
            ->orderBy('id')
            ->get(['id', 'type', 'from_location_id', 'quantity_kg', 'quantity_l_out', 'quantity_l_in']);

        $net = [];
        $lastOut = [];

        foreach ($rows as $row) {
            $spaceId = (int) $row->from_location_id;
            $net[$spaceId] ??= ['kg' => '0.000', 'l' => null];
            $sign = $row->type === StorageMovement::TREATMENT ? '1' : '-1';
            $net[$spaceId]['kg'] = bcadd($net[$spaceId]['kg'], bcmul(TreatmentBalance::kg($row->quantity_kg), $sign, 3), 3);
            // TREATMENT: litros que salieron; RETURN: los que entraron a su espacio o los que fueron a Por ubicar.
            $liters = $row->type === StorageMovement::TREATMENT ? $row->quantity_l_out : ($row->quantity_l_in ?? $row->quantity_l_out);

            if ($liters !== null || $net[$spaceId]['l'] !== null) {
                $net[$spaceId]['l'] = bcadd($net[$spaceId]['l'] ?? '0', bcmul(TreatmentBalance::kg($liters), $sign, 3), 3);
            }

            if ($row->type === StorageMovement::TREATMENT) {
                $lastOut[$spaceId] = (int) $row->id;
            }
        }

        $net = array_filter($net, fn (array $value) => bccomp($value['kg'], '0', 3) === 1);
        uksort($net, fn (int $a, int $b) => ($lastOut[$b] ?? 0) <=> ($lastOut[$a] ?? 0));

        return $net;
    }
}
