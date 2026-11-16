<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Resources\CollectionRouteReadOnlyView;
use App\Http\Resources\CollectionRouteResource;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Policies\CollectionRoutePolicy;
use App\Services\CollectionRouteCheckpoints;
use App\Services\CollectionRouteEditor;
use App\Services\CollectionRouteExecution;
use App\Services\CollectionRouteLifecycle;
use App\Services\CollectionRouteMissingManifests;
use App\Services\CollectionRouteReassignment;
use App\Services\CollectionRouteStopTransfer;
use App\Services\CollectionRouteVersionConflict;
use App\Services\CollectionStopAdditionalWaste;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoNotConfigured;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\GeoCapabilities;
use App\Services\Geo\GeoCircuitBreaker;
use App\Services\Geo\GeoDailyQuota;
use App\Services\LoadMeasurementService;
use App\Services\ManifestLoadVersionConflict;
use App\Services\RouteKmService;
use App\Services\RouteOrderSuggester;
use App\Services\SchedulingAuthorization;
use App\Services\SuggestOrderRejected;
use App\Services\UnloadTolerance;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012 -- Planificador de recorridos de recolección (contracts/api.md,
 * `/api/admin/collection-routes`). Un recorrido es una `transport_routes`
 * con `route_kind = TRIP` (research R1); sus recolecciones siguen siendo
 * `transport_schedules`, así que el Calendario, el mapa y el listado viejos
 * las siguen viendo (FR-033).
 *
 * Quién es quién (FR-013, FR-016, FR-017, `CollectionRoutePolicy`):
 *   - la organización que programa (dueña del recorrido) ve todo y opera;
 *   - el Gestor de una solicitud de cadena ve en SOLO LECTURA lo suyo
 *     (`CollectionRouteReadOnlyView`); en la delegada, nada;
 *   - el Generador no usa estos endpoints: ve sus recolecciones en su
 *     Solicitud de Cargue (FR-018).
 *
 * Toda escritura lleva `expected_version` y responde 409 con la versión
 * vigente si no coincide (FR-026, research R8).
 */
class CollectionRouteController extends Controller
{
    use DetectsConcurrencyErrors;
    use LogsSecurityEvents;

    /**
     * Spec 016 (aclaración 20, M1): campos de `summary()` que se ocultan en
     * la fila `past_crew` de "Mis recorridos".
     *
     * @var array<string, mixed>
     */
    private const PAST_CREW_HIDDEN_SUMMARY = [
        'pickup_count' => null,
        'unload_count' => null,
        'total_km' => null,
        'km_is_partial' => false,
        'max_load_kg' => null,
        'max_load_m3' => null,
        'has_missing_weight' => false,
        'has_missing_volume' => false,
    ];

    /** Hallazgo 3: valor de `scope` para "Mis recorridos". */
    public const SCOPE_ASSIGNED = 'assigned';

    public function __construct(private readonly CollectionRoutePolicy $policy) {}

    /**
     * Lista paginada. La organización que programa: sus recorridos. El
     * Gestor de la cadena: los que incluyen sus solicitudes (`read_only`).
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        $assignedOnly = CollectionRoutePolicy::seesOnlyAssigned($actor);
        // Spec 014 (revisión de código, hallazgo 3): `scope=assigned` ("Mis
        // recorridos") exige `transport_routes.read_assigned`, también al
        // usuario que además es LOGÍSTICA o ADMINISTRADOR.
        $explicitScope = $request->query('scope') === self::SCOPE_ASSIGNED;
        abort_unless($explicitScope ? $actor->hasPermission('transport_routes.read_assigned') : ($assignedOnly || $this->policy->viewAny($actor)), 403, 'No tiene permiso para consultar recorridos.');

        $filters = $request->validate([
            'scope' => ['sometimes', 'nullable', Rule::in([self::SCOPE_ASSIGNED])],
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'nullable', Rule::in(['BOR', 'CONF', 'EJEC', 'FIN', 'CANC'])],
            'vehicle_id' => ['sometimes', 'nullable', 'integer'],
            'organization_id' => ['sometimes', 'nullable', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        if ($explicitScope || $assignedOnly) {
            return $this->assignedIndex($actor, $filters, executionOrder: $explicitScope);
        }

        $tenantId = $actor->tenant_organization_id;

        if (! $actor->isPlatformStaff() && $tenantId === null) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 0]]);
        }

        $routes = TransportRoute::query()
            ->trips()
            ->when($actor->isPlatformStaff(), fn (Builder $query) => $query->when($filters['organization_id'] ?? null, fn (Builder $query, $organizationId) => $query->where('organization_id', $organizationId)))
            ->when(! $actor->isPlatformStaff(), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('organization_id', $tenantId)
                ->orWhereIn('id', CollectionRoutePolicy::chainGestorRoutes($tenantId)->select('transport_routes.id'))))
            ->when($filters['date_from'] ?? null, fn (Builder $query, $date) => $query->whereDate('route_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $query, $date) => $query->whereDate('route_date', '<=', $date))
            ->when($filters['status'] ?? null, fn (Builder $query, $code) => $query->whereHas('transportStatus', fn ($query) => $query->where('code', $code)))
            ->when($filters['vehicle_id'] ?? null, fn (Builder $query, $vehicleId) => $query->where('vehicle_id', $vehicleId))
            ->with(['transportStatus:id,code,name', 'vehicle:id,plate_number'])
            ->withExists(['stops as has_exclusive_pickup' => fn (Builder $query) => $query->whereHas('transportSchedule.wasteServiceRequest', fn ($query) => $query->where('is_exclusive_service', true))])
            ->orderByDesc('departure_at')
            ->paginate($filters['per_page'] ?? 15);

        $data = $routes->getCollection()->map(function (TransportRoute $route) use ($actor) {
            if ($actor->isPlatformStaff() || $route->organization_id === $actor->tenant_organization_id) {
                return [...self::summary($route), 'vehicle' => $route->vehicle?->only(['id', 'plate_number']), 'route_date' => $route->route_date?->toDateString(), 'read_only' => false, 'view' => CollectionRouteResource::VIEW_FULL];
            }

            return CollectionRouteReadOnlyView::present($route, (int) $actor->tenant_organization_id);
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $routes->currentPage(), 'last_page' => $routes->lastPage(), 'total' => $routes->total()],
        ]);
    }

    /**
     * Spec 014 (US3, T036, FR-020, FR-021, contracts §4): el Conductor/Auxiliar
     * ve solo los recorridos donde su ficha es conductor o auxiliar. Sin
     * ficha ligada (o inactiva) -> vacío con `meta.unlinked: true`.
     *
     * Hallazgo 5 (revisión de código): con `scope=assigned`
     * (`$executionOrder`) se ordena en el servidor para ejecutar -- En ruta
     * primero, luego Confirmados por salida ascendente, luego Finalizados
     * del más reciente al más viejo. Sin `scope`, el orden de siempre
     * (salida descendente).
     *
     * @param  array<string, mixed>  $filters
     */
    private function assignedIndex(User $actor, array $filters, bool $executionOrder = false): JsonResponse
    {
        $personnel = CollectionRoutePolicy::assignablePersonnel($actor);

        if ($personnel === null) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'total' => 0, 'unlinked' => true]]);
        }

        // Spec 016 (aclaración 7, R7): también los recorridos de los que salió, en solo lectura.
        $routes = CollectionRoutePolicy::crewVisibleRoutes($personnel, $actor)
            ->when($filters['date_from'] ?? null, fn (Builder $query, $date) => $query->whereDate('route_date', '>=', $date))
            ->when($filters['date_to'] ?? null, fn (Builder $query, $date) => $query->whereDate('route_date', '<=', $date))
            ->when($filters['status'] ?? null, fn (Builder $query, $code) => $query->whereHas('transportStatus', fn ($query) => $query->where('code', $code)))
            ->when($filters['vehicle_id'] ?? null, fn (Builder $query, $vehicleId) => $query->where('vehicle_id', $vehicleId))
            ->with(['transportStatus:id,code,name', 'vehicle:id,plate_number'])
            ->withExists(['stops as has_exclusive_pickup' => fn (Builder $query) => $query->whereHas('transportSchedule.wasteServiceRequest', fn ($query) => $query->where('is_exclusive_service', true))])
            ->when($executionOrder, fn (Builder $query) => self::orderForExecution($query), fn (Builder $query) => $query->orderByDesc('departure_at'))
            ->paginate($filters['per_page'] ?? 15);

        $data = $routes->getCollection()->map(function (TransportRoute $route) use ($personnel) {
            $readOnly = ! in_array((int) $personnel->id, [(int) $route->transport_personnel_id, (int) $route->assistant_personnel_id], true);

            return [
                ...self::summary($route),
                // Spec 016 (aclaración 20, M1): a quien salió, sin totales globales ni conteos del recorrido completo (igual que `CollectionRouteResource::present`).
                ...($readOnly ? self::PAST_CREW_HIDDEN_SUMMARY : []),
                'vehicle' => $route->vehicle?->only(['id', 'plate_number']), 'route_date' => $route->route_date?->toDateString(),
                'read_only' => $readOnly,
                // Spec 016: vista explícita; quien salió, `past_crew`.
                'view' => $readOnly ? CollectionRouteResource::VIEW_PAST_CREW : CollectionRouteResource::VIEW_FULL,
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $routes->currentPage(), 'last_page' => $routes->lastPage(), 'total' => $routes->total(), 'unlinked' => false],
        ]);
    }

    /**
     * Hallazgo 5: EJEC -> CONF (salida ascendente) -> FIN (finalización
     * descendente); el id desempata para que la paginación sea estable.
     *
     * @param  Builder<TransportRoute>  $query
     * @return Builder<TransportRoute>
     */
    private static function orderForExecution(Builder $query): Builder
    {
        $status = '(SELECT code FROM transport_statuses WHERE transport_statuses.id = transport_routes.transport_status_id)';

        return $query
            ->orderByRaw("CASE {$status} WHEN 'EJEC' THEN 0 WHEN 'CONF' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE WHEN {$status} = 'FIN' THEN NULL ELSE transport_routes.departure_at END ASC NULLS LAST")
            ->orderByRaw("CASE WHEN {$status} = 'FIN' THEN transport_routes.finished_at END DESC NULLS LAST")
            ->orderBy('transport_routes.id');
    }

    public function show(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();

        // Spec 016 (T020, M1): la solo lectura de quien salió se acepta aquí, explícitamente.
        if ($this->policy->view($actor, $route) || $this->policy->viewAsPastCrew($actor, $route)) {
            return response()->json(['collection_route' => CollectionRouteResource::present($route, self::exposesOrganization())]);
        }

        abort_unless($this->policy->viewAsChainGestor($actor, $route), 403, 'No tiene acceso a este recorrido.');

        return response()->json(['collection_route' => CollectionRouteReadOnlyView::present($route, (int) $actor->tenant_organization_id)]);
    }

    /** US1 (FR-001/FR-002): crea un recorrido en Borrador, con paradas opcionales. */
    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        $organizationId = $actor->isPlatformStaff() ? $request->integer('organization_id') ?: null : $actor->tenant_organization_id;

        abort_unless($this->policy->create($actor, $organizationId), 403, 'No tiene permiso para crear recorridos para esta organización.');

        return $this->withVersionConflict(function () use ($request, $actor, $organizationId) {
            $result = (new CollectionRouteEditor)->save(null, $request->except('organization_id'), $actor, $organizationId);
            $route = $result['route'];

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_CREATED', 'SUCCESS', "Recorrido '{$route->route_code}' creado.", $actor, [
                'transport_route_id' => $route->id, 'organization_id' => $organizationId,
            ]);

            return response()->json(['collection_route' => CollectionRouteResource::present($route, self::exposesOrganization())], 201);
        });
    }

    /**
     * US1/US5 (FR-023, FR-025): reemplaza cabecera y paradas. En Confirmado
     * es reprogramar: avisa a los Generadores afectados y actualiza las
     * Solicitudes de Descargue (`CollectionRouteLifecycle::reschedule()`).
     */
    public function update(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));

        return $this->withVersionConflict(function () use ($request, $route, $actor) {
            $result = CollectionRouteLifecycle::reschedule($route, $request->all(), $actor);
            $saved = $result['route'];

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_UPDATED', 'SUCCESS', "Recorrido '{$saved->route_code}' modificado.", $actor, [
                'transport_route_id' => $saved->id, 'organization_id' => $saved->organization_id, 'version' => $saved->version,
            ]);

            return response()->json([
                'collection_route' => CollectionRouteResource::present($saved, self::exposesOrganization()),
                'notified_generators' => $result['notified_generators'],
                'unload_requests_reset' => $result['unload_requests_reset'],
                'unload_requests_cancelled' => $result['unload_requests_cancelled'],
            ]);
        });
    }

    /**
     * US2 (FR-012, SC-002): tablero del día. Una consulta de vehículos y una
     * de recorridos con totales precalculados, sin cargar paradas.
     */
    public function board(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->viewAny($actor), 403, 'No tiene permiso para consultar recorridos.');

        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
            'organization_id' => [$actor->isPlatformStaff() ? 'required' : 'prohibited', 'integer'],
        ]);

        $organizationId = $actor->isPlatformStaff() ? (int) $data['organization_id'] : $actor->tenant_organization_id;
        abort_if($organizationId === null, 403, 'No tiene una organización asignada.');

        $routesByVehicle = TransportRoute::query()
            ->trips()
            ->where('organization_id', $organizationId)
            ->whereDate('route_date', $data['date'])
            ->whereHas('transportStatus', fn ($query) => $query->where('code', '!=', 'CANC'))
            ->with('transportStatus:id,code,name')
            ->withExists(['stops as has_exclusive_pickup' => fn (Builder $query) => $query->whereHas('transportSchedule.wasteServiceRequest', fn ($query) => $query->where('is_exclusive_service', true))])
            ->orderBy('departure_at')
            ->get()
            ->groupBy('vehicle_id');

        $vehicles = Vehicle::query()
            ->where('organization_id', $organizationId)
            ->with('vehicleType:id,name')
            ->orderBy('plate_number')
            ->get()
            ->map(fn (Vehicle $vehicle) => [
                'id' => $vehicle->id,
                'plate_number' => $vehicle->plate_number,
                'vehicle_type' => $vehicle->vehicleType?->only(['id', 'name']),
                'operational_status' => $vehicle->operational_status,
                'is_active' => (bool) $vehicle->is_active,
                'is_assignable' => CollectionRouteEditor::vehicleProblem($vehicle) === null,
                'capacity_kg' => LoadMeasurementService::vehicleCapacityKg($vehicle),
                'capacity_m3' => LoadMeasurementService::vehicleCapacityM3($vehicle),
                'routes' => ($routesByVehicle->get($vehicle->id) ?? collect())->map(fn (TransportRoute $route) => self::summary($route))->values()->all(),
            ])
            ->values();

        return response()->json([
            'date' => $data['date'],
            'vehicles' => $vehicles,
            'pending_count' => $this->pendingQuery($organizationId)->count(),
        ]);
    }

    /**
     * US2 (FR-008, FR-009): solicitudes con residuos sin programar que le
     * toca programar a la organización, paginadas y filtrables por zona.
     */
    public function pendingItems(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->viewAny($actor), 403, 'No tiene permiso para consultar recorridos.');

        $filters = $request->validate([
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'municipality_id' => ['sometimes', 'nullable', 'integer'],
            'locality_id' => ['sometimes', 'nullable', 'integer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'organization_id' => [$actor->isPlatformStaff() ? 'required' : 'prohibited', 'integer'],
            // Spec 012b (US5): detalle de lo seleccionado en el mapa; los ids
            // que no le toca programar a la organización se ignoran.
            'service_request_ids' => ['sometimes', 'array', 'max:200'],
            'service_request_ids.*' => ['integer'],
        ]);

        $organizationId = $actor->isPlatformStaff() ? (int) $filters['organization_id'] : $actor->tenant_organization_id;
        abort_if($organizationId === null, 403, 'No tiene una organización asignada.');

        $pendingItems = fn ($query) => $query
            ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
            // Spec 014 (FR-035): el residuo adicional retirado no se vuelve a programar.
            ->whereNull('withdrawn_at')
            ->whereDoesntHave('activeTransportScheduleItem');

        $page = $this->filteredPendingQuery($organizationId, $filters)
            ->when(isset($filters['service_request_ids']), fn (Builder $query) => $query->whereIn('id', array_map('intval', $filters['service_request_ids'])))
            ->withSchedulingCounts()
            ->withCount('items')
            ->with([
                'serviceStatus:id,code',
                'organization:id,legal_name',
                'branch:id,name,address,municipality_id,locality_id,location_status,latitude,longitude,suggested_latitude,suggested_longitude',
                'branch.municipality:id,name',
                'branch.locality:id,name',
                'items' => $pendingItems,
                'items.waste:id,name,code',
                'items.measurementUnit:id,code',
            ])
            ->orderBy('requested_collection_date')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 25);

        $data = $page->getCollection()->map(function (WasteServiceRequest $serviceRequest) {
            $flowType = $serviceRequest->effectiveFlowType();

            return [
                'id' => $serviceRequest->id,
                'request_code' => $serviceRequest->request_code,
                'flow_type' => $flowType,
                'is_exclusive_service' => (bool) $serviceRequest->is_exclusive_service,
                'requested_collection_date' => $serviceRequest->requested_collection_date?->toDateString(),
                'scheduling_status' => $serviceRequest->schedulingStatus(),
                'generator' => $serviceRequest->organization?->only(['id', 'legal_name']),
                'branch' => $serviceRequest->branch === null ? null : [
                    'id' => $serviceRequest->branch->id,
                    'name' => $serviceRequest->branch->name,
                    'address' => $serviceRequest->branch->address,
                    'municipality' => $serviceRequest->branch->municipality?->only(['id', 'name']),
                    'locality' => $serviceRequest->branch->locality?->only(['id', 'name']),
                    // Spec 012b (US5, P6, contracts): `location` estándar y, si está
                    // por confirmar, su punto sugerido (se dibuja como tal, FR-003).
                    'location' => $serviceRequest->branch->locationPayload(),
                    ...($serviceRequest->branch->location_status === Branch::LOCATION_PENDING && $serviceRequest->branch->suggested_latitude !== null ? ['suggested' => [
                        'latitude' => (float) $serviceRequest->branch->suggested_latitude,
                        'longitude' => (float) $serviceRequest->branch->suggested_longitude,
                    ]] : []),
                ],
                // Para escoger planta en la cadena (edge case "Planta de descargue").
                'gestor_organization_id' => $flowType === WasteServiceRequest::FLOW_CHAIN ? $serviceRequest->gestor_organization_id : null,
                'items' => $serviceRequest->items->map(function (WasteServiceRequestItem $item) use ($serviceRequest) {
                    $item->setRelation('serviceRequest', $serviceRequest);
                    $load = LoadMeasurementService::forRequestItem($item, (float) $item->estimated_quantity, null, (int) $serviceRequest->items_count);

                    return [
                        'id' => $item->id,
                        'waste' => $item->waste?->only(['id', 'name', 'code']),
                        'estimated_quantity' => (float) $item->estimated_quantity,
                        'measurement_unit' => $item->measurementUnit === null ? null : ['code' => $item->measurementUnit->code],
                        'estimated_weight_kg' => $load['kg'],
                        'estimated_volume_m3' => $load['m3'],
                    ];
                })->values()->all(),
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'facets' => $this->pendingFacets($organizationId),
        ]);
    }

    /**
     * Spec 012b (US5, FR-013, FR-024, P6, contracts "GET /collection-routes/pending-items/map"):
     * puntos livianos de TODAS las pendientes que le toca programar a la
     * organización (mismos permisos y filtros que `pending-items`), sin
     * paginar, hasta `pending_map_limit`. CONFIRMED y PENDING (punto
     * sugerido) van en `points`; el resto en `without_location`. Número fijo
     * de consultas.
     */
    public function pendingItemsMap(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->viewAny($actor), 403, 'No tiene permiso para consultar recorridos.');

        $filters = $request->validate([
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'municipality_id' => ['sometimes', 'nullable', 'integer'],
            'locality_id' => ['sometimes', 'nullable', 'integer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'organization_id' => [$actor->isPlatformStaff() ? 'required' : 'prohibited', 'integer'],
        ]);

        $organizationId = $actor->isPlatformStaff() ? (int) $filters['organization_id'] : $actor->tenant_organization_id;
        abort_if($organizationId === null, 403, 'No tiene una organización asignada.');

        $limit = (int) config('services.geo.pending_map_limit', 1000);

        $rows = $this->filteredPendingQuery($organizationId, $filters)
            ->withCount(['items as unscheduled_items_count' => fn ($query) => $query
                ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
                ->whereNull('withdrawn_at')
                ->whereDoesntHave('activeTransportScheduleItem')])
            ->with([
                'organization:id,legal_name',
                'branch:id,organization_id,name,location_status,latitude,longitude,suggested_latitude,suggested_longitude',
            ])
            ->orderBy('requested_collection_date')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get(['id', 'request_code', 'organization_id', 'branch_id', 'requested_collection_date', 'is_exclusive_service']);

        $truncated = $rows->count() > $limit;
        $rows = $rows->take($limit);

        // can_confirm sin consultar por sede: estas sedes ya tienen una
        // solicitud que la organización programa (FR-006 B), así que basta el
        // permiso y que la dueña sea Generador.
        $canUpdate = $actor->hasPermission('transport_schedules.update');
        $generatorIds = Organization::query()
            ->whereIn('id', $rows->pluck('branch.organization_id')->filter()->unique()->all())
            ->withCapability('can_generate_waste')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $points = [];
        $withoutLocation = [];

        foreach ($rows as $serviceRequest) {
            $branch = $serviceRequest->branch;

            if ($branch === null) {
                continue;
            }

            $confirmed = $branch->hasConfirmedLocation();
            $suggested = $branch->location_status === Branch::LOCATION_PENDING && $branch->suggested_latitude !== null;

            if ($confirmed || $suggested) {
                $points[] = [
                    'service_request_id' => $serviceRequest->id,
                    'request_code' => $serviceRequest->request_code,
                    'branch_id' => $branch->id,
                    'branch_name' => $branch->name,
                    'generator' => $serviceRequest->organization?->only(['id', 'legal_name']),
                    'latitude' => (float) ($confirmed ? $branch->latitude : $branch->suggested_latitude),
                    'longitude' => (float) ($confirmed ? $branch->longitude : $branch->suggested_longitude),
                    'location_status' => $confirmed ? Branch::LOCATION_CONFIRMED : Branch::LOCATION_PENDING,
                    'unscheduled_items_count' => (int) $serviceRequest->unscheduled_items_count,
                    'requested_collection_date' => $serviceRequest->requested_collection_date?->toDateString(),
                    'is_exclusive_service' => (bool) $serviceRequest->is_exclusive_service,
                ];

                continue;
            }

            $withoutLocation[] = [
                'service_request_id' => $serviceRequest->id,
                'request_code' => $serviceRequest->request_code,
                'branch_id' => $branch->id,
                'branch_name' => $branch->name,
                'location_status' => $branch->location_status ?? Branch::LOCATION_NONE,
                'can_confirm' => $canUpdate && (int) $branch->organization_id !== $organizationId && in_array((int) $branch->organization_id, $generatorIds, true),
            ];
        }

        return response()->json(['data' => [
            'points' => $points,
            'without_location' => $withoutLocation,
            'truncated' => $truncated,
            'limit' => $limit,
        ]]);
    }

    /**
     * Pendientes de la organización con los filtros geográficos y de texto
     * del panel (FR-009); lo comparten la lista y el mapa (US5-3).
     *
     * @param  array<string, mixed>  $filters
     */
    private function filteredPendingQuery(int $organizationId, array $filters): Builder
    {
        return $this->pendingQuery($organizationId)
            ->when($filters['department_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('branch', fn ($query) => $query->where('department_id', $id)))
            ->when($filters['municipality_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('branch', fn ($query) => $query->where('municipality_id', $id)))
            ->when($filters['locality_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('branch', fn ($query) => $query->where('locality_id', $id)))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('request_code', 'ILIKE', '%'.addcslashes($search, '%_\\').'%')
                ->orWhereHas('organization', fn ($query) => $query->where('legal_name', 'ILIKE', '%'.addcslashes($search, '%_\\').'%'))));
    }

    /**
     * FR-009 (hallazgo de navegador 2026-11-09): opciones de los filtros
     * geográficos del panel de pendientes, sobre TODAS las pendientes que le
     * toca programar a la organización (sin paginar ni aplicar los filtros
     * de la petición, para no colapsar las opciones al escoger una). LOGÍSTICA
     * no tiene `geography.read`. Solo id y nombre, más el padre para filtrar
     * en cascada.
     *
     * @return array{departments: list<array{id: int, name: string}>, municipalities: list<array{id: int, name: string, department_id: int}>, localities: list<array{id: int, name: string, municipality_id: int}>}
     */
    private function pendingFacets(int $organizationId): array
    {
        $branchIds = $this->pendingQuery($organizationId)->whereNotNull('branch_id')->select('branch_id');
        $branches = Branch::query()->whereIn('id', $branchIds)->get(['id', 'department_id', 'municipality_id', 'locality_id']);

        $municipalities = Municipality::query()
            ->whereIn('id', $branches->pluck('municipality_id')->filter()->unique()->all())
            ->orderBy('name')
            ->get(['id', 'name', 'department_id']);

        $departmentIds = $branches->pluck('department_id')->merge($municipalities->pluck('department_id'))->filter()->unique()->all();

        return [
            'departments' => Department::query()->whereIn('id', $departmentIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Department $department) => ['id' => $department->id, 'name' => $department->name])->values()->all(),
            'municipalities' => $municipalities
                ->map(fn (Municipality $municipality) => ['id' => $municipality->id, 'name' => $municipality->name, 'department_id' => $municipality->department_id])->values()->all(),
            'localities' => Locality::query()->whereIn('id', $branches->pluck('locality_id')->filter()->unique()->all())->orderBy('name')->get(['id', 'name', 'municipality_id'])
                ->map(fn (Locality $locality) => ['id' => $locality->id, 'name' => $locality->name, 'municipality_id' => $locality->municipality_id])->values()->all(),
        ];
    }

    /**
     * Edge case "Planta de descargue" (FR-015): sedes donde puede descargar
     * un recorrido de la organización que programa con las solicitudes
     * `service_request_ids` (las recolecciones del editor). Mismo criterio
     * que la validación al guardar (`CollectionRouteEditor::unloadScope()`):
     * propias siempre (todas las activas); del Gestor solo en la cadena con
     * vínculo activo y solo la sede del tratamiento de sus residuos (MEDIO 3);
     * en la delegada, nunca. Las solicitudes que no existan, no estén APROBADAS o
     * no le toque programar a la organización se ignoran (no revelan nada).
     * De la organización ajena solo se expone id y razón social.
     */
    public function unloadBranches(Request $request): JsonResponse
    {
        $actor = $request->user();

        $filters = $request->validate([
            'service_request_ids' => ['sometimes', 'array', 'max:'.CollectionRouteEditor::MAX_STOPS],
            'service_request_ids.*' => ['integer'],
            'organization_id' => [$actor->isPlatformStaff() ? 'required' : 'prohibited', 'integer'],
        ]);

        $organizationId = $actor->isPlatformStaff() ? (int) $filters['organization_id'] : $actor->tenant_organization_id;
        abort_unless($this->policy->listUnloadBranches($actor, $organizationId), 403, 'No tiene permiso para programar recorridos.');

        $serviceRequests = WasteServiceRequest::query()
            ->whereIn('id', array_unique($filters['service_request_ids'] ?? []))
            ->whereHas('serviceStatus', fn ($query) => $query->where('code', 'APPROVED'))
            ->get()
            ->filter(fn (WasteServiceRequest $serviceRequest) => SchedulingAuthorization::canSchedule($serviceRequest, $organizationId));

        $scope = CollectionRouteEditor::unloadScope($organizationId, $serviceRequests);

        $branches = Branch::query()
            ->where(fn (Builder $query) => $query->whereIn('organization_id', $scope['organization_ids'])->orWhereIn('id', $scope['branch_ids']))
            ->where('is_active', true)
            ->with(['organization:id,legal_name', 'municipality:id,name'])
            ->orderByRaw('organization_id <> ? ', [$organizationId])
            ->orderBy('name')
            ->get(['id', 'organization_id', 'name', 'address', 'municipality_id']);

        // Spec 015 (aclaración 16): no se ofrece una planta que sea de otro
        // gestor para TODAS las recolecciones dadas (si sirve a alguna, se
        // lista: la lista es una sola para el editor). Sin solicitudes no hay
        // contexto y el bloqueo queda al guardar/confirmar. Revisión spec 015
        // (hallazgo 6): quién trata residuos se calcula una vez (`whereIn`).
        if ($serviceRequests->isNotEmpty()) {
            $gestorIds = $serviceRequests->mapWithKeys(fn (WasteServiceRequest $serviceRequest) => [$serviceRequest->id => CollectionRouteEditor::requestTreatmentGestorIds($serviceRequest)]);
            $treatingOrganizationIds = UnloadTolerance::treatingOrganizationIds($branches->pluck('organization_id'));
            $branches = $branches->reject(fn (Branch $branch) => $serviceRequests->every(
                fn (WasteServiceRequest $serviceRequest) => CollectionRouteEditor::isPlantOfOtherGestor($branch, $gestorIds[$serviceRequest->id], $serviceRequest, $organizationId, $treatingOrganizationIds),
            ));
        }

        return response()->json([
            'data' => $branches->map(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'address' => $branch->address,
                'municipality' => $branch->municipality?->only(['id', 'name']),
                'organization' => $branch->organization?->only(['id', 'legal_name']),
                'is_own' => (int) $branch->organization_id === $organizationId,
            ])->values(),
        ]);
    }

    /**
     * FR-015 (hallazgo de navegador 2026-11-09): recursos del editor de
     * recorridos de la organización que programa, en un solo endpoint. LOGÍSTICA
     * no tiene `branches.read` ni `geography.read` y recibía 403 en los
     * listados generales; los permisos del rol no se tocan (RBAC del negocio).
     * Misma autorización que `unload-branches` (`listUnloadBranches()`).
     *
     * Mismos criterios que valida `CollectionRouteEditor::validatedHeader()`:
     *   - vehículos activos de la organización (con `is_assignable`: uno
     *     fuera de servicio se lista pero no se puede asignar);
     *   - personal activo cuya persona conserva vínculo activo con la
     *     organización (`AssertsTransportPersonnelIsAssignable`). El modelo no
     *     distingue conductor de auxiliar: `drivers` y `assistants` son el
     *     mismo conjunto;
     *   - sedes activas de la organización (punto de partida).
     */
    public function resources(Request $request): JsonResponse
    {
        $actor = $request->user();

        $data = $request->validate([
            'organization_id' => [$actor->isPlatformStaff() ? 'required' : 'prohibited', 'integer'],
        ]);

        $organizationId = $actor->isPlatformStaff() ? (int) $data['organization_id'] : $actor->tenant_organization_id;
        abort_unless($this->policy->listUnloadBranches($actor, $organizationId), 403, 'No tiene permiso para programar recorridos.');

        $vehicles = Vehicle::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->with('vehicleType:id,name')
            ->orderBy('plate_number')
            ->get()
            ->map(fn (Vehicle $vehicle) => [
                'id' => $vehicle->id,
                'plate_number' => $vehicle->plate_number,
                'vehicle_type' => $vehicle->vehicleType?->only(['id', 'name']),
                'operational_status' => $vehicle->operational_status,
                'max_load_capacity' => $vehicle->max_load_capacity,
                'capacity_unit' => $vehicle->capacity_unit,
                'max_volume_m3' => $vehicle->max_volume_m3,
                'capacity_kg' => LoadMeasurementService::vehicleCapacityKg($vehicle),
                'capacity_m3' => LoadMeasurementService::vehicleCapacityM3($vehicle),
                'branch_id' => $vehicle->branch_id,
                'is_assignable' => CollectionRouteEditor::vehicleProblem($vehicle) === null,
            ])
            ->values();

        $personnel = TransportPersonnel::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereHas('person.organizationLinks', fn ($query) => $query->where('organization_id', $organizationId)->where('is_active', true))
            ->with('person:id,full_name')
            ->get(['id', 'person_id'])
            ->sortBy(fn (TransportPersonnel $row) => mb_strtolower((string) $row->person?->full_name))
            ->map(fn (TransportPersonnel $row) => [
                'id' => $row->id,
                'person' => $row->person?->only(['id', 'full_name']),
            ])
            ->values();

        $branches = Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'name', 'address', 'organization_id'])
            ->map(fn (Branch $branch) => $branch->only(['id', 'name', 'address', 'organization_id']))
            ->values();

        return response()->json(['data' => [
            'vehicles' => $vehicles,
            'drivers' => $personnel,
            'assistants' => $personnel,
            'start_branches' => $branches,
        ]]);
    }

    /** US5 (FR-020, FR-021, FR-022). */
    public function confirm(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));
        $data = $request->validate(['expected_version' => ['required', 'integer']]);

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data) {
            // Spec 014 (T066, aclaración 30): 422 `CREW_ACCOUNT_REQUIRED` con
            // `missing_crew` (`CodedUnprocessable`, se renderiza sola).
            $result = CollectionRouteLifecycle::confirm($route, (int) $data['expected_version'], $actor);

            $confirmed = $result['route'];

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_CONFIRMED', 'SUCCESS', "Recorrido '{$confirmed->route_code}' confirmado.", $actor, [
                'transport_route_id' => $confirmed->id, 'organization_id' => $confirmed->organization_id,
                'unload_request_ids' => collect($result['unload_requests'])->pluck('id')->all(),
            ]);

            $presented = CollectionRouteResource::present($confirmed, self::exposesOrganization());

            return response()->json([
                'collection_route' => $presented,
                'unload_requests' => $result['unload_requests'],
                'warnings' => $presented['warnings'],
            ]);
        });
    }

    /**
     * Spec 012b (US2, FR-009, FR-010, contracts "POST /collection-routes/{id}/km"):
     * "Calcular km". Con `reset_manual_*` el usuario pide recalcular tramos
     * MANUAL: es una edición y sube la versión; sin resets no. Sin clave o
     * con el circuit breaker abierto, 503 enseguida y no se encola.
     */
    public function calculateKm(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));

        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'reset_manual_stop_ids' => ['sometimes', 'array', 'max:'.CollectionRouteEditor::MAX_STOPS],
            'reset_manual_stop_ids.*' => ['integer'],
            'reset_manual_return_leg' => ['sometimes', 'boolean'],
        ]);

        if (in_array($route->statusCode(), ['FIN', 'CANC'], true)) {
            throw ValidationException::withMessages(['status' => ['Un recorrido finalizado o cancelado no recalcula km.']]);
        }

        $reason = app(GeoCapabilities::class)->routingReason();

        if ($reason === GeoCapabilities::NOT_CONFIGURED) {
            throw GeoNotConfigured::routing();
        }

        if ($reason === GeoCapabilities::QUOTA_EXCEEDED) {
            $provider = app(RoutingService::class)->providerKey();

            throw GeoQuotaExceeded::for(GeoException::SERVICE_ROUTING, GeoCircuitBreaker::retryAfter($provider, GeoCircuitBreaker::QUOTA));
        }

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data) {
            DB::transaction(function () use ($request, $route, $actor, $data) {
                $locked = CollectionRouteEditor::lockAndCheckVersion($route, $data['expected_version']);
                $resetIds = array_map('intval', $data['reset_manual_stop_ids'] ?? []);
                $resets = 0;

                if ($resetIds !== []) {
                    $resets += TransportRouteStop::query()
                        ->where('transport_route_id', $locked->id)
                        ->whereIn('id', $resetIds)
                        ->where('leg_km_source', TransportRouteStop::KM_MANUAL)
                        ->update(['leg_km' => null, 'leg_km_source' => null, 'leg_duration_seconds' => null, 'leg_geometry' => null, 'leg_km_signature' => null, 'leg_km_provider' => null, 'leg_calculated_at' => null]);
                }

                if (($data['reset_manual_return_leg'] ?? false) && $locked->return_leg_km_source === TransportRouteStop::KM_MANUAL) {
                    $locked->forceFill(['return_leg_km' => null, 'return_leg_km_source' => null])->save();
                    $resets++;
                }

                $km = app(RouteKmService::class);
                $pending = $km->invalidate($locked);

                // M2 (revisión 2026-11-10): el cupo diario se cobra aquí, con
                // el servicio disponible, el recorrido elegible, la versión
                // vigente y algo que calcular; si se supera, 503 y se revierte.
                if ($pending > 0) {
                    GeoDailyQuota::consumeForRequest(GeoDailyQuota::KM, $request);
                }

                CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: $resets > 0);
                $km->schedule($locked, $pending, force: true);
            });

            $fresh = $route->fresh();

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_KM_REQUESTED', 'SUCCESS', "Recorrido '{$fresh->route_code}': cálculo de km.", $actor, [
                'transport_route_id' => $fresh->id, 'organization_id' => $fresh->organization_id,
            ]);

            return response()->json(
                ['collection_route' => CollectionRouteResource::present($fresh, self::exposesOrganization())],
                $fresh->km_calc_status === TransportRoute::KM_PENDING ? 202 : 200,
            );
        });
    }

    /**
     * Spec 012b (US4, FR-016 a FR-019, contracts "POST /collection-routes/{id}/suggest-order"):
     * propuesta de orden sobre el estado GUARDADO (409 si la versión no
     * coincide). No guarda nada; aceptar es el `PUT` de la 012. Solo la
     * organización que programa (`manage`), con el mismo filtro del editor.
     */
    public function suggestOrder(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));

        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'exclude_missing_locations' => ['sometimes', 'boolean'],
        ]);

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data) {
            try {
                $proposal = app(RouteOrderSuggester::class)->suggest(
                    $route,
                    (int) $data['expected_version'],
                    (bool) ($data['exclude_missing_locations'] ?? true),
                    // M2 (revisión 2026-11-10): con la propuesta ya elegible
                    // (sin 409/422), se verifica el optimizador y recién
                    // entonces se cobra el cupo diario, antes de llamarlo.
                    beforeOptimize: function () use ($request) {
                        $reason = app(GeoCapabilities::class)->forRequest()['optimization_reason'];

                        if ($reason === GeoCapabilities::NOT_CONFIGURED) {
                            throw GeoNotConfigured::routing();
                        }

                        if ($reason === GeoCapabilities::QUOTA_EXCEEDED) {
                            $provider = app(RouteOptimizer::class)->providerKey();

                            throw GeoQuotaExceeded::for(GeoException::SERVICE_ROUTING, GeoCircuitBreaker::retryAfter($provider, GeoCircuitBreaker::QUOTA));
                        }

                        GeoDailyQuota::consumeForRequest(GeoDailyQuota::SUGGEST_ORDER, $request);
                    },
                );
            } catch (SuggestOrderRejected $rejected) {
                return response()->json($rejected->toResponseBody(), 422);
            }

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_ORDER_SUGGESTED', 'SUCCESS', "Recorrido '{$route->route_code}': orden sugerido.", $actor, [
                'transport_route_id' => $route->id, 'organization_id' => $route->organization_id,
            ]);

            return response()->json(['proposal' => $proposal]);
        });
    }

    /**
     * Spec 012b (research R4, contracts "GET /collection-routes/{id}/km"):
     * estado liviano para el polling del editor. Solo la vista completa: el
     * Gestor de la cadena no ve km (403). Spec 016 (T020, M1, aclaración
     * 20): quien salió del recorrido tampoco (`view()` ya no lo acepta).
     */
    public function kmStatus(Request $request, TransportRoute $route): JsonResponse
    {
        abort_unless($this->policy->view($request->user(), $route), 403, 'No tiene acceso a los km de este recorrido.');

        $km = app(RouteKmService::class);
        $plan = $km->planFor($route);

        return response()->json(['data' => [
            'version' => $route->version,
            'km_calculation' => collect(CollectionRouteResource::kmCalculation($route))->only(['status', 'finished_at', 'message'])->all(),
            'total_km' => CollectionRouteResource::number($route->total_km),
            'km_is_partial' => (bool) $route->km_is_partial,
            'total_duration_seconds' => $route->total_duration_seconds,
            'return_leg' => [
                'km' => CollectionRouteResource::number($route->return_leg_km),
                'source' => $route->return_leg_km_source,
                'duration_seconds' => $route->return_leg_duration_seconds,
                'geometry' => $route->return_leg_geometry,
            ],
            'legs' => collect($plan['points'])->pluck('stop')->filter()->map(fn (TransportRouteStop $stop) => [
                'stop_id' => $stop->id,
                'km' => CollectionRouteResource::number($stop->leg_km),
                'source' => $stop->leg_km_source,
                'duration_seconds' => $stop->leg_duration_seconds,
                'geometry' => $stop->leg_geometry,
            ])->values()->all(),
            'missing_locations' => $km->missingLocations($plan, $request->user()),
        ]]);
    }

    /** US5 (FR-024). */
    public function cancel(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route, 'transport_schedules.cancel'));
        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data) {
            $cancelled = CollectionRouteLifecycle::cancel($route, (int) $data['expected_version'], $data['reason'], $actor);

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_CANCELLED', 'SUCCESS', "Recorrido '{$cancelled->route_code}' cancelado.", $actor, [
                'transport_route_id' => $cancelled->id, 'organization_id' => $cancelled->organization_id,
            ]);

            return response()->json(['collection_route' => CollectionRouteResource::present($cancelled, self::exposesOrganization())]);
        });
    }

    /**
     * Spec 016 (US1, US4; contracts "POST /collection-routes/{route}/reassign",
     * research R2, R9): cambia vehículo, conductor o auxiliar de un recorrido
     * Confirmado o En ruta. Logística o ADMINISTRADOR del transportador
     * (`transport_schedules.update`) y el personal de EcoLink (aclaración 26
     * de la 014); el Conductor/Auxiliar recibe 403. Los 422 con `code`
     * (`NOTHING_TO_CHANGE`, `ROUTE_NOT_REASSIGNABLE`, `CREW_ACCOUNT_REQUIRED`)
     * se renderizan solos.
     */
    public function reassign(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));

        return $this->withVersionConflict(function () use ($request, $route, $actor) {
            $result = CollectionRouteReassignment::reassign($route, $request->only(['expected_version', ...CollectionRouteReassignment::RESOURCE_FIELDS, 'reason']), $actor);
            $reassigned = $result['route'];

            // FR-016, RN-100: quién, cuándo (occurred_at), qué y por qué.
            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_REASSIGNED', 'SUCCESS', "Recorrido '{$reassigned->route_code}': recursos reasignados.", $actor, [
                'transport_route_id' => $reassigned->id, 'organization_id' => $reassigned->organization_id,
                'status' => $reassigned->statusCode(),
                'before' => $result['before'], 'after' => $result['after'], 'reason' => $result['reason'],
                'segment_id' => $result['segment']?->id, 'segment_kind' => $result['segment']?->kind,
            ]);

            return response()->json([
                'collection_route' => CollectionRouteResource::present($reassigned, self::exposesOrganization()),
                'warnings' => $result['warnings'],
            ]);
        });
    }

    /**
     * Spec 016 (US2, decisión 1, aclaraciones 6 y 8; contracts "POST
     * /collection-routes/{route}/transfer-stops", research R4, R9): pasa
     * recolecciones pendientes a otro recorrido de la misma organización.
     * Mismo actor que `reassign()` (`CollectionRoutePolicy::manage` sobre el
     * origen; el destino se valida en el servicio con la misma política y,
     * si no está disponible, es 422 `TARGET_NOT_AVAILABLE`, sin filtrar si
     * existe). 409 por la versión de cualquiera de los dos.
     */
    public function transferStops(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));

        return $this->withVersionConflict(function () use ($request, $route, $actor) {
            $result = CollectionRouteStopTransfer::transfer($route, $request->only(CollectionRouteStopTransfer::INPUT_FIELDS), $actor);
            $source = $result['source'];
            $target = $result['target'];

            // R9, FR-016, RN-100: quién, cuándo (occurred_at), qué y por qué.
            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_STOPS_TRANSFERRED', 'SUCCESS', "Recolecciones traspasadas del recorrido '{$source->route_code}' al '{$target->route_code}'.", $actor, [
                'organization_id' => $source->organization_id,
                'source_route_id' => $source->id, 'source_status' => $result['source_status'], 'source_version' => $source->version,
                'target_route_id' => $target->id, 'target_status' => $result['target_status'], 'target_version' => $target->version,
                'stop_ids' => $result['stop_ids'], 'schedule_ids' => $result['schedule_ids'],
                'reason' => $result['reason'],
            ]);

            return response()->json([
                'source_route' => CollectionRouteResource::present($source, self::exposesOrganization()),
                'target_route' => CollectionRouteResource::present($target, self::exposesOrganization()),
                'warnings' => $result['warnings'],
            ]);
        });
    }

    /** US6 (FR-027). */
    public function start(Request $request, TransportRoute $route): JsonResponse
    {
        return $this->execute($request, $route, 'start', [], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteExecution::start($route, $data['expected_version'], $actor));
    }

    /** US6 (FR-028): Recogido, con la cantidad real por residuo. */
    public function collect(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        return $this->execute($request, $route, 'collect', [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.transport_schedule_item_id' => ['required', 'integer', 'distinct'],
            'items.*.actual_quantity' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteExecution::collect($route, $stop, $data['expected_version'], $data['items'], $actor));
    }

    /** US6 (FR-028): No recogido, con motivo obligatorio. */
    public function notCollected(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        return $this->execute($request, $route, 'not_collected', [
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteExecution::notCollected($route, $stop, $data['expected_version'], $data['reason'], $actor));
    }

    /**
     * Spec 015 (FR-016, research R8, contracts §1): "Descargado" se retiró; el
     * descargue se registra en la recepción del punto
     * (`UnloadReceptionController`). Quien no ejecuta el recorrido sigue
     * recibiendo 403, como `finish()`.
     */
    public function unload(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $this->authorizeRouteAction($request->user(), $route, $this->policy->execute($request->user(), $route));

        return response()->json(['message' => 'El descargue se registra en la recepción del punto.'], 410);
    }

    /** US6 (FR-030). */
    /**
     * Spec 013 (US4, FR-011, contracts "correct-quantities"): corrige las
     * cantidades reales, anula el manifiesto vigente y genera otro (RN-195).
     */
    public function correctQuantities(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));
        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
            'confirm_void' => ['sometimes', 'boolean'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.transport_schedule_item_id' => ['required', 'integer'],
            'items.*.actual_quantity' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        return $this->withVersionConflict(function () use ($request, $route, $stop, $actor, $data) {
            try {
                $result = CollectionRouteExecution::correctQuantities($route, $stop, $data['expected_version'], $data['items'], $data['reason'], (bool) ($data['confirm_void'] ?? false), $actor);
            } catch (ValidationException $exception) {
                if ($exception->errorBag !== 'CONFIRM_VOID_REQUIRED') {
                    throw $exception;
                }

                return response()->json(['message' => $exception->errors()['confirm_void'][0], 'code' => 'CONFIRM_VOID_REQUIRED', 'errors' => $exception->errors()], 422);
            }

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_CORRECT_QUANTITIES', 'SUCCESS', "Recorrido '{$result['route']->route_code}': cantidades corregidas.", $actor, [
                'transport_route_id' => $result['route']->id, 'stop_id' => $stop->id,
                'voided_manifest_load_id' => $result['voided']->id, 'manifest_load_id' => $result['manifest']->id,
            ]);

            return response()->json([
                'collection_route' => CollectionRouteResource::present($result['route'], self::exposesOrganization()),
                'voided_manifest_load' => ['id' => $result['voided']->id, 'manifest_number' => $result['voided']->manifest_number],
                'manifest_load' => ['id' => $result['manifest']->id, 'manifest_number' => $result['manifest']->manifest_number, 'status' => $result['manifest']->manifestStatus?->only(['code', 'name'])],
            ]);
        });
    }

    /**
     * Spec 013, quinta ronda: genera el manifiesto de una recolección que se
     * marcó "Recogido" antes de la spec 013 (sin manifiesto, RN-193). Mismos
     * permisos que "Recogido". 409 con el existente si ya tiene uno vigente.
     */
    public function issueManifest(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));
        $data = $request->validate(['expected_version' => ['required', 'integer']]);

        return $this->withVersionConflict(function () use ($request, $route, $stop, $actor, $data) {
            try {
                $result = CollectionRouteExecution::issueMissingManifest($route, $stop, $data['expected_version'], $actor);
            } catch (ManifestLoadVersionConflict $conflict) {
                $existing = $conflict->manifestLoad;

                return response()->json([
                    'message' => $conflict->getMessage(),
                    'manifest_load' => ['id' => $existing->id, 'manifest_number' => $existing->manifest_number, 'status' => $existing->manifestStatus?->only(['code', 'name'])],
                ], 409);
            }

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_ISSUE_MANIFEST', 'SUCCESS', "Recorrido '{$result['route']->route_code}': manifiesto generado para una recolección sin manifiesto.", $actor, [
                'transport_route_id' => $result['route']->id, 'stop_id' => $stop->id, 'manifest_load_id' => $result['manifest']->id,
            ]);

            return response()->json([
                'collection_route' => CollectionRouteResource::present($result['route'], self::exposesOrganization()),
                'manifest_load' => ['id' => $result['manifest']->id, 'manifest_number' => $result['manifest']->manifest_number, 'status' => $result['manifest']->manifestStatus?->only(['code', 'name'])],
            ], 201);
        });
    }

    /**
     * Spec 014 (FR-010, aclaración 8, research R3): "Finalizar" se retiró; el
     * recorrido se finaliza con la salida del último punto. Quien no ejecuta
     * el recorrido sigue recibiendo 403 (no se revela nada nuevo).
     */
    public function finish(Request $request, TransportRoute $route): JsonResponse
    {
        $this->authorizeRouteAction($request->user(), $route, $this->policy->execute($request->user(), $route));

        return response()->json(['message' => 'El recorrido se finaliza al registrar la salida del último punto.'], 410);
    }

    /** Spec 014 (FR-002, FR-009, CU-037.3, RN-186): "Registrar llegada". */
    public function arrive(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        return $this->execute($request, $route, 'arrive', [], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteCheckpoints::arrive($route, $stop, $data['expected_version'], $actor));
    }

    /** Spec 014 (FR-002, FR-007, FR-008, FR-010, CU-035.5): "Registrar salida" de un punto. */
    public function depart(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        return $this->execute($request, $route, 'depart', [], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteCheckpoints::depart($route, $stop, $data['expected_version'], $actor));
    }

    /**
     * Spec 014 (US4, FR-014 a FR-018, research R5): anular una marca de paso
     * con motivo. Solo con `transport_routes.void_checkpoint`; evento de
     * seguridad `COLLECTION_ROUTE_CHECKPOINT_VOIDED`.
     */
    public function voidCheckpoint(Request $request, TransportRoute $route, TransportRouteCheckpoint $checkpoint): JsonResponse
    {
        return $this->execute(
            $request,
            $route,
            'checkpoint_voided',
            ['reason' => ['required', 'string', 'min:3', 'max:1000']],
            fn (TransportRoute $route, User $actor, array $data) => CollectionRouteCheckpoints::void($route, $checkpoint, $actor, $data['reason'], $data['expected_version']),
            'voidCheckpoint',
        );
    }

    /**
     * Spec 014 (US5, FR-028, FR-029, contracts §3): residuos que Logística
     * puede agregar en el punto y descargues donde pueden ir. Solo
     * `manage()` (`transport_schedules.update`): el Conductor/Auxiliar no.
     */
    public function additionalWastes(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $this->authorizeRouteAction($request->user(), $route, $this->policy->manage($request->user(), $route));

        return response()->json(CollectionStopAdditionalWaste::eligible($route, $stop));
    }

    /**
     * Spec 014 (US5, FR-030 a FR-032, contracts §3): agrega el residuo al
     * servicio, a la carga del punto y a la Solicitud de Descargue elegida.
     * Evento de seguridad `COLLECTION_ROUTE_ADDITIONAL_WASTE_ADDED`.
     */
    public function addAdditionalWaste(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));
        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'waste_treatment_approval_id' => ['required', 'integer'],
            'unload_stop_id' => ['required', 'integer'],
        ]);

        return $this->withVersionConflict(function () use ($request, $route, $stop, $actor, $data) {
            $result = CollectionStopAdditionalWaste::add($route, $stop, $data['expected_version'], $data['waste_treatment_approval_id'], $data['unload_stop_id'], $actor);

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_ADDITIONAL_WASTE_ADDED', 'SUCCESS', "Recorrido '{$result['route']->route_code}': residuo adicional agregado en el punto.", $actor, [
                'transport_route_id' => $result['route']->id, 'organization_id' => $result['route']->organization_id, 'stop_id' => $stop->id,
                'waste_service_request_item_id' => $result['item']->id, 'waste_treatment_approval_id' => $data['waste_treatment_approval_id'],
                'unload_stop_id' => $data['unload_stop_id'],
            ]);

            return response()->json([
                'collection_route' => CollectionRouteResource::present($result['route'], self::exposesOrganization()),
                'warnings' => $result['warnings'],
            ], 201);
        });
    }

    /**
     * Spec 014 (US5, FR-035, contracts §3): retira con motivo un residuo
     * agregado en el punto, antes de Recogido. Evento
     * `COLLECTION_ROUTE_ADDITIONAL_WASTE_WITHDRAWN`.
     */
    public function withdrawAdditionalWaste(Request $request, TransportRoute $route, TransportRouteStop $stop, int $item): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeRouteAction($actor, $route, $this->policy->manage($actor, $route));
        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        return $this->withVersionConflict(function () use ($request, $route, $stop, $item, $actor, $data) {
            $result = CollectionStopAdditionalWaste::withdraw($route, $stop, $data['expected_version'], $item, $data['reason'], $actor);

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_ADDITIONAL_WASTE_WITHDRAWN', 'SUCCESS', "Recorrido '{$result['route']->route_code}': residuo adicional retirado del punto.", $actor, [
                'transport_route_id' => $result['route']->id, 'organization_id' => $result['route']->organization_id, 'stop_id' => $stop->id,
                'waste_service_request_item_id' => $result['item']->id,
            ]);

            return response()->json(['collection_route' => CollectionRouteResource::present($result['route'], self::exposesOrganization())]);
        });
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  callable(TransportRoute, User, array<string, mixed>): TransportRoute  $action
     * @param  'execute'|'voidCheckpoint'  $ability
     */
    private function execute(Request $request, TransportRoute $route, string $event, array $rules, callable $action, string $ability = 'execute'): JsonResponse
    {
        $actor = $request->user();
        // Spec 014 (research R7): las acciones de ejecución usan `execute()`;
        // la anulación de marcas, `voidCheckpoint()` (R5).
        $this->authorizeRouteAction($actor, $route, $this->policy->{$ability}($actor, $route));
        $data = $request->validate(['expected_version' => ['required', 'integer'], ...$rules]);

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data, $event, $action) {
            // Spec 014 (contracts §1): el 422 con `code` por causa del orden
            // estricto (`CollectionRouteCheckpointRejected`) se renderiza solo.
            try {
                $updated = $action($route, $actor, $data);
            } catch (CollectionRouteMissingManifests $missing) {
                // Spec 013 (RN-193, contracts "unload"): 422 con la lista para enlazar.
                return response()->json([
                    'message' => $missing->headline,
                    'errors' => $missing->errors(),
                    'missing_manifests' => $missing->missing,
                ], 422);
            }

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_'.strtoupper($event), 'SUCCESS', "Recorrido '{$updated->route_code}': {$event}.", $actor, [
                'transport_route_id' => $updated->id, 'organization_id' => $updated->organization_id,
                'stop_id' => $request->route('stop')?->id,
                'checkpoint_id' => $request->route('checkpoint')?->id,
            ]);

            // T049 (revisión de seguridad T048, H8): la salida del último
            // punto finaliza el recorrido (spec 014, FR-010); queda además
            // el evento de la finalización.
            if ($event === 'depart' && $updated->statusCode() === 'FIN') {
                $this->logSecurityEvent($request, 'COLLECTION_ROUTE_FINISHED', 'SUCCESS', "Recorrido '{$updated->route_code}' finalizado.", $actor, [
                    'transport_route_id' => $updated->id, 'organization_id' => $updated->organization_id,
                    'stop_id' => $request->route('stop')?->id,
                    'finished_at' => $updated->finished_at?->toIso8601ZuluString(),
                ]);
            }

            return response()->json(['collection_route' => CollectionRouteResource::present($updated, self::exposesOrganization())]);
        });
    }

    /**
     * Spec 014 (T061a, M7): 403 de una acción sobre el recorrido. Si el actor
     * lo ve (`view()` o `viewAsChainGestor()`) pero su rol no tiene la acción
     * -- p. ej. el Conductor/Auxiliar al anular una marca --, "No tiene
     * permiso para esta acción."; si no lo ve, se mantiene "No tiene acceso a
     * este recorrido." (no revela que existe).
     */
    private function authorizeRouteAction(User $actor, TransportRoute $route, bool $allowed): void
    {
        if ($allowed) {
            return;
        }

        $visible = $this->policy->view($actor, $route) || $this->policy->viewAsPastCrew($actor, $route) || $this->policy->viewAsChainGestor($actor, $route);

        abort(403, $visible ? 'No tiene permiso para esta acción.' : 'No tiene acceso a este recorrido.');
    }

    /**
     * R8: 409 con la versión vigente del recorrido. Revisión de seguridad
     * 2026-11-09 (MEDIO 2): un deadlock o un fallo de serialización de
     * PostgreSQL (p. ej. contra la cancelación del Generador) también es 409:
     * la transacción ya se revirtió y basta con recargar y reintentar.
     */
    private function withVersionConflict(callable $callback): JsonResponse
    {
        try {
            return $callback();
        } catch (CollectionRouteVersionConflict $conflict) {
            return response()->json([
                'message' => $conflict->getMessage(),
                'collection_route' => CollectionRouteResource::present($conflict->route->fresh(), self::exposesOrganization()),
            ], 409);
        } catch (QueryException|DeadlockException $exception) {
            // `DeadlockException` ya es, por definición, un error de concurrencia
            // (Laravel la lanza en transacciones anidadas, con código 0).
            if (! $exception instanceof DeadlockException && ! $this->causedByConcurrencyError($exception) && ! self::isDuplicateCheckpoint($exception)) {
                throw $exception;
            }

            return response()->json(['message' => 'Otra operación modificó el recorrido o sus solicitudes al mismo tiempo. Recárguelo e intente de nuevo.'], 409);
        }
    }

    /**
     * Spec 014 (FR-005, T015): dos marcas iguales a la vez que pasaron las
     * dos la validación; el índice único parcial rechaza la segunda. Con el
     * `lockForUpdate()` del recorrido no debería ocurrir, pero nunca es 500.
     */
    private static function isDuplicateCheckpoint(QueryException|DeadlockException $exception): bool
    {
        return $exception instanceof UniqueConstraintViolationException
            && str_contains($exception->getMessage(), 'transport_route_checkpoints_active_unique');
    }

    /**
     * El `organization_id` de quien programa solo va al personal de EcoLink
     * (lo necesita para pedir `unload-branches`); nunca en la vista de solo
     * lectura del Gestor de la cadena.
     */
    private static function exposesOrganization(): bool
    {
        return request()->user()?->isPlatformStaff() ?? false;
    }

    /** Solicitudes APROBADAS con residuos aceptados sin programar que le toca programar a la organización. */
    private function pendingQuery(int $organizationId): Builder
    {
        return WasteServiceRequest::query()
            ->whereHas('serviceStatus', fn ($query) => $query->where('code', 'APPROVED'))
            ->schedulableBy($organizationId)
            ->withUnscheduledItems();
    }

    /**
     * Bloque del tablero (contracts/api.md): totales precalculados (R9).
     *
     * @return array<string, mixed>
     */
    public static function summary(TransportRoute $route): array
    {
        return [
            'id' => $route->id,
            'route_code' => $route->route_code,
            'status' => $route->transportStatus?->only(['code', 'name']),
            'departure_at' => $route->departure_at?->toJSON(),
            'planned_end_at' => $route->planned_end_at?->toJSON(),
            'pickup_count' => $route->pickup_count,
            'unload_count' => $route->unload_count,
            'total_km' => CollectionRouteResource::number($route->total_km),
            'km_is_partial' => (bool) $route->km_is_partial,
            'max_load_kg' => CollectionRouteResource::number($route->planned_max_load_kg),
            'max_load_m3' => CollectionRouteResource::number($route->planned_max_load_m3),
            'has_missing_weight' => (bool) $route->has_missing_weight,
            'has_missing_volume' => (bool) $route->has_missing_volume,
            'is_exclusive' => (bool) ($route->has_exclusive_pickup ?? false),
            'version' => $route->version,
        ];
    }
}
