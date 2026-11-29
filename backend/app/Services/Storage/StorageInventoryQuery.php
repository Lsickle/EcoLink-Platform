<?php

namespace App\Services\Storage;

use App\Http\Resources\TreatmentExecutionResource;
use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\ReceivedLot;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\User;
use App\Policies\StorageInventoryPolicy;
use App\Services\Treatments\TreatmentBalance;
use App\Services\Treatments\TreatmentPendingQuery;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 027 (T008; contracts §1 y §2; FR-016 a FR-019): lecturas del
 * inventario de almacenamiento de una sede. La autorización la hace el
 * controlador ({@see StorageInventoryPolicy}); aquí todo se
 * acota a la sede (y a su organización dueña).
 *
 * Los residuos recibidos se presentan con los campos de la spec 028
 * (`TreatmentExecutionResource::lotFields()`): en un agrupado, sin
 * generador, solicitud ni residuo, con los conteos del grupo.
 */
final class StorageInventoryQuery
{
    public const SEARCH_LIMIT = 50;

    /** Revisión B2: tope de filas de Por ubicar (las más antiguas primero). */
    public const UNPLACED_LIMIT = 500;

    public const MOVEMENTS_PER_PAGE = 50;

    private const PLACED_BY = ['firstPlacedBy:id,username,person_id', 'firstPlacedBy.person:id,full_name'];

    /**
     * Contracts §1: espacios de la sede con su ocupación, porcentaje, nivel y
     * cuántos residuos tienen.
     *
     * @return list<array<string, mixed>>
     */
    public static function spaces(Branch $branch): array
    {
        $spaces = BranchLocation::query()->storageSpaces()->where('branch_id', $branch->id)->orderBy('id')->get();
        $ids = $spaces->pluck('id')->map(fn ($id) => (int) $id)->all();
        $used = StorageOccupancy::used($ids);
        $counts = $ids === [] ? collect() : DB::table('storage_placements')->whereIn('branch_location_id', $ids)->where('quantity_kg', '>', 0)
            ->groupBy('branch_location_id')->selectRaw('branch_location_id, COUNT(*) as lots')->pluck('lots', 'branch_location_id');

        return $spaces->map(fn (BranchLocation $space) => [
            ...self::occupancy($space, $used[$space->id] ?? '0.000'),
            'lots_count' => (int) ($counts[$space->id] ?? 0),
        ])->values()->all();
    }

    /**
     * Contracts §1: contenido de un espacio.
     *
     * @return array<string, mixed>
     */
    public static function contents(BranchLocation $space): array
    {
        $space->loadMissing(['storageArea.floor']);
        $used = StorageOccupancy::used([$space->id])[$space->id] ?? '0.000';
        $placements = StoragePlacement::query()->where('branch_location_id', $space->id)->where('quantity_kg', '>', 0)
            ->with(self::PLACED_BY)->orderBy('first_placed_at')->orderBy('id')->get();

        return [
            'space' => self::spaceFields($space),
            'used' => $used,
            'free' => StorageOccupancy::free($used, $space->max_capacity),
            'items' => self::placements($placements),
        ];
    }

    /**
     * Contracts §1 (FR-017): residuos recibidos en la sede (de su
     * organización) con cantidad por ubicar.
     *
     * @return list<array<string, mixed>>
     */
    public static function unplaced(Branch $branch): array
    {
        // Revisión B2: en SQL solo los lotes con algo por ubicar o ubicado de más (≠ 0), con tope.
        $lotIds = self::branchLots($branch)->whereRaw(UnplacedQuantity::rawSql().' <> 0')
            ->orderBy('r.weighed_at')->orderBy('l.id')->limit(self::UNPLACED_LIMIT)
            ->pluck('l.id')->map(fn ($id) => (int) $id)->all();
        $unplaced = UnplacedQuantity::forLots($lotIds);
        $over = UnplacedQuantity::overPlacedForLots($lotIds);
        // Clarification 25: también los ubicados de más (Por ubicar en 0), para marcarlos.
        $shown = array_values(array_filter($lotIds, fn (int $id) => bccomp($unplaced[$id] ?? '0', '0', 3) === 1 || bccomp($over[$id] ?? '0', '0', 3) === 1));
        $context = TreatmentPendingQuery::contextForPresentation($shown);

        return collect($context)
            ->sortBy(fn (object $lot) => [(string) $lot->weighed_at, (int) $lot->lot_id])
            ->map(fn (object $lot) => [
                'lot' => self::lotFields($lot, $over),
                'treatment' => ['id' => (int) $lot->treatment_id, 'name' => (string) $lot->treatment_name],
                'received_at' => $lot->weighed_at === null ? null : Carbon::parse($lot->weighed_at)->toIso8601ZuluString(),
                'unplaced_kg' => $unplaced[(int) $lot->lot_id],
            ])->values()->all();
    }

    /**
     * Contracts §1 (FR-018): residuos de la sede, almacenados o por ubicar,
     * que coinciden por nombre del residuo o del agrupado, generador
     * (también los agrupados que lo contienen), código de la solicitud o del
     * residuo.
     *
     * @return list<array<string, mixed>>
     */
    public static function search(Branch $branch, string $term): array
    {
        $like = '%'.addcslashes(mb_strtolower(trim($term)), '\\%_').'%';
        $matchesItem = fn ($query) => $query->whereRaw('LOWER(gen.legal_name) LIKE ?', [$like])
            ->orWhereRaw('LOWER(w.name) LIKE ?', [$like])
            ->orWhereRaw('LOWER(w.code) LIKE ?', [$like])
            ->orWhereRaw('LOWER(wsr.request_code) LIKE ?', [$like]);
        $items = fn () => DB::table('unload_reception_group_items as gi')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->leftJoin('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->leftJoin('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
            ->leftJoin('organizations as gen', 'gen.id', '=', 'wsr.organization_id')
            ->leftJoin('wastes as w', 'w.id', '=', 'tsi.waste_id');

        $lotIds = self::branchLots($branch)
            ->join('reception_group_handlings as h', 'h.id', '=', 'l.reception_group_handling_id')
            ->where(fn ($query) => $query
                ->where(fn ($grouped) => $grouped->where('l.kind', 'GROUPED')->where(fn ($match) => $match
                    ->whereRaw('LOWER(h.grouped_name) LIKE ?', [$like])
                    ->orWhereExists($items()->whereColumn('gi.unload_reception_group_id', 'l.unload_reception_group_id')->where($matchesItem)->selectRaw('1'))))
                ->orWhere(fn ($perWaste) => $perWaste->where('l.kind', '<>', 'GROUPED')
                    ->whereExists($items()->whereColumn('gi.id', 'l.unload_reception_group_item_id')->where($matchesItem)->selectRaw('1'))))
            // Revisión B2: en SQL solo los que tienen stock o algo por ubicar (o de más), con tope.
            ->where(fn ($query) => $query
                ->whereExists(DB::table('storage_placements as sp')->whereColumn('sp.received_lot_id', 'l.id')->where('sp.quantity_kg', '>', 0)->selectRaw('1'))
                ->orWhereRaw(UnplacedQuantity::rawSql().' <> 0'))
            ->orderBy('l.id')->limit(self::SEARCH_LIMIT)
            ->pluck('l.id')->map(fn ($id) => (int) $id)->all();

        $placements = StoragePlacement::query()->whereIn('received_lot_id', $lotIds)->where('quantity_kg', '>', 0)
            ->with(['space:id,name,storage_area_id', 'space.storageArea:id,name,storage_floor_id', 'space.storageArea.floor:id,name'])
            ->orderBy('id')->get()->groupBy('received_lot_id');
        $unplaced = UnplacedQuantity::forLots($lotIds);
        $over = UnplacedQuantity::overPlacedForLots($lotIds);
        $found = array_values(array_filter($lotIds, fn (int $id) => $placements->has($id) || bccomp($unplaced[$id] ?? '0', '0', 3) === 1 || bccomp($over[$id] ?? '0', '0', 3) === 1));
        $context = TreatmentPendingQuery::contextForPresentation($found);
        $eligible = self::eligibleFor($context);

        return array_map(fn (int $id) => [
            'lot' => self::lotFields($context[$id], $over),
            'eligible_branches' => self::eligibleOf($context[$id], $eligible),
            'unplaced_kg' => $unplaced[$id] ?? '0.000',
            'placements' => ($placements[$id] ?? collect())->map(fn (StoragePlacement $placement) => self::location($placement))->values()->all(),
        ], array_values(array_filter($found, fn (int $id) => isset($context[$id]))));
    }

    /**
     * Pedido de la web: estancias con cantidad de un residuo (para precargar
     * "¿De qué espacio sale?").
     *
     * @return list<array<string, mixed>>
     */
    public static function lotPlacements(ReceivedLot $lot): array
    {
        return StoragePlacement::query()->where('received_lot_id', $lot->id)->where('quantity_kg', '>', 0)
            ->with(['space:id,name,storage_area_id', 'space.storageArea:id,name,storage_floor_id', 'space.storageArea.floor:id,name'])
            ->orderBy('id')->get()->map(fn (StoragePlacement $placement) => self::location($placement))->values()->all();
    }

    /** @return array<string, mixed> */
    private static function location(StoragePlacement $placement): array
    {
        return [
            'placement_uuid' => $placement->uuid,
            'space' => ['id' => $placement->space->id, 'name' => $placement->space->name],
            'area' => ['id' => $placement->space->storageArea?->id, 'name' => $placement->space->storageArea?->name],
            'floor' => ['id' => $placement->space->storageArea?->floor?->id, 'name' => $placement->space->storageArea?->floor?->name],
            'quantity_kg' => TreatmentBalance::kg($placement->quantity_kg),
            'quantity_l' => $placement->quantity_l === null ? null : TreatmentBalance::kg($placement->quantity_l),
        ];
    }

    /**
     * Contracts §2: una estancia (respuesta de los movimientos).
     *
     * @return array<string, mixed>
     */
    public static function placement(StoragePlacement $placement): array
    {
        $placement->loadMissing([...self::PLACED_BY, 'space']);

        return [
            ...self::placements(collect([$placement]))[0],
            'space' => ['id' => $placement->space->id, 'name' => $placement->space->name, 'capacity_unit' => $placement->space->capacity_unit],
            'unplaced_kg' => UnplacedQuantity::forLots([(int) $placement->received_lot_id])[(int) $placement->received_lot_id] ?? '0.000',
        ];
    }

    /**
     * Contracts §2 (FR-019): historial, más reciente primero.
     *
     * @param  Builder<StorageMovement>  $query
     */
    public static function movements(Builder $query, int $page): LengthAwarePaginator
    {
        $paginator = $query->with(['user:id,username,person_id', 'user.person:id,full_name', 'from:id,name', 'to:id,name', 'execution:id,uuid,code'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(self::MOVEMENTS_PER_PAGE, ['*'], 'page', $page);
        $lotIds = $paginator->getCollection()->pluck('received_lot_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $lots = TreatmentPendingQuery::contextForPresentation($lotIds);
        $over = UnplacedQuantity::overPlacedForLots($lotIds);

        return $paginator->through(fn (StorageMovement $movement) => [
            'uuid' => $movement->uuid,
            'type' => $movement->type,
            'created_at' => $movement->created_at?->toIso8601ZuluString(),
            'user' => $movement->user === null ? null : ['name' => self::userName($movement->user)],
            'lot' => self::lotFields($lots[(int) $movement->received_lot_id] ?? null, $over),
            'quantity_kg' => TreatmentBalance::kg($movement->quantity_kg),
            'quantity_l_out' => $movement->quantity_l_out === null ? null : TreatmentBalance::kg($movement->quantity_l_out),
            'quantity_l_in' => $movement->quantity_l_in === null ? null : TreatmentBalance::kg($movement->quantity_l_in),
            'from' => $movement->from === null ? null : ['id' => $movement->from->id, 'name' => $movement->from->name],
            // RETURN a Por ubicar: sin destino.
            'to' => $movement->to === null ? null : ['id' => $movement->to->id, 'name' => $movement->to->name],
            'execution' => $movement->execution === null ? null : ['uuid' => $movement->execution->uuid, 'code' => $movement->execution->code],
            'destination' => $movement->destination,
            'reference' => $movement->reference,
            'reason' => $movement->reason,
            'balances' => $movement->balances,
        ]);
    }

    /**
     * Ocupación de un espacio (mapa y contenido).
     *
     * @return array<string, mixed>
     */
    public static function occupancy(BranchLocation $space, string $used): array
    {
        return [
            'id' => $space->id,
            'name' => $space->name,
            'capacity_unit' => $space->capacity_unit,
            'max_capacity' => TreatmentBalance::kg($space->max_capacity),
            'warn_pct' => $space->warn_pct,
            'crit_pct' => $space->crit_pct,
            'used' => $used,
            'percent' => StorageOccupancy::percent($used, $space->max_capacity),
            'level' => StorageOccupancy::level($used, $space),
        ];
    }

    /** @return array<string, mixed> */
    private static function spaceFields(BranchLocation $space): array
    {
        $used = StorageOccupancy::used([$space->id])[$space->id] ?? '0.000';

        return [
            ...self::occupancy($space, $used),
            'area' => ['id' => $space->storageArea?->id, 'name' => $space->storageArea?->name],
            'floor' => ['id' => $space->storageArea?->floor?->id, 'name' => $space->storageArea?->floor?->name],
        ];
    }

    /**
     * @param  Collection<int, StoragePlacement>  $placements
     * @return list<array<string, mixed>>
     */
    private static function placements(Collection $placements): array
    {
        $lotIds = $placements->pluck('received_lot_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $lots = TreatmentPendingQuery::contextForPresentation($lotIds);
        $over = UnplacedQuantity::overPlacedForLots($lotIds);
        $eligible = self::eligibleFor($lots);

        return $placements->map(fn (StoragePlacement $placement) => [
            'placement_uuid' => $placement->uuid,
            'lot' => self::lotFields($lots[(int) $placement->received_lot_id] ?? null, $over),
            'eligible_branches' => self::eligibleOf($lots[(int) $placement->received_lot_id] ?? null, $eligible),
            'quantity_kg' => TreatmentBalance::kg($placement->quantity_kg),
            'quantity_l' => $placement->quantity_l === null ? null : TreatmentBalance::kg($placement->quantity_l),
            'first_placed_at' => $placement->first_placed_at?->toIso8601ZuluString(),
            'first_placed_by' => $placement->firstPlacedBy === null ? null : ['name' => self::userName($placement->firstPlacedBy)],
        ])->values()->all();
    }

    /**
     * Campos del residuo recibido (spec 028, con su tratamiento) más `uuid`
     * (alias de `lot_uuid`, contracts §1) y `over_placed_kg`
     * (Clarification 25).
     *
     * @param  array<int, string>  $overPlaced  lote => kg ubicados de más
     * @return array<string, mixed>
     */
    private static function lotFields(?object $lot, array $overPlaced = []): array
    {
        return [
            ...TreatmentExecutionResource::lotFields($lot),
            'uuid' => $lot?->lot_uuid,
            'over_placed_kg' => $lot === null ? null : ($overPlaced[(int) $lot->lot_id] ?? '0.000'),
        ];
    }

    /**
     * Cl. 23 (pedido de la web): sedes activas del gestor con el tratamiento
     * del residuo habilitado y vigente, como `eligible_branches` de Pendientes.
     *
     * @param  array<int, object>  $lots
     * @return array<string, list<array{id: int, name: string}>>
     */
    private static function eligibleFor(array $lots): array
    {
        return TreatmentPendingQuery::eligibleBranches(collect($lots)
            ->map(fn (object $lot) => ['gestor' => (int) $lot->gestor_organization_id, 'treatment' => (int) $lot->treatment_id])->unique()->values()->all());
    }

    /**
     * @param  array<string, list<array{id: int, name: string}>>  $eligible
     * @return list<array{id: int, name: string}>
     */
    private static function eligibleOf(?object $lot, array $eligible): array
    {
        return $lot === null ? [] : ($eligible[$lot->gestor_organization_id.'|'.$lot->treatment_id] ?? []);
    }

    /** Nombre de la persona del usuario o, sin ficha, su usuario (como Tratamientos). */
    private static function userName(User $user): string
    {
        return (string) ($user->person?->full_name ?? $user->username);
    }

    /** Lotes recibidos en la sede por su organización (descargues PLATFORM cerrados). */
    private static function branchLots(Branch $branch): \Illuminate\Database\Query\Builder
    {
        return TreatmentPendingQuery::lots((int) $branch->organization_id)->where('l.receiving_branch_id', $branch->id);
    }
}
