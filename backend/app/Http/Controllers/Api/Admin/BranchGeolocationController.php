<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Department;
use App\Models\Municipality;
use App\Policies\BranchGeolocationPolicy;
use App\Services\BranchGeolocationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Spec 012b (US1, FR-001 a FR-007, FR-006 opción B, contracts "Ubicación de
 * sedes"): panel de ubicación de una sede. SOLO escribe la ubicación (lista
 * blanca en `BranchGeolocationService`), nunca pasa por
 * `BranchController::update()` ni por el Fillable de `Branch`. No confundir
 * con `BranchLocationController` (Muelles).
 *
 *   - quien no puede ver la sede recibe 404 (no se revela que existe);
 *   - quien la ve pero no puede escribir la ubicación, 403;
 *   - la programadora, 409 `LOCATION_CONFIRMED_BY_OWNER` si la dueña confirmó.
 */
class BranchGeolocationController extends Controller
{
    use LogsSecurityEvents;

    public function __construct(
        private readonly BranchGeolocationPolicy $policy,
        private readonly BranchGeolocationService $service,
    ) {}

    public function show(Request $request, Branch $branch): JsonResponse
    {
        $this->authorizeView($request, $branch);

        return response()->json(['data' => $this->service->present($branch, $request->user())]);
    }

    public function suggest(Request $request, Branch $branch): JsonResponse
    {
        $this->authorizeManage($request, $branch);
        $data = $request->validate(['expected_location_version' => ['required', 'integer']]);

        return response()->json(['data' => $this->service->suggest($branch, $request->user(), (int) $data['expected_location_version'])]);
    }

    public function confirm(Request $request, Branch $branch): JsonResponse
    {
        $this->authorizeManage($request, $branch);
        $actor = $request->user();

        $data = $request->validate([
            'expected_location_version' => ['required', 'integer'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'acknowledge_warnings' => ['sometimes', 'boolean'],
        ]);

        $result = $this->service->confirm(
            $branch,
            $actor,
            (float) $data['latitude'],
            (float) $data['longitude'],
            (int) $data['expected_location_version'],
            (bool) ($data['acknowledge_warnings'] ?? false),
        );
        $confirmed = $result['branch'];

        // Visible para la dueña en la pestaña "Actividad" (research R6.2).
        $this->logSecurityEvent($request, 'BRANCH_LOCATION_CONFIRMED', 'SUCCESS', "Ubicación de la sucursal '{$confirmed->name}' confirmada.", $actor, [
            'branch_id' => $confirmed->id,
            'organization_id' => $confirmed->organization_id,
            'confirmed_by_organization_id' => $actor->tenant_organization_id,
            'by_owner' => (int) $actor->tenant_organization_id === (int) $confirmed->organization_id,
            'previous' => $result['previous'],
            'new' => ['latitude' => (float) $confirmed->latitude, 'longitude' => (float) $confirmed->longitude],
            'source' => $confirmed->location_source,
        ]);

        return response()->json(['data' => $this->service->present($confirmed->fresh(), $actor, allowLookup: false)]);
    }

    /**
     * US6-2 (contracts "GET /branches/location-review"): "Sedes por confirmar".
     *   - `scope=own`: las de la organización del actor (`branches.read`);
     *     staff, todas o las de `organization_id`;
     *   - `scope=schedulable`: sedes de Generadores clientes que el actor puede
     *     confirmar (`BranchGeolocationPolicy::manageAsScheduler`, misma regla
     *     en consulta); `organization` solo id y razón social y
     *     `pending_requests_count` solo de lo programable.
     */
    public function review(Request $request): JsonResponse
    {
        $actor = $request->user();
        $filters = $request->validate([
            'scope' => ['sometimes', Rule::in(['own', 'schedulable'])],
            'organization_id' => ['sometimes', 'nullable', 'integer'],
            'status' => ['sometimes', 'array'],
            'status.*' => [Rule::in([Branch::LOCATION_NONE, Branch::LOCATION_PENDING, Branch::LOCATION_CONFIRMED])],
            'department_id' => ['sometimes', 'nullable', 'integer'],
            'municipality_id' => ['sometimes', 'nullable', 'integer'],
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $schedulable = ($filters['scope'] ?? 'own') === 'schedulable';
        $organizationId = $actor->isPlatformStaff() ? ($filters['organization_id'] ?? null) : $actor->tenant_organization_id;

        if ($schedulable) {
            abort_unless($actor->hasPermission('transport_schedules.update'), 403, 'No tiene permiso para programar recolecciones.');
            abort_if($organizationId === null, 422, 'Indique la organización que programa.');
            $base = Branch::query()
                ->where('organization_id', '!=', $organizationId)
                ->whereHas('organization', fn (Builder $query) => $query->withCapability('can_generate_waste'))
                ->where(fn (Builder $query) => $query
                    ->whereIn('id', BranchGeolocationPolicy::schedulableRequests((int) $organizationId)->select('branch_id'))
                    ->orWhereIn('id', BranchGeolocationPolicy::activeRouteCollections((int) $organizationId)->select('source_branch_id')));
        } else {
            abort_unless($actor->hasPermission('branches.read'), 403, 'No tiene permiso para consultar sedes.');
            abort_if(! $actor->isPlatformStaff() && $organizationId === null, 403, 'No tiene una organización asignada.');
            $base = Branch::query()->when($organizationId !== null, fn (Builder $query) => $query->where('organization_id', $organizationId));
        }

        $facets = $this->reviewFacets(clone $base);

        $base->when($filters['department_id'] ?? null, fn (Builder $query, $id) => $query->where('department_id', $id))
            ->when($filters['municipality_id'] ?? null, fn (Builder $query, $id) => $query->where('municipality_id', $id))
            ->when($filters['search'] ?? null, fn (Builder $query, string $search) => $query->where(fn (Builder $query) => $query
                ->where('name', 'ILIKE', '%'.addcslashes($search, '%_\\').'%')
                ->orWhere('address', 'ILIKE', '%'.addcslashes($search, '%_\\').'%')));

        $counts = (clone $base)->toBase()->selectRaw('location_status, count(*) as total')->groupBy('location_status')->pluck('total', 'location_status');
        $statuses = $filters['status'] ?? [Branch::LOCATION_NONE, Branch::LOCATION_PENDING];

        // Hallazgo D (prueba web 2026-11-10): "por programar" usa el mismo
        // criterio de `pending-items`; las solicitudes cuyos residuos ya
        // están todos en un recorrido activo no cuentan.
        $pendingRequests = $schedulable
            ? fn ($query) => $query->whereIn('id', BranchGeolocationPolicy::schedulableRequests((int) $organizationId)->withUnscheduledItems()->select('id'))
            : fn ($query) => $query->whereHas('serviceStatus', fn ($query) => $query->where('code', 'APPROVED'));

        $page = $base->whereIn('location_status', $statuses)
            ->with(['organization:id,legal_name', 'municipality:id,name'])
            ->withCount(['serviceRequests as pending_requests_count' => $pendingRequests])
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 25);

        $data = $page->getCollection()->map(function (Branch $branch) use ($actor, $schedulable) {
            $blockedReason = $schedulable
                ? ($branch->isLocationConfirmedByOwner() ? 'LOCATION_CONFIRMED_BY_OWNER' : null)
                : null;

            return [
                'id' => $branch->id,
                'name' => $branch->name,
                'address' => $branch->address,
                'municipality' => $branch->municipality?->only(['id', 'name']),
                'organization' => $branch->organization?->only(['id', 'legal_name']),
                'location' => $branch->locationPayload(),
                'suggested' => BranchGeolocationService::suggestedPayload($branch),
                'pending_requests_count' => (int) $branch->pending_requests_count,
                'can_confirm' => $schedulable ? $blockedReason === null : $this->policy->manageAsOwner($actor, $branch),
                'blocked_reason' => $blockedReason,
                'location_version' => $branch->location_version,
            ];
        })->values();

        return response()->json([
            'data' => $data,
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'counts' => collect([Branch::LOCATION_NONE, Branch::LOCATION_PENDING, Branch::LOCATION_CONFIRMED])
                ->mapWithKeys(fn (string $status) => [$status => (int) ($counts[$status] ?? 0)])->all(),
            'facets' => $facets,
        ]);
    }

    /**
     * Hallazgo web 2026-11-10 (igual que `facets` de `pending-items`, 012):
     * opciones de los filtros geográficos sobre TODAS las sedes del alcance
     * que el actor puede ver (`own` o `schedulable`), sin paginar y sin
     * aplicar estado, departamento, municipio ni búsqueda. LOGÍSTICA no tiene
     * `geography.read`. El departamento sale de la sede o de su municipio.
     *
     * @return array{departments: list<array{id: int, name: string}>, municipalities: list<array{id: int, name: string, department_id: int|null}>}
     */
    private function reviewFacets(Builder $scope): array
    {
        $branches = $scope->select(['department_id', 'municipality_id'])->distinct()->get();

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
        ];
    }

    private function authorizeView(Request $request, Branch $branch): void
    {
        abort_unless($this->policy->view($request->user(), $branch), 404);
    }

    private function authorizeManage(Request $request, Branch $branch): void
    {
        $this->authorizeView($request, $branch);
        abort_unless($this->policy->manage($request->user(), $branch), 403, 'No tiene permiso para cambiar la ubicación de esta sede.');
    }
}
