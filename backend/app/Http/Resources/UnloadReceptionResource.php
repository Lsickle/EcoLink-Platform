<?php

namespace App\Http\Resources;

use App\Models\File;
use App\Models\Organization;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use App\Models\User;
use App\Policies\ConciliationPolicy;
use App\Policies\UnloadReceptionPolicy;
use App\Services\UnloadReceptionBuilder;
use App\Services\WeightDistribution\WeightDistributionSummary;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Spec 015 (US1, T011, contracts §1): la recepción vista por el transportador
 * (tripulación asignada o Logística del recorrido).
 *
 * D9/D10 / FR-018: el transportador es quien programó el recorrido y ya ve
 * sus recolecciones; aquí no se agregan datos de otras organizaciones más
 * allá del tratamiento y el gestor de cada grupo (los mismos que ya conoce
 * por la evaluación). No salen nombres de Generadores, solo conteos; los
 * residuos sin peso (FR-004) se identifican por su nombre y su parada.
 * La vista de la planta (contracts §2, US2) es `presentForPlant()`.
 */
final class UnloadReceptionResource
{
    /** @return array<string, mixed> */
    public static function present(UnloadReception $reception, User $actor): array
    {
        $reception->loadMissing([
            'receivingBranch:id,name',
            'receivingOrganization:id,legal_name',
            'manifestUnload.manifestStatus:id,code,name',
            'groups' => fn ($query) => $query->orderBy('id'),
            'groups.items',
            ...self::CONCILIATION_RELATIONS,
            ...self::WEIGHT_DISTRIBUTION_RELATIONS,
        ]);
        $canReadConciliations = $actor->hasPermission(ConciliationPolicy::READ_PERMISSION);
        $stillOnBoard = $reception->isClosed() ? [] : UnloadReceptionBuilder::forStop($reception->stop()->firstOrFail())['still_on_board'];
        $treatments = Treatment::query()
            ->whereIn('id', $reception->groups->pluck('treatment_id')->merge(array_column($stillOnBoard, 'treatment_id'))->unique()->all())
            ->pluck('name', 'id');
        $organizations = Organization::query()
            ->whereIn('id', $reception->groups->pluck('gestor_organization_id')->merge(array_column($stillOnBoard, 'gestor_organization_id'))->unique()->all())
            ->pluck('legal_name', 'id');
        $withoutWeight = self::itemsWithoutWeight($reception->groups);
        $remainderItemIds = self::remainderItemIds($reception);
        $manifest = $reception->manifestUnload;

        return [
            'id' => $reception->id,
            // Spec 020 (contracts §7): para `POST unload-receptions/{uuid}/weight-distribution`.
            'uuid' => $reception->uuid,
            'status' => $reception->status,
            'mode' => $reception->mode,
            'version' => $reception->version,
            'requires_conciliation' => $reception->requires_conciliation,
            // T029 (N3): en EXTERNAL el peso lo declara el transportador con el comprobante del gestor.
            'received_weight_declared_by' => self::receivedWeightDeclaredBy($reception),
            'plant' => ['id' => $reception->receivingBranch->id, 'name' => $reception->receivingBranch->name],
            'receiving_organization' => ['id' => $reception->receivingOrganization->id, 'name' => $reception->receivingOrganization->legal_name],
            'declared_at' => $reception->declared_at?->toJSON(),
            'weighed_at' => $reception->weighed_at?->toJSON(),
            'closed_at' => $reception->closed_at?->toJSON(),
            'groups' => $reception->groups->map(fn (UnloadReceptionGroup $group) => [
                'id' => $group->id,
                'treatment' => ['id' => $group->treatment_id, 'name' => $treatments[$group->treatment_id] ?? null],
                'gestor' => ['id' => $group->gestor_organization_id, 'name' => $organizations[$group->gestor_organization_id] ?? null],
                'waste_count' => $group->waste_count,
                'generator_count' => $group->generator_count,
                'loaded_weight_kg' => $group->loaded_weight_kg,
                'missing_weight_count' => $group->missing_weight_count,
                'items_without_weight' => $withoutWeight[$group->id] ?? [],
                'declared_unload_kg' => $group->declared_unload_kg,
                'partial_reason' => $group->partial_reason,
                'remaining_kg' => $group->remaining_kg,
                // US4 (R3): parte de lo cargado que viene del remanente de un parcial anterior.
                'remainder_kg' => self::sumLoaded($group->items->whereIn('transport_schedule_item_id', $remainderItemIds)),
                // US4 (R3, data-model §3): en un parcial, el reparto ESTIMADO por ítem (no es "la macro").
                'estimated_split' => $group->partial_reason === null ? null : [
                    'is_estimate' => true,
                    'items' => $group->items->sortBy('id')->map(fn ($item) => [
                        'transport_schedule_item_id' => (int) $item->transport_schedule_item_id,
                        'loaded_weight_kg' => $item->loaded_weight_kg,
                        'unloaded_weight_kg' => $item->unloaded_weight_kg,
                        'remaining_weight_kg' => $item->loaded_weight_kg === null || $item->unloaded_weight_kg === null ? null : bcsub((string) $item->loaded_weight_kg, (string) $item->unloaded_weight_kg, 3),
                    ])->values()->all(),
                ],
                'pending_unload' => $group->pending_unload,
                'received_weight_kg' => $group->received_weight_kg,
                'discrepancy_kg' => $group->discrepancy_kg,
                'discrepancy_percentage' => $group->discrepancy_percentage,
                'tolerance_percent' => $group->tolerance_percent,
                'requires_conciliation' => $group->requires_conciliation,
                'conciliation' => self::conciliationBadge($group, $canReadConciliations),
            ])->values()->all(),
            'still_on_board' => array_map(fn (array $entry) => [
                'treatment' => ['id' => $entry['treatment_id'], 'name' => $treatments[$entry['treatment_id']] ?? null],
                'gestor' => ['id' => $entry['gestor_organization_id'], 'name' => $organizations[$entry['gestor_organization_id']] ?? null],
                'waste_count' => $entry['waste_count'],
                'loaded_weight_kg' => $entry['loaded_weight_kg'],
                'missing_weight_count' => $entry['missing_weight_count'],
                'unload_stop_id' => $entry['unload_stop_id'],
                'reason' => $entry['reason'],
            ], $stillOnBoard),
            // US3 (R7, T025): comprobantes del gestor externo; se descargan por `GET /files/{id}/download`.
            'receipts' => $reception->receipts()->orderBy('id')->get(['id', 'original_filename', 'mime_type', 'file_size_bytes', 'uploaded_at'])
                ->map(fn (File $file) => [
                    'id' => $file->id,
                    'original_filename' => $file->original_filename,
                    'mime_type' => $file->mime_type,
                    'file_size_bytes' => $file->file_size_bytes,
                    'uploaded_at' => $file->uploaded_at?->toJSON(),
                ])->values()->all(),
            'manifest_unload' => $manifest === null ? null : [
                'id' => $manifest->id,
                'manifest_number' => $manifest->manifest_number,
                'status' => $manifest->manifestStatus?->only(['code', 'name']),
            ],
            // Spec 020 (US4, T042, contracts §7, FR-023).
            'weight_distribution' => WeightDistributionSummary::for($reception, $actor),
            'permissions' => app(UnloadReceptionPolicy::class)->permissionsFor($actor, $reception),
        ];
    }

    /**
     * Spec 015 (US2, T023, contracts §2, FR-018, D9/D10): la recepción vista
     * por la planta receptora. Solo lo de su planta: recorrido (código), placa,
     * conductor, llegada y los grupos con sus pesos. Sin "sigue a bordo" (lo
     * que va para otras plantas), sin residuos ni paradas de los Generadores
     * (de los sin peso, solo el conteo).
     *
     * Spec 028 (contracts §1): con `$withHandling` (el detalle de planta, no
     * los listados), cada grupo trae su manejo Agrupado / Por residuo.
     *
     * @param  array{treatments: Collection<int, string>, organizations: Collection<int, string>, arrivals: Collection<int, string>}|null  $context  `plantContext()`; NULL = se calcula para esta sola recepción
     * @return array<string, mixed>
     */
    public static function presentForPlant(UnloadReception $reception, User $actor, ?array $context = null, bool $withHandling = false): array
    {
        $context ??= self::plantContext(new EloquentCollection([$reception]));
        $treatments = $context['treatments'];
        $organizations = $context['organizations'];
        $manifest = $reception->manifestUnload;
        $policy = app(UnloadReceptionPolicy::class);
        $arrival = $context['arrivals'][$reception->transport_route_stop_id] ?? null;
        $canReadConciliations = $actor->hasPermission(ConciliationPolicy::READ_PERMISSION);

        return [
            'id' => $reception->id,
            // Spec 020 (contracts §7).
            'uuid' => $reception->uuid,
            'status' => $reception->status,
            'mode' => $reception->mode,
            'version' => $reception->version,
            'requires_conciliation' => $reception->requires_conciliation,
            'received_weight_declared_by' => self::receivedWeightDeclaredBy($reception),
            'plant' => ['id' => $reception->receivingBranch->id, 'name' => $reception->receivingBranch->name],
            'receiving_organization' => ['id' => $reception->receivingOrganization->id, 'name' => $reception->receivingOrganization->legal_name],
            'route' => [
                'route_code' => $reception->route?->route_code,
                'carrier_name' => $reception->route?->organization?->legal_name,
                'vehicle_plate' => $reception->route?->vehicle?->plate_number,
                'driver_name' => $reception->route?->driver?->person?->full_name,
            ],
            'arrived_at' => $arrival === null ? null : Carbon::parse($arrival)->toJSON(),
            'declared_at' => $reception->declared_at?->toJSON(),
            'weighed_at' => $reception->weighed_at?->toJSON(),
            'closed_at' => $reception->closed_at?->toJSON(),
            'groups' => $reception->groups->map(fn (UnloadReceptionGroup $group) => [
                'id' => $group->id,
                'treatment' => ['id' => $group->treatment_id, 'name' => $treatments[$group->treatment_id] ?? null],
                'gestor' => ['id' => $group->gestor_organization_id, 'name' => $organizations[$group->gestor_organization_id] ?? null],
                'waste_count' => $group->waste_count,
                'generator_count' => $group->generator_count,
                'loaded_weight_kg' => $group->loaded_weight_kg,
                'missing_weight_count' => $group->missing_weight_count,
                'declared_unload_kg' => $group->declared_unload_kg,
                'partial_reason' => $group->partial_reason,
                'received_weight_kg' => $group->received_weight_kg,
                'discrepancy_kg' => $group->discrepancy_kg,
                'discrepancy_percentage' => $group->discrepancy_percentage,
                'tolerance_percent' => $group->tolerance_percent,
                'requires_conciliation' => $group->requires_conciliation,
                'conciliation' => self::conciliationBadge($group, $canReadConciliations),
                // Spec 028 (contracts §1): solo para el gestor del grupo (y el staff).
                'handling' => $withHandling && $group->handling !== null && ($actor->isPlatformStaff() || $actor->tenant_organization_id === $group->gestor_organization_id)
                    ? ReceptionGroupHandlingResource::present($group->handling, $actor)
                    : null,
            ])->values()->all(),
            'manifest_unload' => $manifest === null ? null : [
                'id' => $manifest->id,
                'manifest_number' => $manifest->manifest_number,
                'status' => $manifest->manifestStatus?->only(['code', 'name']),
            ],
            // Spec 020 (US4, T042, contracts §7, FR-023).
            'weight_distribution' => WeightDistributionSummary::for($reception, $actor),
            'permissions' => [
                'can_weigh' => $reception->status === UnloadReception::STATUS_DECLARED && $policy->weigh($actor, $reception),
                // T029 (aclaración 15): corregir antes de las dos firmas.
                'can_reweigh' => $reception->status === UnloadReception::STATUS_WEIGHED
                    && in_array($manifest?->manifestStatus?->code, ['GENERATED', 'PARTIALLY_SIGNED'], true)
                    && $policy->weigh($actor, $reception),
            ],
        ];
    }

    /**
     * Spec 015 (US4, T027, FR-013, contracts §4): fila del listado del
     * transportador (`GET /unload-receptions?side=carrier`): la vista de la
     * planta (sin "sigue a bordo") más el recorrido y la parada, con los
     * permisos del transportador.
     *
     * @param  array{treatments: Collection<int, string>, organizations: Collection<int, string>, arrivals: Collection<int, string>}|null  $context
     * @return array<string, mixed>
     */
    public static function presentForCarrierList(UnloadReception $reception, User $actor, ?array $context = null): array
    {
        $presented = self::presentForPlant($reception, $actor, $context);
        $presented['route'] = ['id' => $reception->transport_route_id, ...$presented['route']];
        $presented['stop_id'] = $reception->transport_route_stop_id;
        $presented['permissions'] = app(UnloadReceptionPolicy::class)->permissionsFor($actor, $reception);

        return $presented;
    }

    /** Relaciones de la vista de planta (también la fila del transportador). */
    private const PLANT_RELATIONS = [
        'receivingBranch:id,name',
        'receivingOrganization:id,legal_name',
        'route',
        'route.transportStatus',
        'route.organization:id,legal_name',
        'route.vehicle:id,plate_number',
        'route.driver.person:id,full_name',
        'manifestUnload.manifestStatus:id,code,name',
        'unloadRequest.unloadRequestStatus',
        'unloadRequest.receivingBranch',
    ];

    /**
     * Revisión de código spec 015 (hallazgo 5): lo que la vista de planta
     * necesita de varias recepciones, en consultas por lote (relaciones,
     * nombres de tratamientos y gestores, llegada vigente de cada parada) --
     * los listados no hacen N+1.
     *
     * @param  EloquentCollection<int, UnloadReception>  $receptions
     * @return array{treatments: Collection<int, string>, organizations: Collection<int, string>, arrivals: Collection<int, string>}
     */
    public static function plantContext(EloquentCollection $receptions): array
    {
        $receptions->loadMissing([...self::PLANT_RELATIONS, 'groups' => fn ($query) => $query->orderBy('id'), ...self::CONCILIATION_RELATIONS, ...self::WEIGHT_DISTRIBUTION_RELATIONS]);
        $groups = $receptions->flatMap(fn (UnloadReception $reception) => $reception->groups);

        return [
            'treatments' => Treatment::query()->whereIn('id', $groups->pluck('treatment_id')->unique()->all())->pluck('name', 'id'),
            'organizations' => Organization::query()->whereIn('id', $groups->pluck('gestor_organization_id')->unique()->all())->pluck('legal_name', 'id'),
            'arrivals' => TransportRouteCheckpoint::query()
                ->whereIn('transport_route_stop_id', $receptions->pluck('transport_route_stop_id')->unique()->all())
                ->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL)
                ->active()
                ->pluck('recorded_at', 'transport_route_stop_id'),
        ];
    }

    /**
     * Hallazgo 5: filas del listado de la planta con el contexto por lote.
     *
     * @param  EloquentCollection<int, UnloadReception>  $receptions
     * @return list<array<string, mixed>>
     */
    public static function presentPlantList(EloquentCollection $receptions, User $actor): array
    {
        $context = self::plantContext($receptions);

        return $actor->rememberingPermissions(fn () => $receptions
            ->map(fn (UnloadReception $reception) => self::presentForPlant($reception, $actor, $context))->values()->all());
    }

    /**
     * Hallazgo 5: filas del listado del transportador con el contexto por lote.
     *
     * @param  EloquentCollection<int, UnloadReception>  $receptions
     * @return list<array<string, mixed>>
     */
    public static function presentCarrierList(EloquentCollection $receptions, User $actor): array
    {
        $context = self::plantContext($receptions);

        return $actor->rememberingPermissions(fn () => $receptions
            ->map(fn (UnloadReception $reception) => self::presentForCarrierList($reception, $actor, $context))->values()->all());
    }

    /** Spec 019 (R10): la conciliación de cada grupo, en una consulta por lote (sin N+1). */
    private const CONCILIATION_RELATIONS = [
        'groups.conciliation:id,uuid,unload_reception_group_id,reference_number,conciliation_status_id,agreed_quantity_kg,agreed_at',
        'groups.conciliation.conciliationStatus:id,code',
    ];

    /**
     * Spec 019 (US4, T031, contracts §7, research R10): estado de la
     * conciliación del grupo para el badge de la 015. `null` si el grupo está
     * dentro de tolerancia; `NONE` si la requiere y nadie la ha abierto.
     *
     * T034b (H7, decisión del usuario 2026-11-22): sin `conciliations.read`
     * (p. ej. la tripulación) solo el estado, sin enlace ni cantidad. El
     * permiso lo calcula una vez el llamador (revisión de código, hallazgo 3).
     *
     * @return array{status: string, uuid: ?string, reference_number: ?string, agreed_quantity_kg: ?string}|null
     */
    private static function conciliationBadge(UnloadReceptionGroup $group, bool $canReadConciliations): ?array
    {
        if (! $group->requires_conciliation) {
            return null;
        }

        $conciliation = $canReadConciliations ? $group->conciliation : null;

        return [
            'status' => $group->conciliation === null ? self::CONCILIATION_NONE : $group->conciliation->conciliationStatus->code,
            'uuid' => $conciliation?->uuid,
            'reference_number' => $conciliation?->reference_number,
            'agreed_quantity_kg' => $conciliation?->agreed_quantity_kg,
        ];
    }

    /**
     * Spec 020 (T042, contracts §7): la distribución del descargue, en una
     * consulta por lote. Los grupos y su conciliación ya los carga
     * `CONCILIATION_RELATIONS`.
     */
    private const WEIGHT_DISTRIBUTION_RELATIONS = WeightDistributionSummary::DISTRIBUTION_RELATIONS;

    /** Spec 019 (contracts §7): el grupo requiere conciliación y nadie la ha abierto. */
    public const CONCILIATION_NONE = 'NONE';

    /** T029 (N3): quién registró el peso recibido según el modo: `CARRIER` (EXTERNAL) o `PLANT` (PLATFORM). */
    public const DECLARED_BY_CARRIER = 'CARRIER';

    public const DECLARED_BY_PLANT = 'PLANT';

    private static function receivedWeightDeclaredBy(UnloadReception $reception): string
    {
        return $reception->isPlatform() ? self::DECLARED_BY_PLANT : self::DECLARED_BY_CARRIER;
    }

    /**
     * US4 (R3): ítems de esta recepción que ya pasaron por un descargue
     * ANTERIOR del recorrido (llegan como remanente).
     *
     * @return list<int>
     */
    private static function remainderItemIds(UnloadReception $reception): array
    {
        $itemIds = $reception->groups->flatMap(fn (UnloadReceptionGroup $group) => $group->items->pluck('transport_schedule_item_id'))->all();

        if ($itemIds === []) {
            return [];
        }

        return UnloadReceptionGroupItem::query()
            ->join('unload_reception_groups as g', 'g.id', '=', 'unload_reception_group_items.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_route_stops as st', 'st.id', '=', 'r.transport_route_stop_id')
            ->where('r.transport_route_id', $reception->transport_route_id)
            ->where('st.stop_sequence', '<', TransportRouteStop::query()->whereKey($reception->transport_route_stop_id)->value('stop_sequence'))
            ->whereIn('unload_reception_group_items.transport_schedule_item_id', $itemIds)
            ->distinct()
            ->pluck('unload_reception_group_items.transport_schedule_item_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @param  Collection<int, UnloadReceptionGroupItem>  $items */
    private static function sumLoaded(Collection $items): string
    {
        return $items->whereNotNull('loaded_weight_kg')
            ->reduce(fn (string $carry, $item) => bcadd($carry, (string) $item->loaded_weight_kg, 3), '0.000');
    }

    /**
     * FR-004: los residuos sin peso de cada grupo, con su nombre y parada.
     *
     * @param  Collection<int, UnloadReceptionGroup>  $groups
     * @return array<int, list<array{transport_schedule_item_id: int, waste_name: ?string, stop_sequence: ?int}>>
     */
    private static function itemsWithoutWeight(Collection $groups): array
    {
        $missing = $groups->flatMap(fn (UnloadReceptionGroup $group) => $group->items->whereNull('loaded_weight_kg'));

        if ($missing->isEmpty()) {
            return [];
        }

        $scheduleItems = TransportScheduleItem::query()
            ->with('waste:id,name')
            ->whereIn('id', $missing->pluck('transport_schedule_item_id')->all())
            ->get(['id', 'transport_schedule_id', 'waste_id'])
            ->keyBy('id');
        $sequences = TransportRouteStop::query()
            ->whereIn('transport_schedule_id', $scheduleItems->pluck('transport_schedule_id')->unique()->all())
            ->pluck('stop_sequence', 'transport_schedule_id');

        return $missing->groupBy('unload_reception_group_id')
            ->map(fn (Collection $items) => $items->map(function ($item) use ($scheduleItems, $sequences) {
                $scheduleItem = $scheduleItems->get($item->transport_schedule_item_id);

                return [
                    'transport_schedule_item_id' => (int) $item->transport_schedule_item_id,
                    'waste_name' => $scheduleItem?->waste?->name,
                    'stop_sequence' => $scheduleItem === null ? null : ($sequences[$scheduleItem->transport_schedule_id] ?? null),
                ];
            })->values()->all())
            ->all();
    }
}
