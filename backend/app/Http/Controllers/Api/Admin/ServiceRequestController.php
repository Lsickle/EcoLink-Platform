<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\CancellationReason;
use App\Models\Organization;
use App\Models\OrganizationCarteraStatus;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Notifications\ServiceRequestSubmittedNotification;
use App\Policies\ServiceRequestPolicy;
use App\Services\CommercialCounterpartyService;
use App\Services\TreatmentApprovalPresenter;
use App\Services\OrganizationNotifier;
use App\Services\ServiceRequestApprovalService;
use Illuminate\Database\Eloquent\Collection;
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
    use LogsSecurityEvents;

    /**
     * Un Generador ve SUS solicitudes (`organization_id` propio); un Gestor
     * ve las solicitudes donde tiene AL MENOS UN ítem asignado (join sobre
     * `waste_service_request_items.waste_treatment_approval.organization_id`);
     * platform staff ve todas (filtro `organization_id` opcional, mismo
     * patrón ya usado en `PreapprovedWasteController::index()`). Una misma
     * organización con doble capacidad (Generador Y Gestor) ve la UNIÓN de
     * ambos criterios.
     */
    public function index(Request $request)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->viewAny($actor), 403, 'No tiene permiso para consultar solicitudes de servicio.');

        $organizationId = $request->input('organization_id');
        $search = $request->input('search');
        $statusCode = $request->input('status');

        $serviceRequests = WasteServiceRequest::query()
            ->when($actor->isPlatformStaff(), fn ($query) => $query->when($organizationId, fn ($query) => $query->where('organization_id', $organizationId)))
            ->when(! $actor->isPlatformStaff(), function ($query) use ($actor) {
                $query->where(function ($query) use ($actor) {
                    $query->where('organization_id', $actor->tenant_organization_id)
                        // Destinatario de la cabecera (2026-08-18): la
                        // contraparte comercial y el Gestor detrás ven la
                        // solicitud. El join contra los ítems sigue solo por
                        // las solicitudes ANTERIORES al destinatario único, que
                        // no tienen estas columnas.
                        ->orWhere('counterparty_organization_id', $actor->tenant_organization_id)
                        ->orWhere('gestor_organization_id', $actor->tenant_organization_id)
                        ->orWhereHas('items.wasteTreatmentApproval', function ($query) use ($actor) {
                            $query->where('organization_id', $actor->tenant_organization_id);
                        });
                });
            })
            ->when($search, fn ($query) => $query->where('request_code', 'ILIKE', "%{$search}%"))
            ->when($statusCode, function ($query) use ($statusCode) {
                $query->whereHas('serviceStatus', fn ($query) => $query->where('code', $statusCode));
            })
            ->with([
                'organization:id,legal_name',
                // Destinatario en el LISTADO (2026-08-18): sin él, distinguir a
                // quién va dirigida cada solicitud obligaba a entrar una por una.
                'counterpartyOrganization:id,legal_name',
                'branch:id,name',
                'serviceStatus',
            ])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        // Spec 006, T029b M2: al Generador no se le envía el id del Gestor que
        // está detrás de su contraparte. La regla de destinatario único se
        // resuelve en el servidor, así que el cliente no lo necesita.
        if (! $actor->isPlatformStaff()) {
            $serviceRequests->getCollection()->each(function (WasteServiceRequest $serviceRequest) use ($actor) {
                if ($serviceRequest->organization_id === $actor->tenant_organization_id) {
                    $this->maskGestorIdForGenerator($serviceRequest);
                }
            });
        }

        return response()->json($serviceRequests);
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
     *   SOLO de sus propios ítems (`WasteServiceRequestItem::isEvaluableBy()`,
     *   mismo criterio D-S25 ya usado por `approveItem()`/`rejectItem()`); los
     *   ítems de OTROS Gestores se reducen a `id`/`item_sequence` (existencia
     *   sin identidad/cantidad/tratamiento), más un `other_items_count`
     *   agregado.
     */
    public function show(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->view($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de servicio.');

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
        ]);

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

        if ($actor->isPlatformStaff() || $serviceRequest->isAccessibleBy($actor) || $isDestination) {
            return response()->json(['service_request' => $serviceRequest]);
        }

        $payload = $serviceRequest->toArray();
        $otherItemsCount = 0;

        // `isEvaluableBy()` consulta la cabecera para saber si el actor es el
        // destinatario. Sin fijar aquí la relación INVERSA sería una consulta
        // por ítem -- y ya tenemos la cabecera en memoria.
        $serviceRequest->items->each(fn (WasteServiceRequestItem $item) => $item->setRelation('serviceRequest', $serviceRequest));

        $payload['items'] = $serviceRequest->items
            ->map(function (WasteServiceRequestItem $item) use ($actor, &$otherItemsCount) {
                if ($item->isEvaluableBy($actor)) {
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

        return response()->json(['service_request' => $payload]);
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

        $counterparties = $service->counterpartiesFor($generator)
            ->filter(fn (array $entry) => $withReadyWastes->has($entry['organization']->id))
            ->map(fn (array $entry) => [
                'id' => $entry['organization']->id,
                'legal_name' => $entry['organization']->legal_name,
                'tax_id' => $entry['organization']->tax_id,
                'role' => $entry['role'],
                'ready_wastes_count' => $withReadyWastes->get($entry['organization']->id)->count(),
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
        $service = new CommercialCounterpartyService;

        $approvals = WasteTreatmentApproval::query()
            ->where('is_active', true)
            ->whereHas('waste', fn ($query) => $query
                ->where('organization_id', $organizationId)
                ->where('status', Waste::STATUS_APPROVED)
                ->when($branchId !== null, fn ($query) => $query->appliesToBranch($branchId)))
            ->with([
                'waste:id,name,code,organization_id,waste_category_id',
                'waste.wasteCategory:id,name',
                'branchTreatment.treatment:id,code,name',
                'organization:id,legal_name',
                'forwardedByOrganization:id,legal_name',
                'delegatedByOrganization:id,legal_name',
            ])
            ->get()
            // Spec 008 (FR-007, R9): técnicamente completa.
            ->filter(fn (WasteTreatmentApproval $approval) => $approval->isTechnicallyComplete()
                && $service->resolveForApproval($approval)['counterparty_organization_id'] === $counterpartyId);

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
     * bilateral (D-S04/D-S12): si el par Generador<->Gestor de ese ítem
     * tiene un `organization_cartera_statuses` activo que bloquea nuevas
     * solicitudes, 422.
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

        $rules = $this->headerValidationRules();
        $rules = array_merge($rules, $this->itemValidationRules());

        if ($actor->isPlatformStaff()) {
            $rules['organization_id'] = ['required', 'integer', 'exists:organizations,id'];
        }

        $data = $request->validate($rules);

        $this->assertOrganizationCanGenerateWaste($organizationId);

        if (! empty($data['branch_id'])) {
            $this->assertBranchBelongsToOrganization($data['branch_id'], $organizationId);
        }

        $items = $data['items'];
        $counterpartyOrganizationId = (int) $data['counterparty_organization_id'];
        unset($data['items'], $data['organization_id'], $data['counterparty_organization_id']);

        $this->assertActiveCommercialRelationship($organizationId, $counterpartyOrganizationId);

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

            foreach ($resolvedItems as $index => $resolved) {
                /** @var Waste $waste */
                $waste = $resolved['waste'];
                /** @var WasteTreatmentApproval|null $approval */
                $approval = $resolved['approval'];
                $itemData = $resolved['data'];

                WasteServiceRequestItem::query()->create([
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
                ]);
            }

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

        return response()->json(['service_request' => $serviceRequest->fresh([
            'items', 'serviceStatus', 'organization:id,legal_name', 'branch:id,name',
            'counterpartyOrganization:id,legal_name', 'gestorOrganization:id,legal_name',
        ])], 201);
    }

    /**
     * D-S15: editar SOLO mientras la solicitud esté en `DRAFT` -- fuera de
     * alcance de este método el sync de ítems (creación/eliminación de
     * líneas); solo campos de cabecera. Ver AVISO en el resumen de la tarea.
     */
    public function update(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->update($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de servicio.');

        if ($serviceRequest->serviceStatus?->code !== 'DRAFT') {
            throw ValidationException::withMessages([
                'service_status' => ['Solo se puede editar una solicitud en estado Borrador.'],
            ]);
        }

        $data = $request->validate($this->headerValidationRules(sometimes: true));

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

        return response()->json(['service_request' => $serviceRequest->fresh(['items', 'serviceStatus'])]);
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
        abort_unless((new ServiceRequestPolicy)->update($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de servicio.');

        if ($serviceRequest->serviceStatus?->code !== 'DRAFT') {
            throw ValidationException::withMessages([
                'service_status' => ['Solo se puede enviar una solicitud en estado Borrador.'],
            ]);
        }

        $items = $serviceRequest->items()->get();

        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ['La solicitud debe tener al menos un ítem para poder enviarse.'],
            ]);
        }

        $missing = [];

        foreach ($items as $index => $item) {
            if ($item->waste_treatment_approval_id === null) {
                $missing["items.{$index}.waste_treatment_approval_id"] = ['Debe asignar una aprobación de tratamiento vigente a este ítem antes de enviar la solicitud.'];
            }
            if ($item->estimated_quantity === null) {
                $missing["items.{$index}.estimated_quantity"] = ['La cantidad estimada es obligatoria antes de enviar la solicitud.'];
            }
            if ($item->measurement_unit_id === null) {
                $missing["items.{$index}.measurement_unit_id"] = ['La unidad de medida es obligatoria antes de enviar la solicitud.'];
            }
        }

        // Spec 005 (FR-012 "al enviar", RN-056): un residuo pudo excluirse de
        // la sede después de guardar el borrador. Se suma a los faltantes de
        // D-S06/D-S07 para responder todo en un solo 422.
        $missing += $this->branchExclusionErrors((int) $serviceRequest->branch_id, $this->savedItemWastes($items));

        if ($missing !== []) {
            throw ValidationException::withMessages($missing);
        }

        ServiceRequestApprovalService::transitionHeader($serviceRequest, $actor, 'SUBMITTED');
        ServiceRequestApprovalService::transitionHeader($serviceRequest->fresh(), $actor, 'UNDER_REVIEW');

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

        return response()->json(['service_request' => $serviceRequest->fresh(['items', 'serviceStatus'])]);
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
     * Los items RECHAZADOS vuelven a `PENDING`. No es cosmetico: sin eso la
     * solicitud reabierta seria OTRO callejon sin salida -- volveria a
     * `DRAFT` con sus items ya decididos, y al reenviarla el destinatario no
     * tendria nada que evaluar (la UI solo ofrece Aprobar/Rechazar sobre
     * items `PENDING`), asi que la cabecera no podria volver a resolverse.
     *
     * Los items ya ACEPTADOS se conservan (SUPUESTO, senalado al usuario): se
     * corrige lo que se rechazo, sin obligar al destinatario a reevaluar lo que
     * ya habia dado por bueno. La observacion del rechazo NO se borra -- es la
     * trazabilidad de por que se reabrio.
     */
    public function reopen(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->reopen($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de servicio.');

        if ($serviceRequest->serviceStatus?->code !== 'REJECTED') {
            throw ValidationException::withMessages([
                'service_status' => ['Solo se puede reabrir una solicitud Rechazada.'],
            ]);
        }

        $rejectedItemStatusId = ServiceItemStatus::query()->where('code', 'REJECTED')->value('id');
        $pendingItemStatusId = $this->defaultCatalogId(ServiceItemStatus::class, 'PENDING');

        DB::transaction(function () use ($serviceRequest, $actor, $rejectedItemStatusId, $pendingItemStatusId) {
            ServiceRequestApprovalService::transitionHeader($serviceRequest, $actor, 'DRAFT');

            $serviceRequest->items()
                ->where('item_status_id', $rejectedItemStatusId)
                ->update(['item_status_id' => $pendingItemStatusId]);
        });

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_REOPENED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' reabierta para corrección.", $actor,
            ['service_request_id' => $serviceRequest->id],
        );

        return response()->json(['service_request' => $serviceRequest->fresh(['items.itemStatus', 'serviceStatus'])]);
    }

    public function cancel(Request $request, WasteServiceRequest $serviceRequest)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->cancel($actor, $serviceRequest), 403, 'No tiene acceso a esta solicitud de servicio.');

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

        ServiceRequestApprovalService::transitionHeader($serviceRequest, $actor, 'CANCELLED');

        $serviceRequest->forceFill([
            'cancellation_reason_id' => $reason->id,
            'cancellation_details' => $data['cancellation_details'] ?? null,
            'cancelled_by' => $actor->id,
            'cancelled_at' => now(),
            'updated_by' => $actor->id,
        ])->save();

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_CANCELLED', 'SUCCESS',
            "Solicitud de servicio '{$serviceRequest->request_code}' cancelada: {$reason->name}.", $actor,
            ['service_request_id' => $serviceRequest->id, 'organization_id' => $serviceRequest->organization_id],
        );

        return response()->json(['service_request' => $serviceRequest->fresh(['serviceStatus', 'cancellationReason'])]);
    }

    /**
     * POST .../items/{item}/approve -- delega a
     * `ServiceRequestApprovalService`, autorizado SOLO al Gestor dueño de
     * ESE ítem específico (o platform staff).
     */
    public function approveItem(Request $request, WasteServiceRequestItem $item)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->evaluateItem($actor, $item), 403, 'No tiene permiso para evaluar este ítem.');

        $data = $request->validate(['notes' => ['sometimes', 'nullable', 'string', 'max:1000']]);

        $item = ServiceRequestApprovalService::approveItem($item, $actor, $data['notes'] ?? null);

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_ITEM_APPROVED', 'SUCCESS',
            "Ítem '{$item->id}' de la solicitud '{$item->service_request_id}' aprobado.", $actor,
            ['service_request_item_id' => $item->id, 'service_request_id' => $item->service_request_id, 'organization_id' => $item->wasteTreatmentApproval?->organization_id],
        );

        return response()->json(['item' => $item->fresh(['itemStatus', 'serviceRequest.serviceStatus'])]);
    }

    /**
     * POST .../items/{item}/reject -- mismo criterio que approveItem(), pero
     * exige `notes` (motivo de rechazo, mismo patrón que
     * `WasteTreatmentApprovalController::rejectTechnical()` exige
     * `technical_notes`).
     */
    public function rejectItem(Request $request, WasteServiceRequestItem $item)
    {
        $actor = $request->user();
        abort_unless((new ServiceRequestPolicy)->evaluateItem($actor, $item), 403, 'No tiene permiso para evaluar este ítem.');

        $data = $request->validate(['notes' => ['required', 'string', 'max:1000']]);

        $item = ServiceRequestApprovalService::rejectItem($item, $actor, $data['notes']);

        $this->logSecurityEvent(
            $request, 'SERVICE_REQUEST_ITEM_REJECTED', 'SUCCESS',
            "Ítem '{$item->id}' de la solicitud '{$item->service_request_id}' rechazado: {$data['notes']}", $actor,
            ['service_request_item_id' => $item->id, 'service_request_id' => $item->service_request_id, 'organization_id' => $item->wasteTreatmentApproval?->organization_id],
        );

        return response()->json(['item' => $item->fresh(['itemStatus', 'serviceRequest.serviceStatus'])]);
    }

    /**
     * @return array<int, array{waste: Waste, approval: WasteTreatmentApproval|null, data: array}>
     */
    private function resolveAndValidateItems(array $items, int $organizationId): array
    {
        $resolved = [];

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

                // Hallazgo Baja (especialista-seguridad, 2026-07-19): alineado con
                // Waste::hasViableTreatment()/scopeWithViableTreatment(), que YA
                // exigen is_active=true además de ambos ejes APPROVED -- esta
                // validación de "aprobación viable" al crear un ítem se había
                // quedado corta, permitiendo asignar una aprobación desactivada.
                // El eje COMERCIAL dejo de exigirse (2026-08-14): se resuelve fuera
                // de la plataforma y no bloquea. Lo que habilita una solicitud es
                // que el RESIDUO este APROBADO -- un unico dato visible, en vez de
                // una regla invisible sobre dos ejes de la evaluacion.
                // `RESTRICTED` retirado (2026-08-18): ver docblock de
                // `WasteTreatmentApprovalController::approveTechnical()`.
                if ($approval->technical_status !== 'APPROVED') {
                    throw ValidationException::withMessages([
                        "items.{$index}.waste_treatment_approval_id" => ['La aprobación de tratamiento indicada no tiene el eje técnico aprobado.'],
                    ]);
                }

                // Spec 008 (FR-007, R9): con Subgestor, también su aprobación
                // técnica. Lo comercial sigue sin exigirse (FR-010).
                if ($approval->is_active && ! $approval->isTechnicallyComplete()) {
                    throw ValidationException::withMessages([
                        "items.{$index}.waste_treatment_approval_id" => ['La evaluación indicada no tiene todas sus aprobaciones técnicas.'],
                    ]);
                }

                if (! $approval->is_active) {
                    throw ValidationException::withMessages([
                        "items.{$index}.waste_treatment_approval_id" => ['La aprobación de tratamiento indicada no está vigente.'],
                    ]);
                }

                if ($waste->status !== Waste::STATUS_APPROVED) {
                    throw ValidationException::withMessages([
                        "items.{$index}.waste_id" => ['Solo se pueden solicitar servicios para residuos en estado Aprobado.'],
                    ]);
                }

                $this->assertCarteraNotBlocked($organizationId, $approval->organization_id, $index);
            }

            $resolved[$index] = ['waste' => $waste, 'approval' => $approval, 'data' => $itemData];
        }

        return $resolved;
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
     * D-S04/D-S12: si existe una fila `organization_cartera_statuses`
     * ACTIVA para el par Generador<->Gestor de este ítem y su estado
     * bloquea nuevas solicitudes (`cartera_statuses.blocks_new_requests`),
     * rechaza la creación completa con 422.
     */
    private function assertCarteraNotBlocked(int $generatorOrganizationId, int $gestorOrganizationId, int $itemIndex): void
    {
        $carteraStatus = OrganizationCarteraStatus::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('gestor_organization_id', $gestorOrganizationId)
            ->where('is_active', true)
            ->with('carteraStatus')
            ->first();

        if ($carteraStatus !== null && $carteraStatus->blocksNewRequests()) {
            throw ValidationException::withMessages([
                "items.{$itemIndex}.waste_treatment_approval_id" => ['No es posible crear solicitudes para este Gestor: el estado de cartera actual las bloquea.'],
            ]);
        }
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
     * Una sola consulta a `branch_waste_exclusions` por solicitud, no una por
     * ítem (plan, Performance Goals). Devuelve un error `items.{i}.waste_id`
     * por cada ítem cuyo residuo está excluido, nombrando residuo y sede.
     *
     * @param  array<int, Waste>  $wastesByIndex  índice del ítem => residuo
     * @return array<string, list<string>>
     */
    private function branchExclusionErrors(int $branchId, array $wastesByIndex): array
    {
        if ($wastesByIndex === []) {
            return [];
        }

        $excludedWasteIds = BranchWasteExclusion::query()
            ->where('branch_id', $branchId)
            ->whereIn('waste_id', collect($wastesByIndex)->pluck('id')->unique()->values()->all())
            ->pluck('waste_id')
            ->all();

        if ($excludedWasteIds === []) {
            return [];
        }

        $branchName = Branch::withTrashed()->find($branchId)?->name;
        $errors = [];

        foreach ($wastesByIndex as $index => $waste) {
            if (in_array($waste->id, $excludedWasteIds, true)) {
                $errors["items.{$index}.waste_id"] = ["El residuo «{$waste->name}» está excluido de la sede «{$branchName}»."];
            }
        }

        return $errors;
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
     * @param  class-string<\Illuminate\Database\Eloquent\Model>  $modelClass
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

    private function headerValidationRules(bool $sometimes = false): array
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
            'requested_collection_date' => ['sometimes', 'nullable', 'date'],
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

    private function itemValidationRules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.waste_id' => ['required', 'integer', 'exists:wastes,id'],
            'items.*.waste_treatment_approval_id' => ['sometimes', 'nullable', 'integer', 'exists:waste_treatment_approvals,id'],
            'items.*.estimated_quantity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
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
