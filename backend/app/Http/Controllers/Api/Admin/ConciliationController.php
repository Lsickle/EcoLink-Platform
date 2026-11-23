<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CounterConciliationRequest;
use App\Http\Requests\Admin\StoreConciliationRequest;
use App\Http\Resources\ConciliationGroupResource;
use App\Http\Resources\ConciliationResource;
use App\Http\Resources\ConciliationRowResource;
use App\Models\Conciliation;
use App\Models\UnloadReceptionGroup;
use App\Policies\ConciliationPolicy;
use App\Services\ConciliationInboxQuery;
use App\Services\ConciliationService;
use App\Services\SecurityEventLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Spec 019 (US1, T014; contracts §3 a §6; CU-073): conciliación de pesos de
 * un grupo tratamiento + gestor fuera de tolerancia.
 *
 * Orden de las respuestas (FR-015, FR-016, FR-019):
 *   1. sin el permiso del endpoint → 403 (antes de buscar nada);
 *   2. no visible, inexistente o uuid mal formado → el mismo 404;
 *   3. policy: abrir (`open`, bilateral) o intentar responder (`respond`,
 *      sin mirar el turno) → 403 para el staff, la organización inactiva o
 *      un grupo de una sola parte (T027 lo habilitará por
 *      `registerSingleParty`);
 *   4. el servicio, con la fila bloqueada: 409 `CONCILIATION_CHANGED` antes
 *      que el 403 del turno, y los 422/409 de negocio.
 */
class ConciliationController extends Controller
{
    /** FR-016: el mismo 404 para un grupo inexistente, mal formado o no visible (§2 y §3). */
    private const GROUP_NOT_FOUND_MESSAGE = 'No se encontró el grupo.';

    /**
     * Contracts §1 (US2, FR-020): bandeja. `to_conciliate` lista grupos; las
     * demás pestañas, conciliaciones. Una consulta por página más el conteo,
     * con las relaciones precargadas (sin N+1) y los permisos del actor
     * memorizados para `can_open`.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(ConciliationPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar conciliaciones.');

        $filters = $request->validate([
            'tab' => ['required', 'string', Rule::in(ConciliationInboxQuery::tabsFor($actor))],
            'counterpart_organization_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'receiving_branch_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'weighed_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'weighed_to' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after_or_equal:weighed_from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $tab = $filters['tab'];
        $perPage = (int) ($filters['per_page'] ?? 15);

        return $actor->rememberingPermissions(function () use ($actor, $tab, $filters, $perPage, $request) {
            if ($tab === ConciliationInboxQuery::TAB_TO_CONCILIATE) {
                $page = ConciliationInboxQuery::orderGroups(ConciliationInboxQuery::toConciliate($actor, $filters))
                    ->with(ConciliationGroupResource::RELATIONS)
                    ->paginate($perPage);
                $rows = ConciliationGroupResource::collection($page->getCollection())->resolve($request);
            } else {
                $page = ConciliationInboxQuery::orderConciliations(ConciliationInboxQuery::conciliations($actor, $tab, $filters), $tab)
                    ->with(ConciliationRowResource::RELATIONS)
                    ->paginate($perPage);
                $rows = ConciliationRowResource::collection($page->getCollection())->resolve($request);
            }

            return response()->json([
                'data' => $rows,
                'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            ]);
        });
    }

    /** Contracts §1b: opciones de los filtros, solo de lo visible para el actor (FR-016). */
    public function filters(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(ConciliationPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar conciliaciones.');

        return response()->json(['data' => ConciliationInboxQuery::filterOptions($actor)]);
    }

    /**
     * Contracts §2: comparativo de un grupo para abrir. Si ya tiene
     * conciliación, solo su uuid (el frontend redirige). No visible, o sin
     * conciliación y no conciliable (H3) → el mismo 404 que `store`.
     */
    public function group(Request $request, string $group): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(ConciliationPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar conciliaciones.');

        $found = preg_match('/^[1-9][0-9]{0,17}$/', $group) === 1
            ? UnloadReceptionGroup::query()->visibleTo($actor)->with([...ConciliationGroupResource::RELATIONS, 'conciliation:id,uuid,unload_reception_group_id'])->find((int) $group)
            : null;
        abort_if($found === null, 404, self::GROUP_NOT_FOUND_MESSAGE);

        if ($found->conciliation !== null) {
            return response()->json(['data' => ['conciliation_uuid' => $found->conciliation->uuid]]);
        }

        // H3: sin conciliación, solo los grupos que se pueden conciliar
        // (fuera de tolerancia y recepción CLOSED); el resto, el mismo 404.
        abort_unless(ConciliationGroupResource::isOpenable($found), 404, self::GROUP_NOT_FOUND_MESSAGE);

        return response()->json(['data' => ConciliationGroupResource::detail($found, $request)]);
    }

    /** Contracts §3: `POST conciliations` (multipart). 201 con `{ data, warnings }`. */
    public function store(StoreConciliationRequest $request): JsonResponse
    {
        $actor = $request->user();
        $group = UnloadReceptionGroup::query()->visibleTo($actor)->with('reception')->find($request->integer('unload_reception_group_id'));
        abort_if($group === null, 404, self::GROUP_NOT_FOUND_MESSAGE);

        // R3/R4 (T027): la ability depende del modo que tendría la conciliación.
        $ability = ConciliationPolicy::modeFor($group->reception) === Conciliation::MODE_SINGLE_PARTY ? 'registerSingleParty' : 'open';
        abort_unless(Gate::forUser($actor)->allows($ability, [Conciliation::class, $group]), 403, 'No puede abrir una conciliación para este grupo.');

        $result = ConciliationService::open(
            $group, $actor,
            (string) $request->validated('quantity_kg'),
            (string) $request->validated('reason'),
            $request->file('evidence', []),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($result['conciliation'], $request, $result['warnings'])->setStatusCode(201);
    }

    /** Contracts §4: `GET conciliations/{uuid}`. */
    public function show(Request $request, string $conciliation): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(ConciliationPolicy::READ_PERMISSION), 403, 'No tiene permiso para consultar conciliaciones.');

        return $this->detail(Conciliation::findVisibleOrFail($conciliation, $actor), $request);
    }

    /** Contracts §5: `POST conciliations/{uuid}/accept`. 200 con `{ data }`. */
    public function accept(Request $request, string $conciliation): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor->hasPermission(ConciliationPolicy::MANAGE_PERMISSION), 403, 'No tiene permiso para conciliar.');

        $data = $request->validate(['proposal_uuid' => ['required', 'uuid']]);
        $found = $this->respondable($conciliation, $request);

        return $this->detail(ConciliationService::accept($found, $actor, $data['proposal_uuid'], SecurityEventLogger::contextFromRequest($request)), $request);
    }

    /** Contracts §6: `POST conciliations/{uuid}/counter` (multipart). 200 con `{ data, warnings }`. */
    public function counter(CounterConciliationRequest $request, string $conciliation): JsonResponse
    {
        $actor = $request->user();
        $found = $this->respondable($conciliation, $request);

        $result = ConciliationService::counter(
            $found, $actor,
            (string) $request->validated('proposal_uuid'),
            (string) $request->validated('quantity_kg'),
            (string) $request->validated('reason'),
            $request->file('evidence', []),
            SecurityEventLogger::contextFromRequest($request),
        );

        return $this->detail($result['conciliation'], $request, $result['warnings']);
    }

    private function respondable(string $uuid, Request $request): Conciliation
    {
        $actor = $request->user();
        $conciliation = Conciliation::findVisibleOrFail($uuid, $actor);
        abort_unless(Gate::forUser($actor)->allows('respond', $conciliation), 403, 'No puede responder esta conciliación.');

        return $conciliation;
    }

    /**
     * `{ data }`, o `{ data, warnings }` cuando el endpoint devuelve avisos
     * (contracts §3 y §6: `warnings` siempre presente en esos dos).
     *
     * @param  list<string>|null  $warnings
     */
    private function detail(Conciliation $conciliation, Request $request, ?array $warnings = null): JsonResponse
    {
        $resource = new ConciliationResource(ConciliationResource::loadFor($conciliation));

        if ($warnings !== null) {
            $resource->additional(['warnings' => $warnings]);
        }

        return $resource->response($request);
    }
}
