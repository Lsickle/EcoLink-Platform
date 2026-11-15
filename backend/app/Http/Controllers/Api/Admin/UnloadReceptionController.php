<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Resources\UnloadReceptionResource;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Policies\CollectionRoutePolicy;
use App\Policies\UnloadReceptionPolicy;
use App\Services\CollectionRouteCheckpointRejected;
use App\Services\CollectionRouteMissingManifests;
use App\Services\UnloadReceptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Spec 015 (US1, T011, FR-016, contracts §1): recepción del punto de
 * descargue, vista del transportador. `{stop}` va con scopeBindings (404 si
 * no es del recorrido). Autorización: `UnloadReceptionPolicy::openOnRoute()`
 * (= `CollectionRoutePolicy::execute()`: tripulación asignada o Logística).
 *
 * US2 (T020, T023, contracts §1 "declare" y §2): `declare()` del
 * transportador; `index()`, `showForPlant()` y `weigh()` de la planta
 * receptora (`unload_receptions.weigh`, por su Solicitud de Descargue). La
 * planta no ve el resto del recorrido (FR-018).
 */
class UnloadReceptionController extends Controller
{
    use LogsSecurityEvents;

    public function __construct(
        private readonly UnloadReceptionPolicy $policy,
        private readonly CollectionRoutePolicy $routePolicy,
    ) {}

    /** GET `…/stops/{stop}/reception`: crea la recepción OPEN la primera vez (idempotente). */
    public function show(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $actor = $request->user();

        // Mismo criterio que `CollectionRouteController::authorizeRouteAction()` (T061a, M7).
        $this->authorizeOnRoute($actor, $route);

        $existed = $stop->unloadReception()->exists();

        try {
            $reception = UnloadReceptionService::open($route, $stop, $actor);
        } catch (CollectionRouteMissingManifests $missing) {
            // RN-193 (spec 013): 422 con la lista para enlazar cada manifiesto.
            return response()->json([
                'message' => $missing->headline,
                'code' => CollectionRouteCheckpointRejected::MANIFEST_NOT_SIGNED,
                'errors' => $missing->errors(),
                'missing_manifests' => $missing->missing,
            ], 422);
        }

        if (! $existed) {
            $this->logSecurityEvent($request, 'UNLOAD_RECEPTION_OPENED', 'SUCCESS', "Recorrido '{$route->route_code}': recepción abierta en el punto {$stop->stop_sequence}.", $actor, [
                'transport_route_id' => $route->id, 'organization_id' => $route->organization_id, 'stop_id' => $stop->id,
                'unload_reception_id' => $reception->id, 'mode' => $reception->mode,
            ]);
        }

        return response()->json(['reception' => UnloadReceptionResource::present($reception, $actor)]);
    }

    /** Contracts §1: `POST …/stops/{stop}/reception/declare` (OPEN -> DECLARED). */
    public function declare(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeOnRoute($actor, $route);

        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'groups' => ['required', 'array', 'min:1', 'max:200'],
            'groups.*.id' => ['required', 'integer'],
            'groups.*.declared_unload_kg' => ['required', 'numeric', 'min:0', 'max:9999999'],
            'groups.*.partial_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $reception = UnloadReceptionService::declare($route, $stop, (int) $data['expected_version'], $data['groups'], $actor);

        $this->logSecurityEvent($request, 'UNLOAD_RECEPTION_DECLARED', 'SUCCESS', "Recorrido '{$route->route_code}': descargue declarado en el punto {$stop->stop_sequence}.", $actor, [
            'transport_route_id' => $route->id, 'organization_id' => $route->organization_id, 'stop_id' => $stop->id,
            'unload_reception_id' => $reception->id,
            'partial_group_ids' => $reception->groups()->whereNotNull('partial_reason')->pluck('id')->all(),
        ]);

        return response()->json(['reception' => UnloadReceptionResource::present($reception, $actor)]);
    }

    /**
     * Spec 015 (US3, T025, contracts §1): `POST …/stops/{stop}/reception/external-close`
     * (EXTERNAL, DECLARED -> CLOSED). En una planta que opera en EcoLink, 403
     * (FR-005: ahí pesa la planta).
     */
    public function externalClose(Request $request, TransportRoute $route, TransportRouteStop $stop): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeOnRoute($actor, $route);

        // T029 (hallazgo T4): `UnloadReceptionPolicy::closeExternal()`; sin
        // recepción todavía, el servicio responde 422 RECEPTION_NOT_DECLARED.
        $existing = $stop->unloadReception()->first();
        abort_if($existing !== null && ! $this->policy->closeExternal($actor, $existing), 403, 'En una planta que opera en EcoLink el peso lo registra la planta.');

        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'groups' => ['required', 'array', 'min:1', 'max:200'],
            'groups.*.id' => ['required', 'integer'],
            'groups.*.received_weight_kg' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $reception = UnloadReceptionService::externalClose($route, $stop, (int) $data['expected_version'], $data['groups'], $actor);

        $this->logSecurityEvent($request, 'UNLOAD_RECEPTION_EXTERNAL_CLOSED', 'SUCCESS', "Recorrido '{$route->route_code}': descargue en gestor externo cerrado en el punto {$stop->stop_sequence}.", $actor, [
            'transport_route_id' => $route->id, 'organization_id' => $route->organization_id, 'stop_id' => $stop->id,
            'unload_reception_id' => $reception->id, 'requires_conciliation' => $reception->requires_conciliation,
            'receipt_file_ids' => $reception->receipts()->pluck('id')->all(),
        ]);

        return response()->json(['reception' => UnloadReceptionResource::present($reception, $actor)]);
    }

    /**
     * Contracts §2 y §4 (FR-013): `GET /unload-receptions`.
     *   - `side=plant` (por defecto con `unload_receptions.weigh`): las
     *     recepciones (ya declaradas) de las plantas de la organización del
     *     usuario, en modo PLATFORM.
     *   - `side=carrier` (US4, T027; por defecto sin ese permiso): Logística
     *     del transportador (`transport_schedules.read`) lista las recepciones
     *     de los recorridos de su organización que puede ver, en los dos modos.
     * Filtros `status` y `requires_conciliation` en los dos lados.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();

        $data = $request->validate([
            'side' => ['sometimes', 'string', 'in:plant,carrier'],
            'status' => ['sometimes', 'string', 'in:DECLARED,WEIGHED,CLOSED'],
            'requires_conciliation' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $side = $data['side'] ?? ($actor->hasPermission('unload_receptions.weigh') ? 'plant' : 'carrier');

        if ($side === 'carrier') {
            return $this->carrierIndex($actor, $data);
        }

        abort_unless($actor->hasPermission('unload_receptions.weigh') && $actor->tenant_organization_id !== null && ! $actor->isPlatformStaff(), 403, 'No tiene permiso para consultar las recepciones de su planta.');

        $page = UnloadReception::query()
            ->where('receiving_organization_id', $actor->tenant_organization_id)
            ->where('mode', UnloadReception::MODE_PLATFORM)
            ->where('status', '!=', UnloadReception::STATUS_OPEN)
            // Revisión de código spec 015 (hallazgo 4): el resto de
            // `UnloadReceptionPolicy::viewAsPlant()` (la Solicitud de
            // Descargue accesible) va en la consulta, para que `total` y
            // `last_page` cuenten solo lo visible.
            ->whereHas('unloadRequest', fn ($query) => $query->accessibleBy($actor))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(array_key_exists('requires_conciliation', $data), fn ($query) => $query->where('requires_conciliation', (bool) $data['requires_conciliation']))
            ->orderByDesc('declared_at')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            // Hallazgo 5: relaciones y nombres por lote.
            'data' => UnloadReceptionResource::presentPlantList($page->getCollection(), $actor),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Contracts §4 (US4, T027, FR-014b, aclaración 7): `GET
     * /unload-receptions/pending-unload` -- los grupos con remanente sin
     * descargar al finalizar el recorrido (`pending_unload`), de los
     * recorridos de la organización de Logística.
     */
    public function pendingUnload(Request $request): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeCarrierList($actor);

        $data = $request->validate(['per_page' => ['sometimes', 'integer', 'min:1', 'max:100']]);

        // Revisión de código spec 015 (hallazgo 4): el filtro de acceso
        // (recorridos visibles) va en la consulta, no después de paginar.
        $page = UnloadReceptionGroup::query()
            ->where('pending_unload', true)
            ->whereHas('reception', fn ($query) => $query
                ->where('tenant_organization_id', $actor->tenant_organization_id)
                ->whereHas('route', fn ($query) => self::scopeVisibleCarrierRoutes($query, $actor)))
            ->with(['reception.route', 'reception.receivingBranch:id,name', 'treatment:id,name', 'gestorOrganization:id,legal_name'])
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'data' => $page->getCollection()->map(fn (UnloadReceptionGroup $group) => [
                'group_id' => $group->id,
                'reception_id' => $group->unload_reception_id,
                'route' => ['id' => $group->reception->route->id, 'route_code' => $group->reception->route->route_code],
                'stop_id' => $group->reception->transport_route_stop_id,
                'plant' => ['id' => $group->reception->receivingBranch?->id, 'name' => $group->reception->receivingBranch?->name],
                'treatment' => ['id' => $group->treatment_id, 'name' => $group->treatment?->name],
                'gestor' => ['id' => $group->gestor_organization_id, 'name' => $group->gestorOrganization?->legal_name],
                'remaining_kg' => $group->remaining_kg,
                'partial_reason' => $group->partial_reason,
                'closed_at' => $group->reception->closed_at?->toJSON(),
            ])->values()->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** @param  array<string, mixed>  $data */
    private function carrierIndex(\App\Models\User $actor, array $data): JsonResponse
    {
        $this->authorizeCarrierList($actor);

        // Revisión de código spec 015 (hallazgos 4 y 5): acceso en la
        // consulta (recorridos visibles) y filas presentadas por lote.
        $page = UnloadReception::query()
            ->where('tenant_organization_id', $actor->tenant_organization_id)
            ->whereHas('route', fn ($query) => self::scopeVisibleCarrierRoutes($query, $actor))
            ->when($data['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when(array_key_exists('requires_conciliation', $data), fn ($query) => $query->where('requires_conciliation', (bool) $data['requires_conciliation']))
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 15));

        return response()->json([
            'data' => UnloadReceptionResource::presentCarrierList($page->getCollection(), $actor),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /**
     * Hallazgo 4: `CollectionRoutePolicy::view()` en SQL para Logística del
     * transportador (`authorizeCarrierList()` ya exige
     * `transport_schedules.read`, tenant y no staff): recorridos (trip) de
     * su organización.
     */
    private static function scopeVisibleCarrierRoutes(\Illuminate\Database\Eloquent\Builder $query, \App\Models\User $actor): void
    {
        $query->where('route_kind', TransportRoute::KIND_TRIP)
            ->where('organization_id', $actor->tenant_organization_id);
    }

    /** Logística del transportador (no la tripulación ni el staff). */
    private function authorizeCarrierList(\App\Models\User $actor): void
    {
        abort_unless($actor->hasPermission('transport_schedules.read') && $actor->tenant_organization_id !== null && ! $actor->isPlatformStaff(), 403, 'No tiene permiso para consultar los descargues de sus recorridos.');
    }

    /** Contracts §2: `GET /unload-receptions/{reception}` (vista de la planta). */
    public function showForPlant(Request $request, UnloadReception $reception): JsonResponse
    {
        $actor = $request->user();
        $this->authorizeAsPlant($actor, $reception);

        return response()->json(['reception' => UnloadReceptionResource::presentForPlant($reception, $actor)]);
    }

    /** Contracts §2: `POST /unload-receptions/{reception}/weigh` (DECLARED -> WEIGHED, genera el MDE). */
    public function weigh(Request $request, UnloadReception $reception): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->weigh($actor, $reception), 403, 'El peso recibido lo registra el personal de la planta que recibe.');

        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'groups' => ['required', 'array', 'min:1', 'max:200'],
            'groups.*.id' => ['required', 'integer'],
            'groups.*.received_weight_kg' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $reception = UnloadReceptionService::weigh($reception, (int) $data['expected_version'], $data['groups'], $actor);

        $this->logSecurityEvent($request, 'UNLOAD_RECEPTION_WEIGHED', 'SUCCESS', "Peso recibido registrado en la planta (recepción {$reception->id}).", $actor, [
            'unload_reception_id' => $reception->id, 'organization_id' => $reception->receiving_organization_id,
            'manifest_unload_id' => $reception->manifest_unload_id, 'requires_conciliation' => $reception->requires_conciliation,
        ]);

        return response()->json(['reception' => UnloadReceptionResource::presentForPlant($reception, $actor)]);
    }

    /**
     * Spec 015 (T029, aclaración 15, contracts §2): `POST
     * /unload-receptions/{reception}/reweigh` -- la planta corrige el peso
     * antes de las dos firmas: anula el MDE y genera otro.
     */
    public function reweigh(Request $request, UnloadReception $reception): JsonResponse
    {
        $actor = $request->user();
        abort_unless($this->policy->weigh($actor, $reception), 403, 'El peso recibido lo corrige el personal de la planta que recibe.');

        $data = $request->validate([
            'expected_version' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:2000'],
            'groups' => ['required', 'array', 'min:1', 'max:200'],
            'groups.*.id' => ['required', 'integer'],
            'groups.*.received_weight_kg' => ['required', 'numeric', 'min:0', 'max:9999999'],
        ]);

        $previousManifestId = $reception->manifest_unload_id;
        $reception = UnloadReceptionService::reweigh($reception, (int) $data['expected_version'], trim($data['reason']), $data['groups'], $actor);

        $this->logSecurityEvent($request, 'UNLOAD_RECEPTION_REWEIGHED', 'SUCCESS', "Peso recibido corregido en la planta (recepción {$reception->id}); manifiesto anulado y reemplazado.", $actor, [
            'unload_reception_id' => $reception->id, 'organization_id' => $reception->receiving_organization_id,
            'voided_manifest_unload_id' => $previousManifestId, 'manifest_unload_id' => $reception->manifest_unload_id,
            'requires_conciliation' => $reception->requires_conciliation,
        ]);

        return response()->json(['reception' => UnloadReceptionResource::presentForPlant($reception, $actor)]);
    }

    private function authorizeOnRoute(\App\Models\User $actor, TransportRoute $route): void
    {
        if (! $this->policy->openOnRoute($actor, $route)) {
            $visible = $this->routePolicy->view($actor, $route) || $this->routePolicy->viewAsChainGestor($actor, $route);
            abort(403, $visible ? 'No tiene permiso para esta acción.' : 'No tiene acceso a este recorrido.');
        }
    }

    /** Una recepción OPEN no existe todavía para la planta (404); fuera de su planta, 403. */
    private function authorizeAsPlant(\App\Models\User $actor, UnloadReception $reception): void
    {
        if ($reception->status === UnloadReception::STATUS_OPEN && $this->policy->plantSide($actor, $reception)) {
            abort(404);
        }

        abort_unless($this->policy->viewAsPlant($actor, $reception), 403, 'No tiene acceso a esta recepción.');
    }
}
