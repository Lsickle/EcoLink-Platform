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
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Policies\CollectionRoutePolicy;
use App\Services\CollectionRouteEditor;
use App\Services\CollectionRouteExecution;
use App\Services\CollectionRouteLifecycle;
use App\Services\CollectionRouteVersionConflict;
use App\Services\LoadMeasurementService;
use App\Services\SchedulingAuthorization;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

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

    public function __construct(private readonly CollectionRoutePolicy $policy) {}

    /**
     * Lista paginada. La organización que programa: sus recorridos. El
     * Gestor de la cadena: los que incluyen sus solicitudes (`read_only`).
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->viewAny($actor), 403, 'No tiene permiso para consultar recorridos.');

        $filters = $request->validate([
            'date_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'date_to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'status' => ['sometimes', 'nullable', Rule::in(['BOR', 'CONF', 'EJEC', 'FIN', 'CANC'])],
            'vehicle_id' => ['sometimes', 'nullable', 'integer'],
            'organization_id' => ['sometimes', 'nullable', 'integer'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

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
                return [...self::summary($route), 'vehicle' => $route->vehicle?->only(['id', 'plate_number']), 'route_date' => $route->route_date?->toDateString(), 'read_only' => false];
            }

            return CollectionRouteReadOnlyView::present($route, (int) $actor->tenant_organization_id);
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $routes->currentPage(), 'last_page' => $routes->lastPage(), 'total' => $routes->total()],
        ]);
    }

    public function show(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();

        if ($this->policy->view($actor, $route)) {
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
        abort_unless($this->policy->manage($actor, $route), 403, 'No tiene acceso a este recorrido.');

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
        ]);

        $organizationId = $actor->isPlatformStaff() ? (int) $filters['organization_id'] : $actor->tenant_organization_id;
        abort_if($organizationId === null, 403, 'No tiene una organización asignada.');

        $pendingItems = fn ($query) => $query
            ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
            ->whereDoesntHave('activeTransportScheduleItem');

        $page = $this->pendingQuery($organizationId)
            ->when($filters['department_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('branch', fn ($query) => $query->where('department_id', $id)))
            ->when($filters['municipality_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('branch', fn ($query) => $query->where('municipality_id', $id)))
            ->when($filters['locality_id'] ?? null, fn (Builder $query, $id) => $query->whereHas('branch', fn ($query) => $query->where('locality_id', $id)))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('request_code', 'ILIKE', '%'.addcslashes($search, '%_\\').'%')
                ->orWhereHas('organization', fn ($query) => $query->where('legal_name', 'ILIKE', '%'.addcslashes($search, '%_\\').'%'))))
            ->withSchedulingCounts()
            ->withCount('items')
            ->with([
                'serviceStatus:id,code',
                'organization:id,legal_name',
                'branch:id,name,address,municipality_id,locality_id',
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
        abort_unless($this->policy->manage($actor, $route), 403, 'No tiene acceso a este recorrido.');
        $data = $request->validate(['expected_version' => ['required', 'integer']]);

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data) {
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

    /** US5 (FR-024). */
    public function cancel(Request $request, TransportRoute $route): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->manage($actor, $route, 'transport_schedules.cancel'), 403, 'No tiene acceso a este recorrido.');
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

    /** US6 (FR-029). */
    public function unload(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        return $this->execute($request, $route, 'unload', [], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteExecution::unload($route, $stop, $data['expected_version'], $actor));
    }

    /** US6 (FR-030). */
    public function finish(Request $request, TransportRoute $route): JsonResponse
    {
        return $this->execute($request, $route, 'finish', [], fn (TransportRoute $route, User $actor, array $data) => CollectionRouteExecution::finish($route, $data['expected_version'], $actor));
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  callable(TransportRoute, User, array<string, mixed>): TransportRoute  $action
     */
    private function execute(Request $request, TransportRoute $route, string $event, array $rules, callable $action): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->manage($actor, $route), 403, 'No tiene acceso a este recorrido.');
        $data = $request->validate(['expected_version' => ['required', 'integer'], ...$rules]);

        return $this->withVersionConflict(function () use ($request, $route, $actor, $data, $event, $action) {
            $updated = $action($route, $actor, $data);

            $this->logSecurityEvent($request, 'COLLECTION_ROUTE_'.strtoupper($event), 'SUCCESS', "Recorrido '{$updated->route_code}': {$event}.", $actor, [
                'transport_route_id' => $updated->id, 'organization_id' => $updated->organization_id,
                'stop_id' => $request->route('stop')?->id,
            ]);

            return response()->json(['collection_route' => CollectionRouteResource::present($updated, self::exposesOrganization())]);
        });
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
            if (! $exception instanceof DeadlockException && ! $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            return response()->json(['message' => 'Otra operación modificó el recorrido o sus solicitudes al mismo tiempo. Recárguelo e intente de nuevo.'], 409);
        }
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
            ->whereHas('items', fn ($query) => $query
                ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
                ->whereDoesntHave('activeTransportScheduleItem'));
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
