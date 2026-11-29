<?php

namespace App\Http\Resources;

use App\Http\Controllers\Api\Admin\CollectionStopQuantityController;
use App\Models\ManifestLoad;
use App\Models\Person;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteSegment;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use App\Policies\ManifestLoadPolicy;
use App\Services\CollectionRouteCrew;
use App\Services\CollectionRouteEditor;
use App\Services\CollectionRouteExecution;
use App\Services\CollectionRouteLoadCalculator;
use App\Services\CollectionRouteStopTransfer;
use App\Services\CollectionStopAdditionalWaste;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\GeoCapabilities;
use App\Services\LoadMeasurementService;
use App\Services\RouteKmService;
use Illuminate\Support\Collection;

/**
 * Spec 012 (contracts/api.md "GET /collection-routes/{id}", T032): vista
 * COMPLETA de un recorrido, solo para la organización que programa y el
 * personal de EcoLink. El Gestor de la cadena usa
 * {@see CollectionRouteReadOnlyView}, armada desde cero.
 *
 * Carga acotada en una sola pasada (sin N+1): paradas -> programación ->
 * ítems -> residuo/unidad/evaluación.
 */
class CollectionRouteResource
{
    /** Columnas de persona de la spec 009 (decisión 15, Ley 1581). */
    public const PERSON_COLUMNS = 'id,full_name,document_type,document_number';

    /**
     * Spec 012b (R7): columnas de ubicación de las sedes que esta vista ya
     * muestra (base, recolecciones, plantas). Solo para armar `location`
     * (lat/lng solo CONFIRMED) y `missing_locations`; nunca `suggested_*`.
     */
    public const BRANCH_LOCATION_COLUMNS = 'organization_id,location_status,latitude,longitude,location_confirmed_by_organization_id';

    public const RELATIONS = [
        'transportStatus:id,code,name',
        'vehicle',
        'driver:id,person_id',
        'driver.person:'.self::PERSON_COLUMNS,
        'assistant:id,person_id',
        'assistant.person:'.self::PERSON_COLUMNS,
        'startBranch:id,name,'.self::BRANCH_LOCATION_COLUMNS,
    ];

    public const STOP_RELATIONS = [
        'transportSchedule:id,schedule_number,waste_service_request_id,source_branch_id,pickup_window_start,pickup_window_end,transport_status_id',
        'transportSchedule.transportStatus:id,code',
        'transportSchedule.wasteServiceRequest:id,request_code,flow_type,is_exclusive_service,organization_id,counterparty_organization_id,gestor_organization_id',
        'transportSchedule.wasteServiceRequest.organization:id,legal_name',
        'transportSchedule.sourceBranch:id,name,address,locality_id,municipality_id,'.self::BRANCH_LOCATION_COLUMNS,
        'transportSchedule.sourceBranch.locality:id,name',
        'transportSchedule.items.waste:id,name,code',
        'transportSchedule.items.measurementUnit:id,code',
        // Spec 014 (US5): la marca del residuo agregado en el punto y su retiro.
        'transportSchedule.items.wasteServiceRequestItem:id,waste_treatment_approval_id,added_on_site_at,withdrawn_at',
        'transportSchedule.items.wasteServiceRequestItem.wasteTreatmentApproval:id,branch_treatment_id',
        'transportSchedule.items.wasteServiceRequestItem.wasteTreatmentApproval.branchTreatment:id,branch_id',
        'unloadBranch:id,name,'.self::BRANCH_LOCATION_COLUMNS,
        'unloadRequest:id,request_number,unload_request_status_id',
        'unloadRequest.unloadRequestStatus:id,code,name',
    ];

    /**
     * Spec 016 (contracts "Cambios en respuestas existentes"): qué vista del
     * recorrido recibe el actor, en el detalle y en los listados. `read_only`
     * se mantiene: es `true` en `chain` y `past_crew`.
     */
    public const VIEW_FULL = 'full';

    public const VIEW_CHAIN = 'chain';

    public const VIEW_PAST_CREW = 'past_crew';

    /** Hallazgo 7: estados en que se calcula `missing_crew` (antes de confirmar y de poner en ruta). */
    public const CREW_CHECK_STATUSES = ['BOR', 'CONF'];

    /**
     * `$withOrganization`: el `organization_id` de quien programa, solo para
     * el personal de EcoLink (lo necesita para pedir `unload-branches`). La
     * vista de solo lectura del Gestor de la cadena no pasa por aquí.
     *
     * @return array<string, mixed>
     */
    public static function present(TransportRoute $route, bool $withOrganization = false): array
    {
        $route->loadMissing(self::RELATIONS);
        // Spec 013 (contracts "collect"): el manifiesto vigente de cada recolección.
        $stops = $route->stops()->with([...self::STOP_RELATIONS, 'transportSchedule.activeManifestLoad' => fn ($query) => $query->select(['id', 'transport_schedule_id', 'manifest_number', 'manifest_status_id', 'is_active'])->with('manifestStatus:id,code,name')->withCount('signatures'), 'unloadReception:id,transport_route_stop_id,status,mode,requires_conciliation'])->get();

        // Spec 014 (FR-024, contracts §2): todas las marcas en una consulta, con autor y anulador.
        $checkpoints = $route->checkpoints()
            ->with(['recordedBy:id,username,person_id', 'recordedBy.person:id,full_name', 'voidedBy:id,username,person_id', 'voidedBy.person:id,full_name'])
            ->orderBy('recorded_at')->orderBy('id')
            ->get();
        $actor = request()->user();
        // Hallazgo 7 (revisión de código): la ficha que da alcance al actor
        // por asignación se resuelve una sola vez por respuesta (null si no
        // ve solo lo asignado).
        $assignedPersonnelId = $actor !== null && CollectionRoutePolicy::seesOnlyAssigned($actor)
            ? (int) CollectionRoutePolicy::assignablePersonnel($actor)?->id
            : null;
        $context = [
            'checkpoints' => $checkpoints->groupBy(fn (TransportRouteCheckpoint $checkpoint) => (int) $checkpoint->transport_route_stop_id),
            'executing' => $route->transportStatus?->code === 'EJEC' && $checkpoints->contains(fn (TransportRouteCheckpoint $checkpoint) => $checkpoint->transport_route_stop_id === null && $checkpoint->checkpoint_type === TransportRouteCheckpoint::TYPE_DEPARTURE && ! $checkpoint->isVoided()),
            'can_execute' => $actor !== null && app(CollectionRoutePolicy::class)->execute($actor, $route),
            // Spec 014 (US5, FR-028): agregar un residuo en el punto es solo de Logística.
            'can_manage' => $actor !== null && app(CollectionRoutePolicy::class)->manage($actor, $route),
            // Spec 028 (Clarification 21): corregir la cargada desde la parada.
            'can_correct_loaded' => CollectionStopQuantityController::mayCorrectLoaded($actor, $route),
            // Spec 014 (US4, contracts §2, research R5): solo la última marca
            // vigente del recorrido puede anularse, y nunca en FIN o CANC.
            'can_void' => $actor !== null && ! in_array($route->transportStatus?->code, ['FIN', 'CANC'], true) && app(CollectionRoutePolicy::class)->voidCheckpoint($actor, $route),
            'last_active_id' => $checkpoints->reject(fn (TransportRouteCheckpoint $checkpoint) => $checkpoint->isVoided())->last()?->id,
        ];
        $startDeparture = self::activeOf($context['checkpoints']->get(0, collect()), TransportRouteCheckpoint::TYPE_DEPARTURE);

        // Spec 016 (aclaración 7, R7): quien salió del recorrido lo ve en solo
        // lectura y solo con las paradas que ejecutó (marca vigente suya o
        // `executed_by`); `CollectionRoutePolicy::view` ya lo dejó entrar.
        $readOnly = $actor !== null && $assignedPersonnelId !== null && ! CollectionRoutePolicy::isAssignedTo($actor, $route);
        $visibleStops = $readOnly ? self::ownStops($stops, $checkpoints, (int) $actor->id) : $stops;

        // Spec 016 (aclaración 20, M1): a `past_crew`, sin km ni trazado por parada.
        $context['past_crew'] = $readOnly;
        // Ajuste de la prueba en navegador (aclaración 20): en `past_crew`,
        // qué manifiestos de sus paradas puede abrir (`ManifestLoadPolicy::view`;
        // p. ej., no el de una parada suya que firmó otro). En las demás vistas, todos.
        $context['viewable_manifest_ids'] = $readOnly ? self::viewableManifestIds($visibleStops, $actor) : null;

        if ($readOnly && $startDeparture?->recorded_by !== $actor->id) {
            $startDeparture = null;
        }

        // Spec 016 (R4, contracts "Cambios en respuestas existentes"): qué
        // recolecciones se pueden traspasar, con la MISMA regla del servicio
        // (`CollectionRouteStopTransfer::eligibleStopIds()`, consultas
        // acotadas). Solo en la vista `full` de quien gestiona y con el
        // origen Confirmado o En ruta; a la tripulación y a `past_crew`, false.
        $context['transferable_ids'] = ! $readOnly && $context['can_manage'] && in_array($route->transportStatus?->code, CollectionRouteStopTransfer::SOURCE_STATUSES, true)
            ? array_flip(CollectionRouteStopTransfer::eligibleStopIds($stops))
            : [];

        $capacityKg = $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityKg($route->vehicle);
        $capacityM3 = $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityM3($route->vehicle);
        $totals = CollectionRouteLoadCalculator::calculate($route, $stops, $capacityKg, $capacityM3, $route->startBranch?->hasConfirmedLocation() ?? false);

        // Spec 012b (US2, US3, contracts): tramos, estado del cálculo, sedes
        // por confirmar y capacidades, sin consultas por parada.
        $km = app(RouteKmService::class);
        $plan = $km->plan($route, $route->startBranch, $stops);
        $capabilities = app(GeoCapabilities::class)->forRequest();

        $presented = [
            'id' => $route->id,
            'route_code' => $route->route_code,
            'version' => $route->version,
            'read_only' => $readOnly,
            // Spec 016: vista explícita (`full` | `chain` | `past_crew`); la de la cadena la arma `CollectionRouteReadOnlyView`.
            'view' => $readOnly ? self::VIEW_PAST_CREW : self::VIEW_FULL,
            'status' => $route->transportStatus === null ? null : ['code' => $route->transportStatus->code, 'name' => $route->transportStatus->name],
            'route_date' => $route->route_date?->toDateString(),
            'departure_at' => $route->departure_at?->toJSON(),
            'planned_end_at' => $route->planned_end_at?->toJSON(),
            'vehicle' => $route->vehicle === null ? null : [
                'id' => $route->vehicle->id,
                'plate_number' => $route->vehicle->plate_number,
                'capacity_kg' => $capacityKg,
                'capacity_m3' => $capacityM3,
                'is_assignable' => CollectionRouteEditor::vehicleProblem($route->vehicle) === null,
            ],
            // Spec 014 (T049b, aclaración 27, H6): al Conductor/Auxiliar no se le
            // devuelve el documento del otro miembro de la tripulación.
            'driver' => self::personnel($route->driver, self::showsCrewDocument($assignedPersonnelId, $route->driver)),
            'assistant' => self::personnel($route->assistant, self::showsCrewDocument($assignedPersonnelId, $route->assistant)),
            // Spec 014 (US6, T071, aclaración 30): quién de la tripulación no
            // tiene cuenta activa ligada (misma forma que el 422
            // `CREW_ACCOUNT_REQUIRED`), para avisar antes de confirmar. Solo
            // a quien gestiona el recorrido; al resto, null. Hallazgo 7: solo
            // se calcula en BOR y CONF (donde confirmar y poner en ruta lo
            // exigen); en EJEC, FIN y CANC, `[]`.
            'missing_crew' => ! $context['can_manage'] ? null : (in_array($route->transportStatus?->code, self::CREW_CHECK_STATUSES, true) ? CollectionRouteCrew::missingAccounts($route) : []),
            'start_branch' => $route->startBranch === null ? null : ['id' => $route->startBranch->id, 'name' => $route->startBranch->name, 'location' => $route->startBranch->locationPayload()],
            'observations' => $readOnly ? null : $route->observations,
            // Spec 016 (T020, M1, aclaración 20): a quien salió, sin totales
            // globales ni trazado del recorrido completo.
            'return_leg_km' => $readOnly ? null : self::number($route->return_leg_km),
            'return_leg_km_source' => $readOnly ? null : $route->return_leg_km_source,
            'return_leg_duration_seconds' => $readOnly ? null : $route->return_leg_duration_seconds,
            'return_leg_geometry' => $readOnly ? null : $route->return_leg_geometry,
            'total_km' => $readOnly ? null : $totals['total_km'],
            'km_is_partial' => $readOnly ? false : $totals['km_is_partial'],
            'total_duration_seconds' => $readOnly ? null : $route->total_duration_seconds,
            'km_calculation' => self::kmCalculation($route),
            'branch_location_changed_at' => $route->branch_location_changed_at?->toJSON(),
            'capabilities' => self::capabilities($route, $stops, $capabilities),
            'missing_locations' => $readOnly ? [] : $km->missingLocations($plan, request()->user()),
            'pickup_count' => $visibleStops->where('stop_type', TransportRouteStop::TYPE_PICKUP)->count(),
            'unload_count' => $visibleStops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->count(),
            'max_load_kg' => $readOnly ? null : $totals['max_kg'],
            'max_load_m3' => $readOnly ? null : $totals['max_m3'],
            'has_missing_weight' => $readOnly ? false : $totals['has_missing_weight'],
            'has_missing_volume' => $readOnly ? false : $totals['has_missing_volume'],
            'is_exclusive' => self::isExclusive($stops),
            'cancellation_reason' => $route->cancellation_reason,
            'confirmed_at' => $route->confirmed_at?->toJSON(),
            'started_at' => $route->started_at?->toJSON(),
            'start_departure' => self::checkpoint($startDeparture, self::canVoid($startDeparture, null, $context)),
            'finished_at' => $route->finished_at?->toJSON(),
            'cancelled_at' => $route->cancelled_at?->toJSON(),
            // Spec 016 (R1, FR-011, contracts): historia de tramos (vehículo y tripulación por período).
            // Aclaración 19 (T020, M3, Ley 1581): la tripulación (vigente o que
            // salió) ve los tramos sin el motivo.
            'segments' => self::segments($route, withReason: $assignedPersonnelId === null),
            'stops' => $visibleStops->map(fn (TransportRouteStop $stop) => self::stop($stop, $totals['stops'][$stop->id] ?? null, $route, $context))->values()->all(),
            'warnings' => $readOnly ? [] : [...CollectionRouteEditor::warnings($route, $stops, $totals), ...self::locationChangedWarnings($route)],
        ];

        return $withOrganization ? ['organization_id' => (int) $route->organization_id, ...$presented] : $presented;
    }

    /**
     * Spec 016 (aclaración 7, R7): paradas con una marca vigente del usuario
     * o cuyo resultado registró (`executed_by`). Sin consultas: usa las
     * paradas y las marcas ya cargadas.
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     * @param  Collection<int, TransportRouteCheckpoint>  $checkpoints
     * @return Collection<int, TransportRouteStop>
     */
    private static function ownStops(Collection $stops, Collection $checkpoints, int $userId): Collection
    {
        $marked = $checkpoints
            ->filter(fn (TransportRouteCheckpoint $checkpoint) => $checkpoint->transport_route_stop_id !== null && ! $checkpoint->isVoided() && (int) $checkpoint->recorded_by === $userId)
            ->map(fn (TransportRouteCheckpoint $checkpoint) => (int) $checkpoint->transport_route_stop_id)
            ->all();

        return $stops->filter(fn (TransportRouteStop $stop) => (int) $stop->executed_by === $userId || in_array((int) $stop->id, $marked, true))->values();
    }

    /**
     * Spec 012b, M3 (revisión de seguridad 2026-11-10): otra organización
     * cambió la ubicación de una sede del recorrido y sus km se recalcularon.
     *
     * @return list<array{code: string, at: string, message: string}>
     */
    private static function locationChangedWarnings(TransportRoute $route): array
    {
        if ($route->branch_location_changed_at === null) {
            return [];
        }

        return [[
            'code' => 'BRANCH_LOCATION_CHANGED',
            'at' => $route->branch_location_changed_at->toJSON(),
            'message' => 'La ubicación de una sede cambió; km recalculados ('.$route->branch_location_changed_at->timezone(config('app.timezone'))->format('d/m/Y H:i').').',
        ]];
    }

    /**
     * Spec 012b (contracts `km_calculation`): estado del cálculo y la
     * atribución del proveedor (FR-023), que entrega el backend.
     *
     * @return array{status: string, requested_at: string|null, finished_at: string|null, message: string|null, attribution: string}
     */
    public static function kmCalculation(TransportRoute $route): array
    {
        return [
            'status' => $route->km_calc_status ?? TransportRoute::KM_IDLE,
            'requested_at' => $route->km_calc_requested_at?->toJSON(),
            'finished_at' => $route->km_calc_finished_at?->toJSON(),
            'message' => $route->km_calc_message,
            'attribution' => app(RoutingService::class)->attribution(),
        ];
    }

    /**
     * Spec 012b (R10, contracts `capabilities`): `suggest_order` es false
     * fuera de BOR/CONF, con servicio exclusivo (US4-6) o sin optimizador.
     *
     * Hallazgo web 2026-11-10: `routing_reason` dice por qué no hay km.
     *   - `NOT_CONFIGURED` / `QUOTA_EXCEEDED` del servicio (`routing: false`);
     *   - si el servicio está disponible ahora pero la última corrida del job
     *     de ESTE recorrido terminó `UNAVAILABLE` o `QUOTA_EXCEEDED` (caída o
     *     tope diario de la organización), ese estado (`routing: true`: se
     *     puede reintentar "Calcular km").
     *
     * @param  array{routing: bool, routing_reason: string|null, optimization: bool, optimization_reason: string|null}  $capabilities
     * @return array{routing: bool, routing_reason: string|null, optimization: bool, suggest_order: bool, suggest_order_reason: string|null}
     */
    private static function capabilities(TransportRoute $route, iterable $stops, array $capabilities): array
    {
        $reason = match (true) {
            ! in_array($route->transportStatus?->code, ['BOR', 'CONF'], true) => 'STATUS',
            self::isExclusive($stops) => 'EXCLUSIVE_SERVICE',
            default => $capabilities['optimization_reason'],
        };

        $routingReason = $capabilities['routing_reason']
            ?? (in_array($route->km_calc_status, [TransportRoute::KM_UNAVAILABLE, TransportRoute::KM_QUOTA_EXCEEDED], true) ? $route->km_calc_status : null);

        return [
            'routing' => $capabilities['routing'],
            'routing_reason' => $routingReason,
            'optimization' => $capabilities['optimization'],
            'suggest_order' => $reason === null,
            'suggest_order_reason' => $reason,
        ];
    }

    /** US7: el recorrido lleva una solicitud con servicio exclusivo. */
    public static function isExclusive(iterable $stops): bool
    {
        foreach ($stops as $stop) {
            if ($stop->isPickup() && $stop->transportSchedule?->wasteServiceRequest?->is_exclusive_service) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>|null  $computed
     * @param  array{checkpoints: Collection<int, Collection<int, TransportRouteCheckpoint>>, executing: bool, can_execute: bool, can_manage: bool, can_void: bool, last_active_id: int|null, transferable_ids: array<int, int>, past_crew?: bool, viewable_manifest_ids?: array<int, true>|null}  $context
     * @return array<string, mixed>
     */
    private static function stop(TransportRouteStop $stop, ?array $computed, TransportRoute $route, array $context): array
    {
        $stopCheckpoints = $context['checkpoints']->get($stop->id, collect());
        $arrival = self::activeOf($stopCheckpoints, TransportRouteCheckpoint::TYPE_ARRIVAL);
        $departure = self::activeOf($stopCheckpoints, TransportRouteCheckpoint::TYPE_DEPARTURE);
        $hideKm = $context['past_crew'] ?? false;

        $base = [
            'id' => $stop->id,
            'stop_sequence' => $stop->stop_sequence,
            'stop_type' => $stop->stop_type,
            'execution_status' => $stop->execution_status,
            // Spec 016 (aclaración 20, M1): a quien salió, sin km, acumulado ni
            // trazado del tramo -- el acumulado revelaría el `total_km` oculto.
            'leg_km' => $hideKm ? null : self::number($stop->leg_km),
            'leg_km_source' => $hideKm ? null : $stop->leg_km_source,
            'leg_duration_seconds' => $hideKm ? null : $stop->leg_duration_seconds,
            'leg_geometry' => $hideKm ? null : $stop->leg_geometry,
            'cumulative_km' => $hideKm ? null : ($computed['cumulative_km'] ?? null),
            'load_after' => $hideKm ? null : ($computed['load_after'] ?? null),
            'executed_at' => $stop->executed_at?->toJSON(),
            // Spec 014 (FR-024, FR-015, contracts §2).
            'checkpoints' => [
                'arrival' => self::checkpoint($arrival, self::canVoid($arrival, $stop, $context)),
                'departure' => self::checkpoint($departure, self::canVoid($departure, $stop, $context)),
                'dwell_seconds' => $arrival === null || $departure === null ? null : (int) $arrival->recorded_at->diffInSeconds($departure->recorded_at),
                'voided' => $stopCheckpoints->filter(fn (TransportRouteCheckpoint $checkpoint) => $checkpoint->isVoided())->map(fn (TransportRouteCheckpoint $checkpoint) => [
                    'id' => $checkpoint->id,
                    'checkpoint_type' => $checkpoint->checkpoint_type,
                    'recorded_at' => $checkpoint->recorded_at->toJSON(),
                    'recorded_by' => self::checkpointUser($checkpoint->recordedBy),
                    'voided_at' => $checkpoint->voided_at->toJSON(),
                    'voided_by' => self::checkpointUser($checkpoint->voidedBy),
                    'void_reason' => $checkpoint->void_reason,
                ])->values()->all(),
            ],
            'permissions' => self::stopPermissions($stop, $arrival, $departure, $context),
            'transferable' => isset($context['transferable_ids'][$stop->id]),
        ];

        if (! $stop->isPickup()) {
            return [
                ...$base,
                'unload_branch' => $stop->unloadBranch === null ? null : ['id' => $stop->unloadBranch->id, 'name' => $stop->unloadBranch->name, 'organization_id' => $stop->unloadBranch->organization_id, 'location' => $stop->unloadBranch->locationPayload()],
                'planned_arrival_at' => $stop->planned_arrival_at?->toJSON(),
                'unload_request' => $stop->unloadRequest === null ? null : [
                    'id' => $stop->unloadRequest->id,
                    'request_number' => $stop->unloadRequest->request_number,
                    'status' => $stop->unloadRequest->unloadRequestStatus?->only(['code', 'name']),
                ],
                // Spec 015 (contracts §1): estado de la recepción del punto, sin crearla
                // (se abre con GET …/reception); carga ansiosa en present().
                'reception' => $stop->unloadReception === null ? null : [
                    'id' => $stop->unloadReception->id,
                    'status' => $stop->unloadReception->status,
                    'mode' => $stop->unloadReception->mode,
                    'requires_conciliation' => (bool) $stop->unloadReception->requires_conciliation,
                ],
            ];
        }

        $schedule = $stop->transportSchedule;
        $serviceRequest = $schedule?->wasteServiceRequest;
        $branch = $schedule?->sourceBranch;

        return [
            ...$base,
            'transport_schedule_id' => $schedule?->id,
            'schedule_number' => $schedule?->schedule_number,
            'service_request' => $serviceRequest === null ? null : [
                'id' => $serviceRequest->id,
                'request_code' => $serviceRequest->request_code,
                'flow_type' => $serviceRequest->effectiveFlowType(),
                'is_exclusive_service' => (bool) $serviceRequest->is_exclusive_service,
            ],
            'generator' => $serviceRequest?->organization === null ? null : ['id' => $serviceRequest->organization->id, 'legal_name' => $serviceRequest->organization->legal_name],
            'branch' => $branch === null ? null : [
                'id' => $branch->id,
                'name' => $branch->name,
                'address' => $branch->address,
                'locality' => $branch->locality === null ? null : ['id' => $branch->locality->id, 'name' => $branch->locality->name],
                'location' => $branch->locationPayload(),
            ],
            'pickup_window_start' => $schedule?->pickup_window_start?->toJSON(),
            'pickup_window_end' => $schedule?->pickup_window_end?->toJSON(),
            'unload_stop_id' => $stop->unload_stop_id,
            // Spec 014 (FR-035): el residuo retirado sale de la carga del punto
            // (sigue visible como retirado en la solicitud de servicio).
            'items' => ($schedule?->items ?? collect())->reject(fn (TransportScheduleItem $item) => ! $item->is_active && $item->wasteServiceRequestItem?->withdrawn_at !== null)->map(fn (TransportScheduleItem $item) => [
                'id' => $item->id,
                'waste_service_request_item_id' => $item->waste_service_request_item_id,
                'waste' => $item->waste === null ? null : ['id' => $item->waste->id, 'name' => $item->waste->name, 'code' => $item->waste->code],
                'scheduled_quantity' => self::number($item->scheduled_quantity),
                'container_quantity' => $item->container_quantity,
                'measurement_unit' => $item->measurementUnit === null ? null : ['code' => $item->measurementUnit->code],
                'estimated_weight_kg' => self::number($item->estimated_weight_kg),
                'estimated_volume_m3' => self::number($item->estimated_volume_m3),
                'actual_quantity' => self::number($item->actual_quantity),
                'actual_weight_kg' => self::number($item->actual_weight_kg),
                'actual_volume_m3' => self::number($item->actual_volume_m3),
                // Spec 014 (US5, contracts §3): "Incluido en sitio a solicitud del Generador".
                'added_on_site' => $item->wasteServiceRequestItem?->added_on_site_at !== null,
                // Spec 028 (Clarification 21, B4): el botón de corregir la cargada.
                'can_correct_loaded' => ($context['can_correct_loaded'] ?? false) && $item->is_active
                    && in_array($stop->execution_status, CollectionStopQuantityController::CORRECTABLE_STOP_STATUSES, true),
            ])->values()->all(),
            'missing_weight' => $computed['stop_missing_weight'] ?? false,
            'missing_volume' => $computed['stop_missing_volume'] ?? false,
            'not_collected_reason' => $stop->not_collected_reason,
            'manifest_load' => self::manifestLoad($schedule, $context['viewable_manifest_ids'] ?? null),
            // Spec 013, quinta ronda: Recogida antes de la 013 y sin manifiesto -> botón "Generar manifiesto".
            'can_generate_manifest' => CollectionRouteExecution::canGenerateManifest($route, $stop),
        ];
    }

    /**
     * Spec 014 (contracts §2, research R4): qué botón de marca se ofrece. Es
     * guía de interfaz; el servidor revalida todo. `can_depart` no mira la
     * firma del manifiesto: el 422 `MANIFEST_NOT_SIGNED` enlaza a la firma
     * (US1-5). `can_void` va en cada marca (`canVoid()`, US4).
     * `can_add_additional_waste` (US5, FR-028): Logística, recolección
     * pendiente y sin manifiesto (`CollectionStopAdditionalWaste` revalida).
     *
     * @param  array{executing: bool, can_execute: bool, can_manage: bool}  $context
     * @return array{can_arrive: bool, can_depart: bool, can_add_additional_waste: bool}
     */
    private static function stopPermissions(TransportRouteStop $stop, ?TransportRouteCheckpoint $arrival, ?TransportRouteCheckpoint $departure, array $context): array
    {
        $canMark = $context['executing'] && $context['can_execute'];

        return [
            'can_arrive' => $canMark && $arrival === null && $stop->execution_status === TransportRouteStop::STATUS_PENDING,
            // Aclaraciones 21 y 23 (T023a, T023b): un punto SKIPPED o CANCELLED
            // con llegada vigente también sale.
            'can_depart' => $canMark && $arrival !== null && $departure === null
                && in_array($stop->execution_status, [TransportRouteStop::STATUS_COLLECTED, TransportRouteStop::STATUS_NOT_COLLECTED, TransportRouteStop::STATUS_UNLOADED, TransportRouteStop::STATUS_SKIPPED, TransportRouteStop::STATUS_CANCELLED], true),
            'can_add_additional_waste' => $context['can_manage'] && CollectionStopAdditionalWaste::isAddableStop($stop, $context['executing']),
        ];
    }

    /**
     * Spec 014 (US4, contracts §2, research R5, FR-016/FR-017): `can_void` de
     * una marca vigente -- el actor tiene el permiso, el recorrido no está
     * cerrado, es la última marca vigente del recorrido y, si es una llegada,
     * el punto no tiene manifiesto vigente ni resultado. Guía de interfaz:
     * `CollectionRouteCheckpoints::void()` revalida todo.
     *
     * @param  array{can_void: bool, last_active_id: int|null, transferable_ids: array<int, int>, past_crew?: bool}  $context
     */
    private static function canVoid(?TransportRouteCheckpoint $checkpoint, ?TransportRouteStop $stop, array $context): bool
    {
        if ($checkpoint === null || ! $context['can_void'] || $checkpoint->id !== $context['last_active_id']) {
            return false;
        }

        if ($checkpoint->checkpoint_type !== TransportRouteCheckpoint::TYPE_ARRIVAL || $stop === null) {
            return true;
        }

        $schedule = $stop->transportSchedule;
        $hasManifest = $stop->isPickup() && $schedule?->relationLoaded('activeManifestLoad') && $schedule->activeManifestLoad !== null;

        // Spec 015 (ajuste): un descargue con la recepción ya declarada tampoco.
        $receptionDeclared = ! $stop->isPickup() && $stop->relationLoaded('unloadReception')
            && $stop->unloadReception !== null && $stop->unloadReception->status !== UnloadReception::STATUS_OPEN;

        return ! $hasManifest && ! $receptionDeclared && ! in_array($stop->execution_status, [TransportRouteStop::STATUS_COLLECTED, TransportRouteStop::STATUS_NOT_COLLECTED, TransportRouteStop::STATUS_UNLOADED], true);
    }

    /** @param  Collection<int, TransportRouteCheckpoint>  $checkpoints */
    private static function activeOf(Collection $checkpoints, string $type): ?TransportRouteCheckpoint
    {
        return $checkpoints->first(fn (TransportRouteCheckpoint $checkpoint) => $checkpoint->checkpoint_type === $type && ! $checkpoint->isVoided());
    }

    /**
     * Spec 014 (contracts §2): `recorded_by` es null en las BACKFILL.
     *
     * Spec 014 (US4): `can_void` por marca (contracts §2).
     *
     * @return array{id: int, recorded_at: string, recorded_by: array{id: int, name: string|null}|null, source: string, can_void: bool}|null
     */
    private static function checkpoint(?TransportRouteCheckpoint $checkpoint, bool $canVoid = false): ?array
    {
        if ($checkpoint === null) {
            return null;
        }

        return [
            'id' => $checkpoint->id,
            'recorded_at' => $checkpoint->recorded_at->toJSON(),
            'recorded_by' => self::checkpointUser($checkpoint->recordedBy),
            'source' => $checkpoint->source,
            'can_void' => $canVoid,
        ];
    }

    /**
     * Spec 016 (contracts "Cambios en respuestas"): tramos del recorrido en
     * orden, en una consulta con sus recursos y autor.
     *
     * @return list<array{sequence: int, kind: string, vehicle: array{id: int, plate_number: string|null}|null, driver: array{id: int, name: string|null}|null, assistant: array{id: int, name: string|null}|null, started_at: string, recorded_by: array{name: string|null}|null, reason: string|null, source: string}>
     */
    private static function segments(TransportRoute $route, bool $withReason): array
    {
        $crew = fn (?TransportPersonnel $personnel) => $personnel === null ? null : ['id' => $personnel->id, 'name' => $personnel->person?->full_name];

        return $route->segments()
            ->with(['vehicle:id,plate_number', 'driver:id,person_id', 'driver.person:id,full_name', 'assistant:id,person_id', 'assistant.person:id,full_name', 'recordedBy:id,username,person_id', 'recordedBy.person:id,full_name'])
            ->get()
            ->map(fn (TransportRouteSegment $segment) => [
                'sequence' => $segment->sequence,
                'kind' => $segment->kind,
                'vehicle' => $segment->vehicle === null ? null : ['id' => $segment->vehicle->id, 'plate_number' => $segment->vehicle->plate_number],
                'driver' => $crew($segment->driver),
                'assistant' => $crew($segment->assistant),
                'started_at' => $segment->started_at->toJSON(),
                'recorded_by' => $segment->recordedBy === null ? null : ['name' => $segment->recordedBy->person?->full_name ?? $segment->recordedBy->username],
                'reason' => $withReason ? $segment->reason : null,
                'source' => $segment->source,
            ])
            ->values()
            ->all();
    }

    /** @return array{id: int, name: string|null}|null */
    private static function checkpointUser(?User $user): ?array
    {
        return $user === null ? null : ['id' => $user->id, 'name' => $user->person?->full_name ?? $user->username];
    }

    /**
     * Spec 013 (contracts "collect"): `{ id, manifest_number, status, signatures_done }`.
     *
     * @return array{id: int, manifest_number: string, status: array{code: string, name: string}|null, signatures_done: int}|null
     */
    /**
     * `can_view` (spec 016, ajuste de la prueba en navegador): en `past_crew`,
     * si `ManifestLoadPolicy::view` lo deja abrir; en las demás vistas, true.
     *
     * @param  array<int, true>|null  $viewableIds  null = todas las vistas salvo `past_crew`
     */
    private static function manifestLoad(mixed $schedule, ?array $viewableIds = null): ?array
    {
        $manifest = $schedule?->relationLoaded('activeManifestLoad') ? $schedule->activeManifestLoad : null;

        if ($manifest === null) {
            return null;
        }

        return [
            'id' => $manifest->id,
            'manifest_number' => $manifest->manifest_number,
            'status' => $manifest->manifestStatus?->only(['code', 'name']),
            'signatures_done' => (int) ($manifest->signatures_count ?? 0),
            'can_view' => $viewableIds === null || isset($viewableIds[(int) $manifest->id]),
        ];
    }

    /**
     * Manifiestos vigentes de las paradas visibles que el actor puede abrir
     * (`ManifestLoadPolicy::view`). Solo para `past_crew`, que ve pocas
     * paradas (las suyas); se cargan completos porque la Policy mira la
     * organización transportadora y el Generador.
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     * @return array<int, true>
     */
    private static function viewableManifestIds(Collection $stops, User $actor): array
    {
        $ids = $stops->map(fn (TransportRouteStop $stop) => $stop->transportSchedule?->activeManifestLoad?->id)->filter()->values()->all();

        if ($ids === []) {
            return [];
        }

        $policy = app(ManifestLoadPolicy::class);

        return ManifestLoad::query()->whereKey($ids)->get()
            ->filter(fn (ManifestLoad $manifest) => $policy->view($actor, $manifest))
            ->mapWithKeys(fn (ManifestLoad $manifest) => [(int) $manifest->id => true])
            ->all();
    }

    /**
     * `$withDocument = false` (T049b, aclaración 27): omite `document_type` y
     * `document_number`.
     *
     * @return array{id: int, person: array{full_name: string|null, document_type?: string|null, document_number?: string|null}|null}|null
     */
    public static function personnel(?TransportPersonnel $personnel, bool $withDocument = true): ?array
    {
        if ($personnel === null) {
            return null;
        }

        /** @var Person|null $person */
        $person = $personnel->person;

        return [
            'id' => $personnel->id,
            'person' => $person === null ? null : [
                'full_name' => $person->full_name,
                ...($withDocument ? [
                    'document_type' => $person->document_type,
                    'document_number' => $person->document_number,
                ] : []),
            ],
        ];
    }

    /**
     * Spec 014 (T049b, aclaración 27, H6): el actor con alcance por
     * asignación ve el documento solo de su propia ficha; el resto, siempre.
     * `$assignedPersonnelId`: null si el actor no ve solo lo asignado; 0 si
     * lo ve pero no tiene ficha que dé alcance.
     */
    private static function showsCrewDocument(?int $assignedPersonnelId, ?TransportPersonnel $personnel): bool
    {
        if ($assignedPersonnelId === null || $personnel === null) {
            return true;
        }

        return $assignedPersonnelId === (int) $personnel->id;
    }

    public static function number(mixed $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
