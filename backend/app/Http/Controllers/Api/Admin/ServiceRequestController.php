<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Resources\GeneratorCollectionsView;
use App\Models\Branch;
use App\Models\CancellationReason;
use App\Models\Organization;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\TransportScheduleItem;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Notifications\CollectionRemovedByGeneratorNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use App\Policies\ServiceRequestPolicy;
use App\Services\CollectionRouteLifecycle;
use App\Services\CommercialCounterpartyService;
use App\Services\OrganizationNotifier;
use App\Services\Quantities\WasteQuantityAccess;
use App\Services\Quantities\WasteQuantityLedger;
use App\Services\ServiceRequestApprovalService;
use App\Services\ServiceRequestDecisionService;
use App\Services\TreatmentApprovalPresenter;
use App\Services\Treatments\ServiceRequestTreatmentStatus;
use App\Services\WasteEligibilityService;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fase 1b del Módulo Solicitudes de Servicio (D-S01/D-S02/D-S04/D-S06/D-S09/
 * D-S12/D-S25/D-S27) -- CRUD + ciclo de vida temprano de
 * `waste_service_requests`. La lógica de agregado cabecera<->ítems y las
 * transiciones de cabecera viven en {@see ServiceRequestApprovalService}
 * (D-S27), NO en este controller.
 *
 * Acceso NO simétrico -- ver docblock completo en `ServiceRequestPolicy`:
 * el Generador dueño ve/edita/cancela SU solicitud; un Gestor con AL MENOS
 * UN ítem asignado puede VERLA pero solo EVALUAR sus propios ítems; platform
 * staff, acceso total.
 *
 * Transiciones `APPROVED->SCHEDULED`/`SCHEDULED->IN_EXECUTION`/
 * `IN_EXECUTION->COMPLETED` NO se exponen aquí -- ya sembradas como
 * placeholder en `ServiceRequestWorkflowSeeder` para completar el grafo,
 * pertenecen al futuro módulo de Programación/Dispatch (Fase 2).
 */
class ServiceRequestController extends Controller
{
    use DetectsConcurrencyErrors;
    use LogsSecurityEvents;

    /**
     * Un Generador ve SUS solicitudes (`organization_id` propio); el
     * destinatario y el Gestor, según `WasteServiceRequest::scopeVisibleTo()`
     * (spec 011, research R3); en filas viejas sin destinatario, el Gestor con
     * AL MENOS UN ítem asignado; platform staff ve todas (filtro
     * `organization_id` opcional, mismo patrón ya usado en
     * `PreapprovedWasteController::index()`). Una misma organización con doble
     * capacidad (Generador Y Gestor) ve la UNIÓN de ambos criterios.
     * Spec 011 (FR-026): `status=INTERMEDIARY_APPROVED` filtra las "Aprobadas
     * por el Subgestor".
     */
    public function index(Request $request)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->viewAny($actor), 403, 'No tiene permiso para consultar solicitudes de servicio.');

        // Spec 017 (T020, aclaración 6): "Esperando mi decisión".
        // `own=1` y `status=in_progress` (T026): propias del Generador, en curso.
        $request->validate([
            'awaiting' => ['sometimes', 'string', 'in:me'],
            'own' => ['sometimes', 'boolean'],
            // Hallazgo #5 (revisión T033): `status[]=x` daba 500.
            'status' => ['sometimes', 'nullable', 'string', 'max:30'],
        ]);
        $ownOnly = $request->boolean('own') && ! $actor->isPlatformStaff() && $actor->tenant_organization_id !== null;

        $organizationId = $request->input('organization_id');
        $search = $request->input('search');
        $statusCode = $request->input('status');
        $awaitingMe = $request->input('awaiting') === 'me' && ! $actor->isPlatformStaff() && $actor->tenantOrganization !== null;

        // Spec 012 (hallazgo de navegador 2026-11-09): `schedulable=1` deja solo
        // las que el actor puede programar (`schedulableBy()`, versión en
        // consulta de `SchedulingAuthorization`). Lo usa el Calendario viejo
        // para no ofrecer al Gestor una solicitud de cadena (la programa el
        // Subgestor). Para EcoLink, `organization_id` es entonces la
        // organización que programa, no el Generador.
        $schedulableOnly = $request->boolean('schedulable');
        $schedulerId = $actor->isPlatformStaff()
            ? ($organizationId ? (int) $organizationId : null)
            : $actor->tenant_organization_id;

        $serviceRequests = WasteServiceRequest::query()
            ->when($actor->isPlatformStaff() && ! $schedulableOnly, fn ($query) => $query->when($organizationId, fn ($query) => $query->where('organization_id', $organizationId)))
            ->when($schedulableOnly, fn ($query) => $schedulerId === null ? $query->whereRaw('1 = 0') : $query->schedulableBy($schedulerId))
            // Spec 011 (research R3, FR-011/FR-012): el destinatario la ve desde
            // que se envía (no los Borradores); el Gestor de la cadena, solo
            // desde que el Subgestor aprobó el primer paso. El join contra los
            // ítems queda solo para las filas ANTERIORES al destinatario único.
            ->visibleTo($actor)
            // T035 (hallazgo 5): el paso de cada fila sin consultas por fila.
            ->withDecisionAggregates()
            // Spec 017 (T020): sobre `visibleTo`, sin ampliar el alcance; el staff lo ignora.
            ->when($awaitingMe, fn ($query) => $query->awaitingDecisionBy($actor->tenantOrganization))
            ->when($ownOnly, fn ($query) => $query->ownedBy((int) $actor->tenant_organization_id))
            // Spec 012 (FR-007): estado de programación sin consultas por fila.
            ->withSchedulingCounts()
            ->when($search, fn ($query) => $query->where('request_code', 'ILIKE', "%{$search}%"))
            ->when($statusCode, function ($query) use ($statusCode, $actor) {
                // Spec 017 (T026): estado sintético "no final".
                if ($statusCode === 'in_progress') {
                    $query->inProgress();

                    return;
                }

                $hasStatus = fn (string $code) => fn ($query) => $query->whereHas('serviceStatus', fn ($query) => $query->where('code', $code));

                if ($actor->isPlatformStaff() || ! in_array($statusCode, ['UNDER_REVIEW', 'INTERMEDIARY_APPROVED'], true)) {
                    $query->where($hasStatus($statusCode));

                    return;
                }

                // Spec 011 (decisión del usuario 2026-11-09): para el Generador
                // dueño, INTERMEDIARY_APPROVED es UNDER_REVIEW (ver
                // `generatorChainView()`). Sus propias solicitudes en ese
                // estado entran con `UNDER_REVIEW` y no con
                // `INTERMEDIARY_APPROVED`; las que ve como destinatario o
                // Gestor, con su estado real.
                $ownerId = $actor->tenant_organization_id;

                $statusCode === 'UNDER_REVIEW'
                    ? $query->where(fn ($query) => $query->where($hasStatus('UNDER_REVIEW'))
                        ->orWhere(fn ($query) => $query->where('organization_id', $ownerId)->where($hasStatus('INTERMEDIARY_APPROVED'))))
                    : $query->where($hasStatus('INTERMEDIARY_APPROVED'))->where('organization_id', '!=', $ownerId);
            })
            ->with([
                'organization:id,legal_name',
                // Destinatario en el LISTADO (2026-08-18): sin él, distinguir a
                // quién va dirigida cada solicitud obligaba a entrar una por una.
                'counterpartyOrganization:id,legal_name',
                'branch:id,name',
                'serviceStatus',
                // Spec 011 (FR-024): quién decidió cada paso.
                'intermediaryDecidedByUser:id,username',
                'decidedByUser:id,username',
            ])
            ->orderByDesc('created_at')
            // T033: tope de 100 filas por página.
            ->paginate(min(max($request->integer('per_page', 15), 1), 100));

        // Spec 011 (contracts/api.md): paso actual y quién decide, calculados
        // ANTES de la máscara de la spec 006 (que reescribe el Gestor).
        $serviceRequests->getCollection()->transform(function (WasteServiceRequest $serviceRequest) use ($actor) {
            $decision = $this->decisionFields($serviceRequest);
            $serviceRequest->makeHidden([...WasteServiceRequest::DECISION_AGGREGATE_COLUMNS, 'accepted_items_count']);

            if (! $this->isGeneratorView($serviceRequest, $actor)) {
                return [...$serviceRequest->toArray(), ...$decision];
            }

            // Spec 006, T029b M2: al Generador no se le envía el id del Gestor
            // que está detrás de su contraparte. La regla de destinatario único
            // se resuelve en el servidor, así que el cliente no lo necesita.
            $isChain = $decision['requires_intermediary_approval'];
            $this->maskGestorIdForGenerator($serviceRequest);

            return $this->generatorChainView([...$serviceRequest->toArray(), ...$decision], $serviceRequest, $isChain);
        });

        return response()->json($serviceRequests);
    }

    /**
     * El actor mira la solicitud como su Generador dueño (no platform staff):
     * aplica la máscara de la spec 006 (FR-013).
     */
    private function isGeneratorView(WasteServiceRequest $serviceRequest, User $actor): bool
    {
        return ! $actor->isPlatformStaff() && $serviceRequest->organization_id === $actor->tenant_organization_id;
    }

    /**
     * Spec 011 (contracts/api.md, FR-024/FR-025): campos del paso actual, que
     * el frontend usa para el texto del paso y para mostrar "Aprobar/Rechazar
     * solicitud" solo a quien decide.
     *
     * Se calcula sobre el modelo SIN la máscara de la spec 006 (que reescribe
     * el Gestor); `generatorChainView()` aplica después la vista del
     * Generador.
     *
     * @return array{pending_decider_organization_id: int|null, requires_intermediary_approval: bool, rejected_step: string|null}
     */
    private function decisionFields(WasteServiceRequest $serviceRequest): array
    {
        [, $unscheduled] = $serviceRequest->serviceStatus?->code === 'APPROVED' ? $serviceRequest->schedulingCounts() : [0, null];

        return [
            'pending_decider_organization_id' => $serviceRequest->pendingDeciderOrganizationId(),
            'requires_intermediary_approval' => $serviceRequest->requiresIntermediaryApproval(),
            'rejected_step' => $serviceRequest->rejected_step,
            // Spec 012 (FR-007, contracts/api.md): estado de programación,
            // solo en una solicitud Aprobada.
            'scheduling_status' => $serviceRequest->schedulingStatus(),
            'unscheduled_items_count' => $unscheduled,
        ];
    }

    /**
     * Spec 011 (spec 006 FR-013; decisión del usuario 2026-11-09): el
     * Generador de una solicitud en cadena NO percibe el paso intermedio.
     * Para él es una solicitud de un solo paso con su contraparte (el
     * Subgestor):
     *   - `INTERMEDIARY_APPROVED` se ve como `UNDER_REVIEW` (`service_status`
     *     y `service_status_id`);
     *   - sin `intermediary_decided_at/by/by_user`;
     *   - `requires_intermediary_approval: false`, `rejected_step: FINAL` y
     *     el decisor pendiente es su contraparte;
     *   - sin el usuario del Gestor que tomó la decisión final
     *     (`decided_by`/`decided_by_user` en NULL; sí la fecha y el resultado).
     * Solo cambia la respuesta; el Subgestor, el Gestor y EcoLink ven el
     * estado real.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function generatorChainView(array $payload, WasteServiceRequest $serviceRequest, bool $isChain): array
    {
        // Spec 012 (contracts/api.md, FR-018): el tipo de flujo no se le
        // muestra al Generador dueño (máscara de la spec 011), en ningún flujo.
        unset($payload['flow_type']);

        if (! $isChain) {
            return $payload;
        }

        if (($payload['service_status']['code'] ?? null) === 'INTERMEDIARY_APPROVED') {
            $underReview = $this->underReviewStatusFor((int) $serviceRequest->organization_id);
            $payload['service_status'] = $underReview->toArray();
            $payload['service_status_id'] = $underReview->id;
        }

        if ($payload['pending_decider_organization_id'] !== null) {
            $payload['pending_decider_organization_id'] = $serviceRequest->counterparty_organization_id;
        }

        if ($serviceRequest->intermediary_decided_at !== null) {
            $payload['decided_by'] = null;
            $payload['decided_by_user'] = null;
        }

        // T033 (hallazgo 5): `updated_by` revelaba al usuario del Gestor que
        // decidió (o al del Subgestor en el primer paso).
        unset(
            $payload['intermediary_decided_at'], $payload['intermediary_decided_by'], $payload['intermediary_decided_by_user'],
            $payload['updated_by'], $payload['updated_by_user'],
        );

        $payload['requires_intermediary_approval'] = false;
        $payload['rejected_step'] = $payload['rejected_step'] === null ? null : 'FINAL';

        return $payload;
    }

    /** @var array<int, ServiceStatus> */
    private array $underReviewStatuses = [];

    /** `UNDER_REVIEW` de la organización (personalizado) o el global (D-S02). */
    private function underReviewStatusFor(int $organizationId): ServiceStatus
    {
        return $this->underReviewStatuses[$organizationId] ??= ServiceStatus::query()
            ->where('code', 'UNDER_REVIEW')
            ->where(fn ($query) => $query->where('organization_id', $organizationId)->orWhereNull('organization_id'))
            ->orderByRaw('organization_id IS NULL')
            ->firstOrFail();
    }

    /**
     * Hallazgo Media (especialista-seguridad, revisión de
     * `ServiceRequestController`, 2026-07-19, confirmado por el usuario):
     * antes de este fix, CUALQUIER Gestor con al menos un ítem asignado veía
     * el detalle COMPLETO de los ítems de OTROS Gestores en la misma
     * solicitud (razón social, cantidades, tratamiento) -- una fuga de datos
     * comerciales entre competidores. Ahora:
     * - platform staff o el Generador dueño (`isAccessibleBy()`): ven TODOS
     *   los ítems con su detalle completo, sin cambios.
     * - un Gestor con >=1 ítem propio (nunca dueño): ve el detalle completo
     *   SOLO de sus propios ítems (el Gestor de su evaluación, D-S25;
     *   desde la spec 011 solo aplica a filas viejas sin destinatario); los
     *   ítems de OTROS Gestores se reducen a `id`/`item_sequence` (existencia
     *   sin identidad/cantidad/tratamiento), más un `other_items_count`
     *   agregado.
     */
    public function show(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->view($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de cargue.');

        return response()->json(['service_request' => $this->presentDetail($serviceRequest, $actor)]);
    }

    /**
     * Detalle de la solicitud tal como lo ve el actor -- `show()` y la
     * respuesta de `approve()`/`reject()` (spec 011).
     *
     * @return array<string, mixed>
     */
    private function presentDetail(WasteServiceRequest $serviceRequest, User $actor): array
    {
        $serviceRequest->load([
            'organization:id,legal_name',
            // Destinatario (2026-08-18): la contraparte comercial y, si es
            // distinto, el Gestor que trata.
            'counterpartyOrganization:id,legal_name',
            'gestorOrganization:id,legal_name',
            'branch:id,name',
            'serviceStatus',
            'cancellationReason',
            'measurementUnit',
            'requestedBy:id,username',
            'items.waste:id,name,code,organization_id',
            'items.wasteTreatmentApproval.organization:id,legal_name',
            'items.wasteTreatmentApproval.forwardedByOrganization:id,legal_name',
            'items.wasteTreatmentApproval.delegatedByOrganization:id,legal_name',
            'items.wasteTreatmentApproval.branchTreatment.treatment',
            'items.itemStatus',
            'items.measurementUnit',
            'items.physicalState',
            // Spec 011 (FR-024): quién decidió cada paso.
            'intermediaryDecidedByUser:id,username',
            'decidedByUser:id,username',
        ]);

        // Spec 011: antes de la máscara de la spec 006, que reescribe el Gestor.
        $decision = $this->decisionFields($serviceRequest);

        // Spec 012 (FR-018, D9): las recolecciones, solo para el Generador
        // dueño, calculadas ANTES de la máscara (que reescribe el Gestor y
        // cambiaría el flujo calculado de las filas sin `flow_type`).
        $collections = $this->isGeneratorView($serviceRequest, $actor) ? GeneratorCollectionsView::present($serviceRequest, $actor) : null;

        // Destinatario de la cabecera (2026-08-18): la contraparte comercial y
        // el Gestor detrás ven el detalle COMPLETO. Con un solo destinatario ya
        // no hay ítems de competidores que ocultar dentro de una solicitud --
        // la vista reducida de abajo solo sigue aplicando a las solicitudes
        // ANTERIORES al cambio, que sí podían mezclar varios Gestores.
        $isDestination = $actor->tenant_organization_id !== null && in_array(
            $actor->tenant_organization_id,
            [$serviceRequest->counterparty_organization_id, $serviceRequest->gestor_organization_id],
            true,
        );

        // Spec 006 (FR-013): el Generador dueño ve a su contraparte (el
        // Subgestor) como la organización de cada evaluación y como el Gestor
        // de la cabecera, nunca al Gestor que evaluó a través de ella.
        if (! $actor->isPlatformStaff() && $serviceRequest->organization_id === $actor->tenant_organization_id) {
            $this->maskEvaluatorsForGenerator($serviceRequest);
        } else {
            // Spec 008, revisión T031 (A1): los términos del Subgestor solo
            // para el Subgestor y EcoLink; el Gestor destino no los recibe.
            $presenter = new TreatmentApprovalPresenter;
            $serviceRequest->items->each(function (WasteServiceRequestItem $item) use ($presenter, $actor) {
                if ($item->wasteTreatmentApproval !== null) {
                    $presenter->presentFields($item->wasteTreatmentApproval, $actor);
                }
            });
        }

        $payload = [...$serviceRequest->toArray(), ...$decision];

        // Spec 012 (FR-007, FR-033): por ítem, si ya está programado (recorrido
        // o pantalla vieja), para no ofrecerlo de nuevo.
        $scheduledItemIds = TransportScheduleItem::query()
            ->whereIn('waste_service_request_item_id', $serviceRequest->items->pluck('id'))
            ->where('is_active', true)
            ->pluck('waste_service_request_item_id')
            ->flip();
        $payload['items'] = collect($payload['items'] ?? [])
            ->map(fn (array $item) => [...$item, 'is_scheduled' => $scheduledItemIds->has($item['id'])])
            ->all();
        $payload['items'] = $this->withOnSiteMarks($payload['items'], $serviceRequest);

        // Spec 025 (contracts §12, FR-016): estado de tratamiento por residuo
        // (pendiente, en proceso o tratado) y sus fechas; sin evidencias,
        // observaciones ni códigos de tratamiento. Clarification 15 (B3): el
        // alcance lo decide `gestorScopeFor()` (generador, su matriz,
        // Subgestor y staff, todos; un gestor, solo los suyos).
        $treatmentStatuses = ServiceRequestTreatmentStatus::forItems(
            $serviceRequest->items->pluck('id')->map(fn ($id) => (int) $id)->all(),
            ServiceRequestTreatmentStatus::gestorScopeFor($actor, $serviceRequest),
        );
        $payload['items'] = collect($payload['items'])
            ->map(fn (array $item) => [...$item, ...($treatmentStatuses[(int) $item['id']] ?? ['treatment_status' => null, 'treated_from' => null, 'treated_until' => null])])
            ->all();

        // Spec 028 (contracts §5, FR-019, FR-025): resumen de cantidades por
        // etapa (solo las que ve el actor) y las etapas que puede corregir.
        $itemsById = $serviceRequest->items->keyBy('id');
        $lotKinds = WasteQuantityAccess::lotKinds($serviceRequest->items->pluck('id')->map(fn ($id) => (int) $id)->all());
        $quantityAccess = WasteQuantityAccess::forItems($actor, $serviceRequest, $serviceRequest->items);
        $payload['items'] = collect($payload['items'])
            ->map(fn (array $item) => isset($itemsById[$item['id']])
                ? [
                    ...$item,
                    ...WasteQuantityController::itemQuantities($actor, $itemsById[$item['id']]->setRelation('serviceRequest', $serviceRequest), $quantityAccess[(int) $item['id']] ?? null),
                    // GROUPED | PER_WASTE | null: en un agrupado la web muestra la tratada en 0 hasta certificar.
                    'lot_kind' => $lotKinds[(int) $item['id']] ?? null,
                ]
                : $item)
            ->all();

        if ($this->isGeneratorView($serviceRequest, $actor)) {
            $payload = $this->generatorChainView($payload, $serviceRequest, $decision['requires_intermediary_approval']);
            $payload['collections'] = $collections;
        }

        if ($actor->isPlatformStaff() || $serviceRequest->isAccessibleBy($actor) || $isDestination) {
            return $payload;
        }

        $otherItemsCount = 0;

        // Filas viejas sin destinatario (D-S25): cada Gestor ve el detalle
        // SOLO de los ítems de su evaluación. Antes lo decidía
        // `WasteServiceRequestItem::isEvaluableBy()` (retirado con la decisión
        // por ítem, spec 011): sin destinatario solo quedaba esta condición.
        $payload['items'] = $serviceRequest->items
            ->map(function (WasteServiceRequestItem $item) use ($actor, &$otherItemsCount) {
                if ($item->wasteTreatmentApproval?->organization_id === $actor->tenant_organization_id) {
                    return $item->toArray();
                }

                $otherItemsCount++;

                return [
                    'id' => $item->id,
                    'item_sequence' => $item->item_sequence,
                ];
            })
            ->values()
            ->all();

        $payload['other_items_count'] = $otherItemsCount;

        return $payload;
    }

    /**
     * Spec 014 (US5, FR-036, contracts §3): "Incluido en sitio a solicitud
     * del Generador" (`added_on_site: {at, by: {name}}`) y el retiro antes de
     * Recogido (`withdrawn: {at, reason}`), o null. Las columnas crudas con
     * ids de usuario y de parada del transportador no se exponen.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function withOnSiteMarks(array $items, WasteServiceRequest $serviceRequest): array
    {
        $models = $serviceRequest->items->keyBy('id');
        $names = User::query()
            ->whereIn('id', $models->pluck('added_on_site_by')->filter()->unique()->all())
            ->with('person:id,full_name')
            ->get(['id', 'username', 'person_id'])
            ->mapWithKeys(fn (User $user) => [$user->id => $user->person?->full_name ?? $user->username]);

        return array_map(function (array $item) use ($models, $names) {
            $model = $models->get($item['id']);
            unset($item['added_on_site_at'], $item['added_on_site_by'], $item['added_on_site_stop_id'], $item['withdrawn_at'], $item['withdrawn_by'], $item['withdrawal_reason']);

            return [
                ...$item,
                'added_on_site' => $model?->added_on_site_at === null ? null : [
                    'at' => $model->added_on_site_at->toJSON(),
                    'by' => ['name' => $names->get($model->added_on_site_by)],
                ],
                'withdrawn' => $model?->withdrawn_at === null ? null : [
                    'at' => $model->withdrawn_at->toJSON(),
                    'reason' => $model->withdrawal_reason,
                ],
            ];
        }, $items);
    }

    /**
     * Spec 006 (FR-013, research R6): proyección para el Generador. La
     * organización de cada evaluación con intermediario pasa a ser el
     * intermediario, y el Gestor de la cabecera pasa a ser la contraparte
     * cuando son distintos. La base no cambia.
     */
    private function maskEvaluatorsForGenerator(WasteServiceRequest $serviceRequest): void
    {
        $counterparties = new CommercialCounterpartyService;

        // T029b A2: mismo recorte que en la pestaña Tratamientos (solo
        // `treatment {id, name}`, sin tratamiento de sede ni ids del Gestor).
        foreach ($serviceRequest->items as $item) {
            if ($item->wasteTreatmentApproval !== null) {
                $counterparties->maskApprovalForGenerator($item->wasteTreatmentApproval);
            }
        }

        if ($serviceRequest->counterparty_organization_id !== null
            && $serviceRequest->counterparty_organization_id !== $serviceRequest->gestor_organization_id) {
            $serviceRequest->setRelation('gestorOrganization', $serviceRequest->counterpartyOrganization);
        }

        $this->maskGestorIdForGenerator($serviceRequest);
    }

    /**
     * T029b M2: el `gestor_organization_id` de la cabecera pasa a ser el de
     * la contraparte cuando hay intermediario. Solo la respuesta; la base no
     * cambia.
     */
    private function maskGestorIdForGenerator(WasteServiceRequest $serviceRequest): void
    {
        if ($serviceRequest->counterparty_organization_id !== null
            && $serviceRequest->counterparty_organization_id !== $serviceRequest->gestor_organization_id) {
            $serviceRequest->setAttribute('gestor_organization_id', $serviceRequest->counterparty_organization_id);
        }
    }

    /**
     * Destinatarios posibles para una solicitud nueva -- alimenta el PASO 1 del
     * asistente (2026-08-18).
     *
     * Cruza las dos condiciones que hacen viable una solicitud: relación
     * comercial ACTIVA con el Generador, y al menos un residuo suyo en `APR`
     * cuya evaluación sea atribuible a esa contraparte.
     *
     * La segunda condición es deliberada: una contraparte con relación pero sin
     * residuos listos no aparece, para que el Generador no llegue a un paso 2
     * vacío sin saber por qué. Elegir el destinatario ANTES que los residuos es
     * lo que vuelve estructural la regla del destinatario único -- si se
     * eligieran primero los residuos, sería una validación al final que
     * obligaría a rehacer el trabajo.
     */
    public function counterparties(Request $request)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->viewAny($actor), 403, 'No tiene permiso para consultar solicitudes de servicio.');

        $organizationId = $actor->isPlatformStaff()
            ? $request->integer('organization_id')
            : $actor->tenant_organization_id;

        $generator = Organization::query()->find($organizationId);

        if ($generator === null) {
            return response()->json(['counterparties' => []]);
        }

        $service = new CommercialCounterpartyService;

        // Las evaluaciones vigentes de residuos APROBADOS del Generador,
        // agrupadas por la contraparte a la que se atribuyen.
        $approvals = WasteTreatmentApproval::query()
            ->where('is_active', true)
            ->whereHas('waste', fn ($query) => $query
                ->where('organization_id', $generator->id)
                ->where('status', Waste::STATUS_APPROVED))
            ->get();

        // Spec 008 (FR-007, R9): técnicamente completa, no solo la técnica del Gestor.
        $withReadyWastes = $approvals
            ->filter(fn (WasteTreatmentApproval $approval) => $approval->isTechnicallyComplete())
            ->groupBy(fn (WasteTreatmentApproval $approval) => $service->resolveForApproval($approval)['counterparty_organization_id']);

        $entries = $service->counterpartiesFor($generator)
            ->filter(fn (array $entry) => $withReadyWastes->has($entry['organization']->id));

        // Spec 011 (FR-015, R4): el destinatario con bloqueo de cartera sale
        // marcado, para que el asistente lo explique. Una sola consulta, como
        // en la solicitud de descargue (spec 009 FR-016a).
        $blockedIds = (new WasteEligibilityService)->carteraBlockedCounterpartyIds(
            $generator->id, $entries->map(fn (array $entry) => (int) $entry['organization']->id)->values()->all(),
        );

        $counterparties = $entries
            ->map(fn (array $entry) => [
                'id' => $entry['organization']->id,
                'legal_name' => $entry['organization']->legal_name,
                'tax_id' => $entry['organization']->tax_id,
                'role' => $entry['role'],
                'ready_wastes_count' => $withReadyWastes->get($entry['organization']->id)->count(),
                'cartera_blocked' => in_array((int) $entry['organization']->id, $blockedIds, true),
            ])
            ->values();

        return response()->json(['counterparties' => $counterparties]);
    }

    /**
     * Residuos que pueden entrar a una solicitud dirigida a ESTA contraparte --
     * alimenta el PASO 2 del asistente (2026-08-18).
     *
     * Dos filtros, ninguno negociable: el residuo debe estar `APR` (un único
     * dato visible, en vez de una regla invisible sobre los ejes de la
     * evaluación) y su evaluación debe ser ATRIBUIBLE a la contraparte elegida.
     *
     * La atribución se resuelve aquí y no en el cliente a propósito: es la
     * misma regla que aplica `store()` al validar, y duplicarla en el frontend
     * garantizaría que las dos se separen. De paso retira el N+1 de red que
     * hacía el asistente (una petición de evaluaciones POR RESIDUO).
     *
     * Spec 005 (FR-011, RN-056): con `branch_id` (la Sede Solicitante) se
     * omiten los residuos excluidos de esa sede. Es opcional para no romper
     * las llamadas hechas antes de elegir la sede (research R5); la sede debe
     * ser de la organización generadora.
     */
    public function eligibleWastes(Request $request)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->viewAny($actor), 403, 'No tiene permiso para consultar solicitudes de servicio.');

        $data = $request->validate([
            'counterparty_organization_id' => ['required', 'integer', 'exists:organizations,id'],
            'organization_id' => ['sometimes', 'integer', 'exists:organizations,id'],
            'branch_id' => ['sometimes', 'integer', 'exists:branches,id'],
        ]);

        $organizationId = $actor->isPlatformStaff()
            ? ($data['organization_id'] ?? 0)
            : $actor->tenant_organization_id;

        $branchId = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

        if ($branchId !== null) {
            $this->assertBranchBelongsToOrganization($branchId, $organizationId);
        }

        $counterpartyId = (int) $data['counterparty_organization_id'];

        // Spec 009 (R6): la regla vive en el servicio compartido con la
        // solicitud de descargue; mismo resultado que antes (spec 008 FR-007,
        // spec 005 FR-011).
        $approvals = (new WasteEligibilityService)->eligibleApprovals((int) $organizationId, $counterpartyId, $branchId);

        $hidesEvaluator = ! $actor->isPlatformStaff();

        $wastes = $approvals
            ->groupBy('waste_id')
            ->map(fn ($group) => [
                'waste' => [
                    'id' => $group->first()->waste->id,
                    'name' => $group->first()->waste->name,
                    'code' => $group->first()->waste->code,
                    'waste_category' => $group->first()->waste->wasteCategory
                        ? ['id' => $group->first()->waste->wasteCategory->id, 'name' => $group->first()->waste->wasteCategory->name]
                        : null,
                ],
                'approvals' => $group->map(fn (WasteTreatmentApproval $approval) => [
                    'id' => $approval->id,
                    // Spec 006, T029b M2: para el Generador, el id de su
                    // contraparte, no el del Gestor que está detrás.
                    'gestor_organization_id' => $hidesEvaluator
                        ? (int) ($approval->delegated_by_organization_id ?? $approval->forwarded_by_organization_id ?? $approval->organization_id)
                        : $approval->organization_id,
                    // Spec 006 (FR-013): al Generador se le nombra su
                    // contraparte (el Subgestor) y no el Gestor que evaluó a
                    // través de él, igual que el id de arriba (T029b M2): la
                    // regla de destinatario único se resuelve en el servidor.
                    'gestor_name' => ($hidesEvaluator
                        ? ($approval->delegatedByOrganization ?? $approval->forwardedByOrganization ?? $approval->organization)
                        : $approval->organization)?->legal_name,
                    'treatment_name' => $approval->branchTreatment?->treatment?->name,
                ])->values(),
            ])
            ->values();

        return response()->json(['wastes' => $wastes]);
    }

    /**
     * Crea la cabecera en `DRAFT` + ítems, en una única transacción. Cada
     * ítem valida (D-S06): (a) el `waste_id` pertenece a la organización
     * actora (anti-IDOR); (b) si trae `waste_treatment_approval_id`, esa
     * aprobación pertenece al MISMO residuo (anti-IDOR de aprobación ajena)
     * Y tiene AMBOS ejes aprobados (tratamiento viable); (c) cartera
     * (D-S04/D-S12): spec 011 (FR-014) la revisa UNA vez contra el
     * destinatario escogido, ya no por ítem contra el Gestor que evaluó.
     */
    public function store(Request $request)
    {
        $actor = $request->user();

        // Anti-role-smuggling (mismo criterio que WasteController::store()):
        // un tenant admin SIEMPRE crea en SU propia organización.
        $organizationId = $actor->isPlatformStaff()
            ? $request->integer('organization_id')
            : $actor->tenant_organization_id;

        abort_unless((new ServiceRequestPolicy)->create($actor, $organizationId), 403, 'No tiene permiso para crear solicitudes de servicio.');

        $rules = $this->headerValidationRules(organizationId: $organizationId);
        $rules = array_merge($rules, $this->itemValidationRules());

        if ($actor->isPlatformStaff()) {
            $rules['organization_id'] = ['required', 'integer', 'exists:organizations,id'];
        }

        $data = $request->validate($rules, $this->validationMessages());

        $this->assertOrganizationCanGenerateWaste($organizationId);

        if (! empty($data['branch_id'])) {
            $this->assertBranchBelongsToOrganization($data['branch_id'], $organizationId);
        }

        $items = $data['items'];
        $counterpartyOrganizationId = (int) $data['counterparty_organization_id'];
        unset($data['items'], $data['organization_id'], $data['counterparty_organization_id']);

        $this->assertActiveCommercialRelationship($organizationId, $counterpartyOrganizationId);

        // Spec 011 (FR-014/FR-015): cartera contra el destinatario escogido.
        if (($carteraErrors = $this->carteraErrors($organizationId, $counterpartyOrganizationId)) !== []) {
            throw ValidationException::withMessages($carteraErrors);
        }

        $resolvedItems = $this->resolveAndValidateItems($items, $organizationId);

        // Spec 005 (FR-012, RN-056): ningún ítem con un residuo excluido de la
        // Sede Solicitante. Junto al bucle anti-IDOR de D-S06, en una sola
        // consulta para todos los ítems.
        $this->assertWastesApplyToBranch(
            (int) $data['branch_id'],
            collect($resolvedItems)->map(fn (array $resolved) => $resolved['waste'])->all(),
        );

        // Un solo destinatario por solicitud: todos los ítems deben resolver a
        // la MISMA contraparte y al MISMO Gestor detrás. Sin esto se podrían
        // mezclar en un mismo documento residuos de Gestores que compiten entre
        // sí, y no habría un dueño único del siguiente paso.
        $gestorOrganizationId = $this->resolveSingleDestination($resolvedItems, $counterpartyOrganizationId);

        $draftStatusId = $this->defaultCatalogId(ServiceStatus::class, 'DRAFT', ['organization_id' => null]);
        $pendingItemStatusId = $this->defaultCatalogId(ServiceItemStatus::class, 'PENDING');

        $serviceRequest = DB::transaction(function () use ($data, $organizationId, $counterpartyOrganizationId, $gestorOrganizationId, $actor, $resolvedItems, $draftStatusId, $pendingItemStatusId) {
            $data['tenant_organization_id'] = $actor->tenant_organization_id;
            $data['organization_id'] = $organizationId;
            $data['counterparty_organization_id'] = $counterpartyOrganizationId;
            $data['gestor_organization_id'] = $gestorOrganizationId;
            $data['request_code'] = $this->generateRequestCode($organizationId);
            $data['requested_by'] ??= $actor->id;
            $data['is_active'] = true;

            // `service_status_id`/`created_by`/`updated_by` se retiran
            // deliberadamente del $fillable del modelo (ver su docblock) --
            // solo deben cambiar vía forceFill(), nunca mass-assignment.
            $serviceRequest = new WasteServiceRequest;
            $serviceRequest->fill($data);
            $serviceRequest->forceFill([
                'service_status_id' => $draftStatusId,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $serviceRequest->save();
            $createdItemIds = [];

            foreach ($resolvedItems as $index => $resolved) {
                /** @var Waste $waste */
                $waste = $resolved['waste'];
                /** @var WasteTreatmentApproval|null $approval */
                $approval = $resolved['approval'];
                $itemData = $resolved['data'];

                $createdItemIds[] = WasteServiceRequestItem::query()->create([
                    ...collect($itemData)->except(['waste_id', 'waste_treatment_approval_id'])->all(),
                    'tenant_organization_id' => $actor->tenant_organization_id,
                    'service_request_id' => $serviceRequest->id,
                    'item_sequence' => $index + 1,
                    'waste_id' => $waste->id,
                    'waste_treatment_approval_id' => $approval?->id,
                    'waste_name_snapshot' => $waste->name,
                    'waste_code_snapshot' => $waste->code,
                    'treatment_snapshot' => $approval?->branchTreatment?->treatment?->name,
                    'item_status_id' => $pendingItemStatusId,
                    'is_active' => true,
                ])->id;
            }

            // Spec 028 (FR-019, FR-021, Clarification 18): la inicial de cada residuo.
            WasteQuantityLedger::onServiceRequestSaved($createdItemIds, $actor);

            return $serviceRequest;
        });

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_CREATED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' creada.", $actor,
            [
                'service_request_id' => $serviceRequest->id,
                'organization_id' => $organizationId,
                'counterparty_organization_id' => $counterpartyOrganizationId,
                'gestor_organization_id' => $gestorOrganizationId,
            ],
        );

        // T033 (hallazgo 1): misma presentación con máscara que `show()`; antes
        // devolvía `gestorOrganization` real al Generador.
        return response()->json(['service_request' => $this->presentDetail($serviceRequest->fresh(), $actor)], 201);
    }

    /**
     * D-S15: editar SOLO mientras la solicitud esté en `DRAFT` -- fuera de
     * alcance de este método el sync de ítems (creación/eliminación de
     * líneas); solo campos de cabecera. Ver AVISO en el resumen de la tarea.
     */
    public function update(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->update($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de cargue.');

        if ($serviceRequest->serviceStatus?->code !== 'DRAFT') {
            throw ValidationException::withMessages([
                'service_status' => ['Solo se puede editar una solicitud en estado Borrador.'],
            ]);
        }

        $data = $request->validate($this->headerValidationRules(sometimes: true, organizationId: $serviceRequest->organization_id), $this->validationMessages());

        if (array_key_exists('branch_id', $data) && $data['branch_id'] !== null) {
            $this->assertBranchBelongsToOrganization($data['branch_id'], $serviceRequest->organization_id);

            // Spec 005 (FR-013, RN-056): al cambiar la Sede Solicitante, todos
            // los ítems guardados deben aplicar en la sede nueva. `update()`
            // solo edita la cabecera, así que el conjunto resultante son los
            // ítems ya guardados.
            if ((int) $data['branch_id'] !== (int) $serviceRequest->branch_id) {
                $this->assertWastesApplyToBranch((int) $data['branch_id'], $this->savedItemWastes($serviceRequest->items()->get()));
            }
        }

        $serviceRequest->fill($data);
        $serviceRequest->updated_by = $actor->id;
        $serviceRequest->save();

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_UPDATED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' modificada.", $actor,
            ['service_request_id' => $serviceRequest->id, 'organization_id' => $serviceRequest->organization_id],
        );

        // T033 (hallazgo 1): misma presentación con máscara que `show()`.
        return response()->json(['service_request' => $this->presentDetail($serviceRequest->fresh(), $actor)]);
    }

    /**
     * DRAFT -> SUBMITTED -> UNDER_REVIEW (D-S13: la segunda transición es
     * AUTOMÁTICA, sin actor propio -- se aplica en el mismo request
     * inmediatamente después de SUBMITTED, no hay un paso intermedio de
     * espera modelado en este lote). Exige (D-S06/D-S07): al menos un ítem,
     * y que TODOS los ítems tengan `waste_treatment_approval_id`,
     * `estimated_quantity` y `measurement_unit_id` completos (ya no
     * nullable a partir de este punto).
     */
    public function submit(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->update($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de cargue.');

        // T033 (hallazgo 4): estado y revalidación sobre la fila bloqueada --
        // dos envíos simultáneos no pueden pasar ambos por DRAFT.
        $serviceRequest = DB::transaction(function () use ($serviceRequest, $actor) {
            $locked = $this->lockForWrite($serviceRequest);

            if ($locked->serviceStatus?->code !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'service_status' => ['Solo se puede enviar una solicitud en estado Borrador.'],
                ]);
            }

            $items = $locked->items()->orderBy('item_sequence')->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['La solicitud debe tener al menos un ítem para poder enviarse.'],
                ]);
            }

            $errors = $this->submitErrors($locked, $items);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            ServiceRequestApprovalService::transitionHeader($locked, $actor, 'SUBMITTED');
            ServiceRequestApprovalService::transitionHeader($locked->fresh(), $actor, 'UNDER_REVIEW');

            // Spec 012 (FR-014, research R2): el flujo queda fijado al enviar y
            // decide quién programa; no cambia aunque luego cambie una evaluación.
            $locked->forceFill(['flow_type' => $locked->computeFlowType()])->save();

            return $locked->fresh();
        });

        // Aviso al DESTINATARIO (2026-08-19). Va DESPUES de las transiciones a
        // proposito: si alguna falla, no se avisa de algo que no ocurrio.
        // Se notifica a la CONTRAPARTE, no al Gestor detras: es con quien el
        // Generador tiene la relacion comercial y quien gestiona la solicitud.
        if ($serviceRequest->counterparty_organization_id !== null) {
            OrganizationNotifier::notify(
                $serviceRequest->counterparty_organization_id,
                'service_requests.evaluate',
                new ServiceRequestSubmittedNotification(
                    $serviceRequest,
                    $serviceRequest->organization?->legal_name ?? 'Un Generador',
                    $serviceRequest->items()->count(),
                ),
            );
        }

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_SUBMITTED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' enviada.", $actor,
            ['service_request_id' => $serviceRequest->id, 'organization_id' => $serviceRequest->organization_id],
        );

        return response()->json(['service_request' => $this->presentDetail($serviceRequest->fresh(), $actor)]);
    }

    /**
     * T033 (hallazgo 4): relee la solicitud con `lockForUpdate()` dentro de la
     * transacción en curso, para decidir sobre el estado vigente (mismo patrón
     * que `ServiceRequestDecisionService`).
     */
    private function lockForWrite(WasteServiceRequest $serviceRequest): WasteServiceRequest
    {
        return WasteServiceRequest::query()->whereKey($serviceRequest->id)->lockForUpdate()->firstOrFail()->load('serviceStatus');
    }

    /**
     * Transición a `CANCELLED` (D-S25: GENERATOR tiene control total,
     * alcanzable desde cualquier estado no-final). Exige `cancellation_reason_id`
     * (RN-SOL-009); si el motivo es `is_other=true`, exige además
     * `cancellation_details`.
     */
    /**
     * POST .../reopen -- Rechazada -> Borrador (D-S23, 2026-08-19).
     *
     * La transicion estaba SEMBRADA en `ServiceRequestWorkflowSeeder` desde el
     * lote original, pero sin ningun endpoint que la disparara: una solicitud
     * rechazada era un punto final, y el correo de rechazo le promete al
     * Generador que puede corregir y reenviar.
     *
     * Spec 011 (FR-009): la decisión es sobre la solicitud completa, así que
     * TODOS los ítems vuelven a `PENDING` y se limpian las columnas de
     * decisión (`intermediary_decided_*`, `decided_*`, `rejection_reason`).
     * Reemplaza el supuesto anterior de conservar los ítems ya aceptados. La
     * trazabilidad del rechazo queda en `workflow_logs` y en `security_logs`.
     */
    public function reopen(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->reopen($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de cargue.');

        $pendingItemStatusId = $this->defaultCatalogId(ServiceItemStatus::class, 'PENDING');

        DB::transaction(function () use ($serviceRequest, $actor, $pendingItemStatusId) {
            // T033 (hallazgo 4): el estado se relee sobre la fila bloqueada.
            $serviceRequest = $this->lockForWrite($serviceRequest);

            if ($serviceRequest->serviceStatus?->code !== 'REJECTED') {
                throw ValidationException::withMessages([
                    'service_status' => ['Solo se puede reabrir una solicitud Rechazada.'],
                ]);
            }

            ServiceRequestApprovalService::transitionHeader($serviceRequest, $actor, 'DRAFT');

            // Spec 011 (FR-009): al reabrir se pierden las decisiones
            // anteriores, también la aprobación del Subgestor; al reenviarla
            // empieza por el primer paso. El historial queda en `workflow_logs`.
            $serviceRequest->forceFill([
                'intermediary_decided_by' => null,
                'intermediary_decided_at' => null,
                'decided_by' => null,
                'decided_at' => null,
                'rejection_reason' => null,
                // Spec 012 (FR-014): el siguiente envío vuelve a fijar el flujo.
                'flow_type' => null,
                'updated_by' => $actor->id,
            ])->save();

            $serviceRequest->items()->update(['item_status_id' => $pendingItemStatusId]);
        });

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_REOPENED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' reabierta para corrección.", $actor,
            ['service_request_id' => $serviceRequest->id],
        );

        return response()->json(['service_request' => $this->presentDetail($serviceRequest->fresh(), $actor)]);
    }

    public function cancel(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->cancel($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de cargue.');

        $data = $request->validate([
            'cancellation_reason_id' => [
                'required', 'integer',
                Rule::exists('cancellation_reasons', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
            'cancellation_details' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $reason = CancellationReason::query()->findOrFail($data['cancellation_reason_id']);

        if ($reason->is_other && blank($data['cancellation_details'] ?? null)) {
            throw ValidationException::withMessages([
                'cancellation_details' => ['Debe indicar el detalle cuando el motivo de cancelación es "Otra razón".'],
            ]);
        }

        // T033 (hallazgo 4): transición y datos de la cancelación sobre la fila
        // bloqueada; si otra petición ya la dejó en un estado final, 422.
        // Revisión de seguridad 2026-11-09, segunda pasada (BAJO 2): un
        // deadlock o un fallo de serialización contra un recorrido es 409,
        // igual que en `CollectionRouteController`: la transacción ya se
        // revirtió y basta con reintentar.
        try {
            $notices = $this->cancelInTransaction($serviceRequest, $actor, $reason, $data);
        } catch (QueryException|DeadlockException $exception) {
            // `DeadlockException` ya es, por definición, un error de concurrencia
            // (Laravel la lanza en transacciones anidadas, con código 0).
            if (! $exception instanceof DeadlockException && ! $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            return response()->json(['message' => 'Otra operación modificó la solicitud o sus recorridos al mismo tiempo. Recárguela e intente de nuevo.'], 409);
        }

        // Spec 012 (R13): aviso a Logística de quien programa, después del commit.
        foreach ($notices as $notice) {
            OrganizationNotifier::notify($notice['organization_id'], 'transport_schedules.update', new CollectionRemovedByGeneratorNotification($notice['details']));
        }

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_CANCELLED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' cancelada: {$reason->name}.", $actor,
            ['service_request_id' => $serviceRequest->id, 'organization_id' => $serviceRequest->organization_id],
        );

        return response()->json(['service_request' => $this->presentDetail($serviceRequest->fresh(), $actor)]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{organization_id: int, details: array<string, mixed>}>
     */
    private function cancelInTransaction(WasteServiceRequest $serviceRequest, User $actor, CancellationReason $reason, array $data): array
    {
        return DB::transaction(function () use ($serviceRequest, $actor, $reason, $data) {
            $locked = $this->lockForWrite($serviceRequest);

            if ($locked->serviceStatus?->is_terminal_status) {
                throw ValidationException::withMessages([
                    'service_status' => ['La solicitud cambió de estado mientras se procesaba esta acción y ya no se puede cancelar. Recárguela.'],
                ]);
            }

            ServiceRequestApprovalService::transitionHeader($locked, $actor, 'CANCELLED');

            $locked->forceFill([
                'cancellation_reason_id' => $reason->id,
                'cancellation_details' => $data['cancellation_details'] ?? null,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'updated_by' => $actor->id,
            ])->save();

            // Spec 012 (edge case, T055): si ya estaba en recorridos, sus
            // recolecciones se quitan (o se cancelan si van En ruta).
            return CollectionRouteLifecycle::removeCancelledServiceRequest($locked, $actor);
        });
    }

    /**
     * POST .../{serviceRequest}/approve -- spec 011 (FR-001, FR-003/FR-004):
     * aprueba el paso ACTUAL de la solicitud completa. En la cadena, el primer
     * paso (Subgestor) la deja `INTERMEDIARY_APPROVED`; el último, `APPROVED`
     * con todos los ítems aceptados. Lo decide
     * `ServiceRequestDecisionService` sobre la fila bloqueada: 403 si el paso
     * es de otra organización, 409 si `expected_status` no coincide (FR-010),
     * 422 si no hay paso pendiente o un vínculo dejó de estar activo (FR-019).
     */
    public function approve(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->participatesInDecision($actor, $serviceRequest), 403, 'No tiene permiso para decidir esta solicitud.');

        $data = $request->validate([
            'expected_status' => ['sometimes', 'nullable', 'string', 'max:40'],
        ]);

        $result = ServiceRequestDecisionService::approve($serviceRequest, $actor, $data['expected_status'] ?? null);

        $this->logDecision($request, $actor, $result);

        return response()->json(['service_request' => $this->presentDetail($result['service_request'], $actor)]);
    }

    /**
     * POST .../{serviceRequest}/reject -- spec 011 (FR-002, FR-006): rechaza
     * la solicitud completa en cualquier paso, con motivo obligatorio. Mismos
     * 403/409/422 de estado que `approve()`, sin la revisión de vínculos.
     */
    public function reject(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->participatesInDecision($actor, $serviceRequest), 403, 'No tiene permiso para decidir esta solicitud.');

        $data = $request->validate([
            'expected_status' => ['sometimes', 'nullable', 'string', 'max:40'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $result = ServiceRequestDecisionService::reject($serviceRequest, $actor, $data['reason'], $data['expected_status'] ?? null);

        $this->logDecision($request, $actor, $result, $data['reason']);

        return response()->json(['service_request' => $this->presentDetail($result['service_request'], $actor)]);
    }

    /**
     * Spec 011 (FR-008): auditoría de cada decisión con el paso y la
     * organización POR LA QUE se decidió (leída de la fila bloqueada) y,
     * aparte, el tenant del actor -- distintos cuando decide el personal de
     * EcoLink (mismo criterio que la solicitud de descargue, spec 009 N3).
     *
     * @param  array{service_request: WasteServiceRequest, from: string, to: string, decider_organization_id: int|null}  $result
     */
    private function logDecision(Request $request, User $actor, array $result, ?string $reason = null): void
    {
        $serviceRequest = $result['service_request'];

        [$eventType, $description] = match ($result['to']) {
            'INTERMEDIARY_APPROVED' => ['SERVICE_REQUEST_INTERMEDIARY_APPROVED', "Solicitud de cargue '{$serviceRequest->request_code}' aprobada por el Subgestor; pendiente de la aprobación final del Gestor."],
            'APPROVED' => ['SERVICE_REQUEST_APPROVED', "Solicitud de cargue '{$serviceRequest->request_code}' aprobada."],
            default => ['SERVICE_REQUEST_REJECTED', "Solicitud de cargue '{$serviceRequest->request_code}' rechazada."],
        };

        $this->logSecurityEvent($request, $eventType, 'SUCCESS', $description, $actor, array_filter([
            'service_request_id' => $serviceRequest->id,
            'from' => $result['from'],
            'to' => $result['to'],
            'decider_organization_id' => $result['decider_organization_id'],
            'actor_tenant_organization_id' => $actor->tenant_organization_id,
            'rejection_reason' => $reason,
        ], fn ($value) => $value !== null));
    }

    /**
     * @return array<int, array{waste: Waste, approval: WasteTreatmentApproval|null, data: array}>
     */
    private function resolveAndValidateItems(array $items, int $organizationId): array
    {
        $resolved = [];
        $errors = [];

        foreach ($items as $index => $itemData) {
            $waste = Waste::query()->find($itemData['waste_id']);

            if (! $waste || (int) $waste->organization_id !== $organizationId) {
                throw ValidationException::withMessages([
                    "items.{$index}.waste_id" => ['El residuo indicado no pertenece a su organización.'],
                ]);
            }

            $approval = null;

            if (! empty($itemData['waste_treatment_approval_id'])) {
                $approval = WasteTreatmentApproval::query()->find($itemData['waste_treatment_approval_id']);

                if (! $approval || (int) $approval->waste_id !== (int) $waste->id) {
                    throw ValidationException::withMessages([
                        "items.{$index}.waste_treatment_approval_id" => ['La aprobación de tratamiento indicada no corresponde a este residuo.'],
                    ]);
                }

                $errors = array_merge_recursive($errors, $this->approvalEligibilityErrors($index, $waste, $approval));
            }

            $resolved[$index] = ['waste' => $waste, 'approval' => $approval, 'data' => $itemData];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $resolved;
    }

    /**
     * Spec 011 (research R5): regla por ítem compartida por `store()` y
     * `submit()` -- antes solo `store()` la aplicaba completa.
     *
     * Hallazgo Baja (especialista-seguridad, 2026-07-19): alineado con
     * `Waste::hasViableTreatment()`, que exige `is_active=true` además del eje
     * técnico APPROVED. El eje COMERCIAL dejó de exigirse (2026-08-14): lo que
     * habilita una solicitud es que el RESIDUO esté APROBADO. `RESTRICTED`
     * retirado (2026-08-18). Spec 008 (FR-007, R9): con Subgestor, también su
     * aprobación técnica.
     *
     * @return array<string, list<string>>
     */
    private function approvalEligibilityErrors(int $index, Waste $waste, WasteTreatmentApproval $approval, string $prefix = ''): array
    {
        $errors = [];
        $approvalKey = "items.{$index}.waste_treatment_approval_id";

        if ($approval->technical_status !== 'APPROVED') {
            $errors[$approvalKey][] = $prefix.'La aprobación de tratamiento indicada no tiene el eje técnico aprobado.';
        } elseif (! $approval->is_active) {
            $errors[$approvalKey][] = $prefix.'La aprobación de tratamiento indicada no está vigente.';
        } elseif (! $approval->isTechnicallyComplete()) {
            $errors[$approvalKey][] = $prefix.'La evaluación indicada no tiene todas sus aprobaciones técnicas.';
        }

        if ($waste->status !== Waste::STATUS_APPROVED) {
            $errors["items.{$index}.waste_id"][] = $prefix.'Solo se pueden solicitar servicios para residuos en estado Aprobado.';
        }

        return $errors;
    }

    /**
     * Spec 011 (FR-016/FR-017, research R5): revalidación completa al enviar,
     * sobre lo guardado, en un solo 422. Las condiciones pudieron cambiar
     * desde que se guardó el Borrador. Cada error de un ítem nombra el residuo.
     *
     * @param  Collection<int, WasteServiceRequestItem>  $items  ordenados por `item_sequence`
     * @return array<string, list<string>>
     */
    private function submitErrors(WasteServiceRequest $serviceRequest, Collection $items): array
    {
        $errors = [];
        $generatorId = (int) $serviceRequest->organization_id;

        // Vínculos (Generador <-> destinatario y, en la cadena, Subgestor <->
        // Gestor) y cartera contra el destinatario. Las filas viejas sin
        // destinatario no tienen con quién revisarlos.
        if ($serviceRequest->counterparty_organization_id !== null) {
            if (! ServiceRequestDecisionService::generatorLinkIsActive($serviceRequest)) {
                $errors['counterparty_organization_id'][] = 'Ya no tiene una relación comercial activa con el destinatario de la solicitud.';
            }

            if ($serviceRequest->requiresIntermediaryApproval() && ! ServiceRequestDecisionService::chainLinkIsActive($serviceRequest)) {
                $errors['relationship'][] = 'El vínculo entre el Subgestor y el Gestor que trata los residuos ya no está activo.';
            }

            $errors = array_merge_recursive($errors, $this->carteraErrors($generatorId, (int) $serviceRequest->counterparty_organization_id));
        }

        // La sede de origen sigue siendo del Generador.
        $branch = Branch::query()->find($serviceRequest->branch_id);

        // T035 (hallazgo 4): también activa.
        if ($branch === null || (int) $branch->organization_id !== $generatorId || ! $branch->is_active) {
            $errors['branch_id'][] = 'La sede de origen ya no es una sede activa de su organización.';
        }

        // La fecha deseada, si se indicó, no está en el pasado (en la zona de
        // la organización del Generador).
        if ($serviceRequest->requested_collection_date !== null
            && $serviceRequest->requested_collection_date->toDateString() < $this->todayFor($generatorId)) {
            $errors['requested_collection_date'][] = 'La fecha deseada de recolección ya pasó. Actualícela o déjela vacía antes de enviar la solicitud.';
        }

        $items->loadMissing(['waste', 'wasteTreatmentApproval', 'measurementUnit']);
        $service = new CommercialCounterpartyService;

        foreach ($items->values() as $index => $item) {
            $prefix = '«'.($item->waste?->name ?? $item->waste_name_snapshot).'»: ';
            $approval = $item->wasteTreatmentApproval;

            if ($item->waste === null) {
                $errors["items.{$index}.waste_id"][] = $prefix.'El residuo ya no existe.';
            }

            if ($approval === null) {
                $errors["items.{$index}.waste_treatment_approval_id"][] = $prefix.'Debe asignar una aprobación de tratamiento vigente a este ítem antes de enviar la solicitud.';
            } elseif ($item->waste !== null) {
                $errors = array_merge_recursive($errors, $this->approvalEligibilityErrors($index, $item->waste, $approval, $prefix));

                // Atribuible al MISMO destinatario y al MISMO Gestor de la
                // cabecera (regla del destinatario único).
                if ($serviceRequest->counterparty_organization_id !== null) {
                    $destination = $service->resolveForApproval($approval);

                    if ($destination['counterparty_organization_id'] !== (int) $serviceRequest->counterparty_organization_id
                        || $destination['gestor_organization_id'] !== (int) $serviceRequest->gestor_organization_id) {
                        $errors["items.{$index}.waste_id"][] = $prefix.'El tratamiento de este residuo no corresponde al destinatario de la solicitud.';
                    }
                }
            }

            if ($item->estimated_quantity === null) {
                $errors["items.{$index}.estimated_quantity"][] = $prefix.'La cantidad estimada es obligatoria antes de enviar la solicitud.';
            } elseif ((float) $item->estimated_quantity <= 0) {
                $errors["items.{$index}.estimated_quantity"][] = $prefix.'La cantidad estimada debe ser mayor que cero.';
            }

            if ($item->measurement_unit_id === null) {
                $errors["items.{$index}.measurement_unit_id"][] = $prefix.'La unidad de medida es obligatoria antes de enviar la solicitud.';
            } elseif ($item->measurementUnit === null || ! $item->measurementUnit->is_active) {
                $errors["items.{$index}.measurement_unit_id"][] = $prefix.'La unidad de medida ya no está disponible. Edite el ítem antes de enviar la solicitud.';
            }
        }

        // Spec 005 (FR-012 "al enviar", RN-056): un residuo pudo excluirse de
        // la sede después de guardar el borrador.
        return array_merge_recursive($errors, $this->branchExclusionErrors((int) $serviceRequest->branch_id, $this->savedItemWastes($items)));
    }

    /** Spec 011 (FR-016, R5): "hoy" en la zona de la organización del Generador. */
    private function todayFor(int $organizationId): string
    {
        $timezone = Organization::query()->whereKey($organizationId)->value('timezone') ?: Organization::DEFAULT_TIMEZONE;

        return now($timezone)->toDateString();
    }

    /**
     * El destinatario tiene que ser alguien con quien el Generador YA tiene
     * relación comercial activa -- Gestor o Subgestor, cualquiera de las dos
     * tablas. Sin esto se podría dirigir una solicitud a una organización con
     * la que nunca se pactó nada.
     */
    private function assertActiveCommercialRelationship(int $generatorOrganizationId, int $counterpartyOrganizationId): void
    {
        $generator = Organization::query()->find($generatorOrganizationId);

        $isCounterparty = $generator !== null && (new CommercialCounterpartyService)
            ->counterpartiesFor($generator)
            ->contains(fn (array $entry) => (int) $entry['organization']->id === $counterpartyOrganizationId);

        if (! $isCounterparty) {
            throw ValidationException::withMessages([
                'counterparty_organization_id' => ['No tiene una relación comercial activa con esa organización.'],
            ]);
        }
    }

    /**
     * Comprueba que TODOS los ítems resuelvan al mismo destinatario que se
     * pidió, y devuelve el Gestor que queda detrás.
     *
     * La atribución de cada evaluación la decide
     * `CommercialCounterpartyService::resolveForApproval()`: si hubo
     * intermediario, gana el intermediario. Así, un residuo evaluado a través
     * de un Subgestor solo se le puede solicitar a ese Subgestor.
     *
     * Se exige un único Gestor además de una única contraparte: un Subgestor
     * puede tener varios Gestores detrás, y mezclarlos dejaría la solicitud sin
     * un responsable único del tratamiento.
     *
     * @param  array<int, array{waste: Waste, approval: WasteTreatmentApproval|null, data: array}>  $resolvedItems
     */
    private function resolveSingleDestination(array $resolvedItems, int $counterpartyOrganizationId): int
    {
        $service = new CommercialCounterpartyService;
        $gestorOrganizationId = null;

        foreach ($resolvedItems as $index => $resolved) {
            /** @var WasteTreatmentApproval|null $approval */
            $approval = $resolved['approval'];

            if ($approval === null) {
                throw ValidationException::withMessages([
                    "items.{$index}.waste_treatment_approval_id" => ['Cada residuo debe traer la evaluación de tratamiento con la que entra a la solicitud.'],
                ]);
            }

            $destination = $service->resolveForApproval($approval);

            if ($destination['counterparty_organization_id'] !== $counterpartyOrganizationId) {
                throw ValidationException::withMessages([
                    "items.{$index}.waste_id" => ['El tratamiento de este residuo no corresponde al destinatario elegido para la solicitud.'],
                ]);
            }

            if ($gestorOrganizationId !== null && $gestorOrganizationId !== $destination['gestor_organization_id']) {
                throw ValidationException::withMessages([
                    "items.{$index}.waste_id" => ['No se pueden mezclar en una misma solicitud residuos que trata más de un Gestor.'],
                ]);
            }

            $gestorOrganizationId = $destination['gestor_organization_id'];
        }

        if ($gestorOrganizationId === null) {
            throw ValidationException::withMessages([
                'items' => ['La solicitud debe tener al menos un residuo.'],
            ]);
        }

        return $gestorOrganizationId;
    }

    /**
     * Spec 011 (FR-014, research R4): el bloqueo de cartera se revisa contra
     * el DESTINATARIO escogido (Subgestor o Gestor), como en la solicitud de
     * descargue -- ya no contra el Gestor que evaluó cada residuo (D-S04/D-S12
     * se conserva en la regla: una fila `organization_cartera_statuses` activa
     * cuyo estado bloquea nuevas solicitudes).
     *
     * @return array<string, list<string>>
     */
    private function carteraErrors(int $generatorOrganizationId, int $counterpartyOrganizationId): array
    {
        if (! (new WasteEligibilityService)->carteraBlocks($generatorOrganizationId, $counterpartyOrganizationId)) {
            return [];
        }

        return ['counterparty_organization_id' => ['No es posible crear ni enviar solicitudes a este destinatario: el estado de cartera actual las bloquea.']];
    }

    private function assertOrganizationCanGenerateWaste(?int $organizationId): void
    {
        $organization = Organization::query()->find($organizationId);

        if (! $organization || ! $organization->hasCapability('can_generate_waste')) {
            throw ValidationException::withMessages([
                'organization_id' => ['Solo organizaciones Generador pueden crear solicitudes de servicio.'],
            ]);
        }
    }

    /**
     * Spec 005 (FR-012/FR-013, RN-056, D-S06): 422 si algún residuo está
     * excluido de la sede.
     *
     * @param  array<int, Waste>  $wastesByIndex  índice del ítem => residuo
     */
    private function assertWastesApplyToBranch(int $branchId, array $wastesByIndex): void
    {
        $errors = $this->branchExclusionErrors($branchId, $wastesByIndex);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Spec 009 (R6): la consulta vive en `WasteEligibilityService`, compartida
     * con la solicitud de descargue; mismos mensajes que antes.
     *
     * @param  array<int, Waste>  $wastesByIndex  índice del ítem => residuo
     * @return array<string, list<string>>
     */
    private function branchExclusionErrors(int $branchId, array $wastesByIndex): array
    {
        return (new WasteEligibilityService)->branchExclusionErrors($branchId, $wastesByIndex);
    }

    /**
     * Residuos de los ítems guardados, con el mismo índice que usa `submit()`
     * para sus errores. Si el residuo ya no existe se usa el snapshot del
     * ítem para el nombre.
     *
     * @param  Collection<int, WasteServiceRequestItem>  $items
     * @return array<int, Waste>
     */
    private function savedItemWastes(Collection $items): array
    {
        $items->loadMissing('waste:id,name');

        return $items->values()
            ->map(fn (WasteServiceRequestItem $item) => $item->waste
                ?? (new Waste)->forceFill(['id' => $item->waste_id, 'name' => $item->waste_name_snapshot]))
            ->all();
    }

    /**
     * La sede debe ser de la organización de la solicitud (RN-056). Mismo
     * criterio que `VehicleController::assertBranchBelongsToOrganization()`.
     */
    private function assertBranchBelongsToOrganization(int $branchId, ?int $organizationId): void
    {
        $branch = Branch::withTrashed()->find($branchId);

        if ($branch && (int) $branch->organization_id !== (int) $organizationId) {
            throw ValidationException::withMessages([
                'branch_id' => ['La sede indicada no pertenece a la organización de la solicitud.'],
            ]);
        }
    }

    /**
     * `waste_service_requests.request_code` es NOT NULL UNIQUE sin
     * mecanismo de generación confirmado por ninguna spec fuente (D-S) --
     * se genera server-side con un sufijo aleatorio y se reintenta ante una
     * colisión improbable, mismo criterio de "nunca aceptar del cliente" que
     * el resto de columnas server-derivadas del proyecto. Señalado como
     * decisión de diseño no especificada en el resumen de la tarea.
     */
    private function generateRequestCode(int $organizationId): string
    {
        do {
            $code = sprintf('SR-%d-%s', $organizationId, Str::upper(Str::random(8)));
        } while (WasteServiceRequest::withTrashed()->where('request_code', $code)->exists());

        return $code;
    }

    /**
     * @param  class-string<Model>  $modelClass
     */
    private function defaultCatalogId(string $modelClass, string $code, array $extraWhere = []): int
    {
        $query = $modelClass::query()->where('code', $code);

        foreach ($extraWhere as $column => $value) {
            $query->where($column, $value);
        }

        $id = $query->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo {$modelClass} sin el valor '{$code}' sembrado.");
        }

        return $id;
    }

    private function headerValidationRules(bool $sometimes = false, ?int $organizationId = null): array
    {
        $required = $sometimes ? 'sometimes' : 'required';

        return [
            'branch_id' => [$required, 'integer', 'exists:branches,id'],
            // Destinatario único (2026-08-18). OBLIGATORIO al crear pese a ser
            // nullable en base de datos -- la columna admite `null` solo por
            // las filas anteriores al cambio, no como opción válida.
            // `update()` NO lo acepta (pasa `$sometimes`): cambiar el
            // destinatario de una solicitud ya creada invalidaría sus ítems,
            // que están atados a las evaluaciones de ESA contraparte.
            'counterparty_organization_id' => $sometimes
                ? ['sometimes', 'prohibited']
                : ['required', 'integer', 'exists:organizations,id'],
            // Spec 011 (FR-016/FR-018): la fecha deseada no puede estar en el
            // pasado, en la zona de la organización del Generador.
            'requested_collection_date' => ['sometimes', 'nullable', 'date', 'after_or_equal:'.$this->todayFor((int) $organizationId)],
            'estimated_ready_date' => ['sometimes', 'nullable', 'date'],
            'scheduled_collection_date' => ['sometimes', 'nullable', 'date'],
            'estimated_total_weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'estimated_total_volume' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'measurement_unit_id' => ['sometimes', 'nullable', 'integer', 'exists:measurement_units,id'],
            'packaging_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'requires_lift_platform' => ['sometimes', 'boolean'],
            'requires_audit' => ['sometimes', 'boolean'],
            'requires_photo_record' => ['sometimes', 'boolean'],
            'requires_container_return' => ['sometimes', 'boolean'],
            // Spec 011 (FR-029): servicio exclusivo; solo en Borrador (`update()`
            // exige DRAFT), y queda fijo al enviar.
            'is_exclusive_service' => ['sometimes', 'boolean'],
            'estimated_height' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'estimated_width' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'estimated_length' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'observations' => ['sometimes', 'nullable', 'string'],
            'request_source' => ['sometimes', 'string', 'max:30'],
            'priority' => ['sometimes', 'string', 'max:20'],
            'requested_by' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validationMessages(): array
    {
        return [
            'requested_collection_date.after_or_equal' => 'La fecha deseada de recolección no puede estar en el pasado.',
            'items.*.estimated_quantity.gt' => 'La cantidad estimada debe ser mayor que cero.',
        ];
    }

    private function itemValidationRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.waste_id' => ['required', 'integer', 'exists:wastes,id'],
            'items.*.waste_treatment_approval_id' => ['sometimes', 'nullable', 'integer', 'exists:waste_treatment_approvals,id'],
            // Spec 011 (FR-018): mayor que cero.
            'items.*.estimated_quantity' => ['sometimes', 'nullable', 'numeric', 'gt:0'],
            'items.*.actual_quantity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.estimated_weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.actual_weight' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.measurement_unit_id' => ['sometimes', 'nullable', 'integer', 'exists:measurement_units,id'],
            'items.*.packaging_type' => ['sometimes', 'nullable', 'string', 'max:100'],
            'items.*.physical_state_id' => ['sometimes', 'nullable', 'integer', 'exists:physical_states,id'],
            'items.*.is_stackable' => ['sometimes', 'boolean'],
            'items.*.requires_forklift' => ['sometimes', 'boolean'],
            'items.*.requires_isolation' => ['sometimes', 'boolean'],
            'items.*.height' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.width' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.length' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.calculated_volume' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.observations' => ['sometimes', 'nullable', 'string'],
            'items.*.metadata' => ['sometimes', 'nullable', 'array'],
        ];
    }
}
