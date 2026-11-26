<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\BranchTreatment;
use App\Models\File;
use App\Models\Organization;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Services\OrganizationNotifier;
use App\Notifications\WasteEvaluationRequestedNotification;
use App\Notifications\WasteEvaluationDeclinedNotification;
use App\Notifications\WasteEvaluationAssignedNotification;
use App\Models\SubgestorGestorRelationship;
use App\Services\CommercialCounterpartyService;
use App\Services\TreatmentApprovalCreator;
use App\Services\WasteEvaluationStatusService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Solicitudes de evaluación (spec 006, contracts/api.md). El Generador pide la
 * evaluación de un residuo a una contraparte -- Gestor directo o Subgestor --
 * SIN escoger tratamiento (FR-001/FR-002), y el Gestor destinatario asigna el
 * tratamiento (FR-007). La evaluación que se crea al asignar es la
 * `waste_treatment_approvals` existente (research R1/R2), así que desde ahí
 * sigue el flujo de siempre (FR-009).
 *
 * Etapa 1: contrapartes, crear, listar, detalle y asignar. Reenviar (FR-010),
 * declinar (FR-014) y los correos (FR-015) llegan después.
 */
class WasteEvaluationRequestController extends Controller
{
    use LogsSecurityEvents;

    public function __construct(
        private readonly WasteEvaluationStatusService $status,
        private readonly TreatmentApprovalCreator $creator,
    ) {}

    /**
     * GET /wastes/{waste}/evaluation-counterparties -- lo que lista el modal
     * del Generador (FR-001): sus Gestores directos y sus Subgestores con
     * relación ACTIVA, con NIT y papel, sin tratamientos ni sedes. No incluye
     * Gestores alcanzables solo a través de un Subgestor (decisión Q3). Una
     * organización que es las dos cosas sale una vez, como Gestor
     * (`CommercialCounterpartyService::counterpartiesFor()`).
     */
    public function counterparties(Request $request, Waste $waste): JsonResponse
    {
        Gate::authorize('create', [WasteEvaluationRequest::class, $waste]);

        // T029b M1: solo raíces. Una hija (reenvío de un Subgestor) es otro
        // canal y no impide que el Generador le pida directo al mismo Gestor.
        $activeRecipientIds = WasteEvaluationRequest::query()
            ->where('waste_id', $waste->id)
            ->whereNull('parent_request_id')
            ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
            ->pluck('recipient_organization_id')
            ->all();

        $counterparties = $this->counterpartiesOf($waste)
            ->map(fn (array $entry) => [
                'id' => $entry['organization']->id,
                'legal_name' => $entry['organization']->legal_name,
                'tax_id' => $entry['organization']->tax_id,
                'role' => $entry['role'],
                'has_active_request' => in_array($entry['organization']->id, $activeRecipientIds, true),
            ])
            ->sortBy('legal_name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        return response()->json(['counterparties' => $counterparties]);
    }

    /**
     * POST /wastes/{waste}/evaluation-requests -- solicitud raíz (FR-002 a
     * FR-005). Solo el destinatario: cualquier `branch_treatment_id` es 422,
     * porque el tratamiento lo decide el Gestor (FR-002, SC-001).
     */
    public function store(Request $request, Waste $waste): JsonResponse
    {
        Gate::authorize('create', [WasteEvaluationRequest::class, $waste]);
        $actor = $request->user();

        $data = $request->validate([
            'recipient_organization_id' => ['required', 'integer'],
            'branch_treatment_id' => ['prohibited'],
        ], [
            'branch_treatment_id.prohibited' => 'El tratamiento lo asigna el Gestor que evalúa: la solicitud solo indica a quién se le pide.',
        ]);

        // R3 (hallazgo [H]): antes se podía solicitar sobre un Borrador y
        // saltar a En Revisión. Solo Declarado o En Revisión.
        if (! in_array($waste->status, [Waste::STATUS_DECLARED, Waste::STATUS_IN_REVIEW], true)) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede solicitar la evaluación de un residuo Declarado o En Revisión.'],
            ]);
        }

        if ($waste->is_template) {
            throw ValidationException::withMessages([
                'waste' => ['Una plantilla de residuo no se evalúa.'],
            ]);
        }

        // FR-003: solo una contraparte con relación ACTIVA con el Generador.
        $recipientId = (int) $data['recipient_organization_id'];
        $counterparty = $this->counterpartiesOf($waste)
            ->first(fn (array $entry) => $entry['organization']->id === $recipientId);

        if ($counterparty === null) {
            throw ValidationException::withMessages([
                'recipient_organization_id' => ['La organización indicada no es un Gestor ni un Subgestor con relación activa con el Generador.'],
            ]);
        }

        // FR-004: una sola solicitud activa por destinatario. El índice único
        // parcial cierra la carrera de dos envíos simultáneos.
        $duplicateMessage = ['recipient_organization_id' => ['Ya hay una solicitud de evaluación activa de este residuo para esa organización.']];

        if ($this->hasActiveRequestTo($waste, $recipientId)) {
            throw ValidationException::withMessages($duplicateMessage);
        }

        try {
            $evaluationRequest = DB::transaction(function () use ($request, $actor, $waste, $recipientId, $counterparty) {
                // T029b M5: bloquea el residuo antes de leer o cambiar su estado.
                $lockedWaste = $this->lockWaste($waste);
                $this->assertWasteOpen($lockedWaste);

                $evaluationRequest = new WasteEvaluationRequest([
                    'waste_id' => $waste->id,
                    'requested_by_organization_id' => $waste->organization_id,
                    'recipient_organization_id' => $recipientId,
                    'recipient_role' => $counterparty['role'],
                ]);
                $evaluationRequest->forceFill([
                    'status' => WasteEvaluationRequest::STATUS_PENDING,
                    'created_by' => $actor->id,
                ])->save();

                $this->logSecurityEvent(
                    $request, 'WASTE_EVALUATION_REQUESTED', 'SUCCESS',
                    "Evaluación del residuo '{$waste->name}' solicitada a '{$counterparty['organization']->legal_name}'.", $actor,
                    [
                        'waste_id' => $waste->id,
                        'waste_evaluation_request_id' => $evaluationRequest->id,
                        'organization_id' => $waste->organization_id,
                        'requested_by_organization_id' => $waste->organization_id,
                        'recipient_organization_id' => $recipientId,
                    ],
                );

                // FR-005: hay trabajo de evaluación en curso -> En Revisión.
                $this->status->transitionWaste(
                    $request, $actor, $lockedWaste, Waste::STATUS_IN_REVIEW,
                    'WASTE_REVIEW_STARTED', 'Residuo en revision: se solicito su evaluacion.',
                    ['waste_evaluation_request_id' => $evaluationRequest->id, 'organization_id' => $waste->organization_id],
                );

                return $evaluationRequest;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages($duplicateMessage);
        }

        // FR-015: aviso al destinatario, DESPUÉS de confirmar. Atienden (R5):
        // en un Gestor `treatment_approvals.evaluate`, en un Subgestor
        // `treatment_approvals.create`.
        OrganizationNotifier::notify(
            $recipientId,
            $counterparty['role'] === WasteEvaluationRequest::ROLE_SUBGESTOR ? 'treatment_approvals.create' : 'treatment_approvals.evaluate',
            new WasteEvaluationRequestedNotification(
                $waste,
                Organization::query()->find($waste->organization_id)?->legal_name ?? 'Un Generador',
                isForward: false,
                evaluationRequest: $evaluationRequest,
            ),
        );

        return response()->json(['evaluation_request' => $this->serialize($evaluationRequest)], 201);
    }

    /**
     * GET /evaluation-requests?scope=received|sent&status=&waste_id= (R7).
     * `received`: el actor es de la organización destinataria. `sent`: la
     * pidió su organización. El personal de EcoLink ve todas.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', WasteEvaluationRequest::class);
        $actor = $request->user();

        $filters = $request->validate([
            'scope' => ['required', Rule::in(['received', 'sent'])],
            'status' => ['sometimes', 'nullable', Rule::in([
                WasteEvaluationRequest::STATUS_PENDING, WasteEvaluationRequest::STATUS_FORWARDED,
                WasteEvaluationRequest::STATUS_ASSIGNED, WasteEvaluationRequest::STATUS_DECLINED,
            ])],
            'waste_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $column = $filters['scope'] === 'received' ? 'recipient_organization_id' : 'requested_by_organization_id';

        $requests = WasteEvaluationRequest::query()
            ->when(! $actor->isPlatformStaff(), fn ($query) => $query->where($column, $actor->tenant_organization_id))
            ->when($filters['status'] ?? null, fn ($query, $status) => $query->where('status', $status))
            ->when($filters['waste_id'] ?? null, fn ($query, $wasteId) => $query->where('waste_id', $wasteId))
            ->with(['waste:id,code,name,organization_id', 'requester:id,legal_name', 'recipient:id,legal_name', 'parent:id,requested_by_organization_id'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(max(1, min($request->integer('per_page', 15), 100)))
            ->through(fn (WasteEvaluationRequest $evaluationRequest) => $this->serialize($evaluationRequest));

        return response()->json($requests);
    }

    /**
     * GET /evaluation-requests/{id} -- con los datos técnicos del residuo,
     * para que el destinatario decida (R8: un Gestor que recibe un reenvío
     * puede no tener relación con el Generador y `WastePolicy::view` no le
     * deja ver el residuo). No se envía la organización dueña del residuo.
     */
    public function show(Request $request, WasteEvaluationRequest $evaluationRequest): JsonResponse
    {
        Gate::authorize('view', $evaluationRequest);

        // T029b B2: el detalle técnico del residuo solo mientras la solicitud
        // esté activa o asignada. Una declinada muestra la cabecera y el
        // motivo, sin abilities.
        if ($evaluationRequest->status === WasteEvaluationRequest::STATUS_DECLINED) {
            return response()->json([
                'evaluation_request' => $this->serialize($evaluationRequest),
                'abilities' => ['can_assign' => false, 'can_forward' => false, 'can_decline' => false, 'can_register_delegated' => false],
            ]);
        }

        $evaluationRequest->load([
            'requester:id,legal_name', 'recipient:id,legal_name', 'parent:id,requested_by_organization_id',
            'waste.wasteStreamAssignments.wasteStream',
            'waste.wasteUnCodes.unCode',
            'waste.wasteHazardCharacteristics.hazardCharacteristic',
            'waste.measurementUnit', 'waste.physicalState', 'waste.wasteCategory',
            'waste.generationFrequency:id,name',
        ]);

        $waste = $evaluationRequest->waste;
        $files = File::query()
            ->where('entity_type', 'WASTE')
            ->where('entity_id', $waste->id)
            ->where('is_active', true)
            ->orderByDesc('uploaded_at')
            ->get(['id', 'original_filename', 'file_category'])
            ->map(fn (File $file) => $file->only(['id', 'original_filename', 'file_category']))
            ->values();

        $serialized = $this->serialize($evaluationRequest);
        $serialized['waste'] = [
            ...$serialized['waste'],
            ...collect($waste->toArray())->only([
                'status', 'description', 'quantity', 'measurement_unit', 'physical_state', 'waste_category', 'generation_frequency',
                'waste_stream_assignments', 'waste_un_codes', 'waste_hazard_characteristics',
            ])->all(),
            'files' => $files,
        ];

        // Las abilities las calcula el servidor, como `can_reject` en
        // residuos (contracts/api.md, etapa 1): el cliente no deduce permisos.
        $isPending = $evaluationRequest->isPending();
        $abilities = [
            'can_assign' => $isPending && $evaluationRequest->recipient_role === WasteEvaluationRequest::ROLE_GESTOR
                && Gate::allows('assignTreatment', $evaluationRequest),
            'can_forward' => $isPending && Gate::allows('forward', $evaluationRequest),
            'can_decline' => $isPending && Gate::allows('decline', $evaluationRequest),
            'can_register_delegated' => $isPending && Gate::allows('registerDelegated', $evaluationRequest),
        ];

        return response()->json(['evaluation_request' => $serialized, 'abilities' => $abilities]);
    }

    /**
     * POST /evaluation-requests/{id}/assign-treatment (FR-007). El Gestor
     * destinatario elige un tratamiento ACTIVO de una sede PROPIA; se crea la
     * evaluación con `TreatmentApprovalCreator` (técnico PENDING) y la
     * solicitud queda ASSIGNED, enlazada a ella. De ahí sigue el flujo
     * existente (FR-009).
     */
    public function assignTreatment(Request $request, WasteEvaluationRequest $evaluationRequest): JsonResponse
    {
        Gate::authorize('assignTreatment', $evaluationRequest);
        $actor = $request->user();

        $data = $request->validate([
            'branch_treatment_id' => [
                'required', 'integer',
                Rule::exists('branch_treatments', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
        ]);

        if (! $evaluationRequest->isPending()) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede asignar tratamiento a una solicitud pendiente.'],
            ]);
        }

        $branchTreatment = BranchTreatment::query()->findOrFail($data['branch_treatment_id']);

        if ($branchTreatment->organization_id !== $evaluationRequest->recipient_organization_id) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['Solo puede asignar un tratamiento de una sede de su propia organización.'],
            ]);
        }

        $waste = $evaluationRequest->waste;

        $approval = DB::transaction(function () use ($request, $actor, $evaluationRequest, $waste, $branchTreatment) {
            // T029b A1/M5: orden de bloqueo residuo -> solicitudes. Tras pedir
            // corrección el residuo vuelve a Borrador y ya no se asigna.
            $waste = $this->lockWaste($waste);
            $this->assertWasteAttendable($waste);

            // Relee con bloqueo: dos asignaciones simultáneas de la misma
            // solicitud no deben crear dos evaluaciones.
            $locked = WasteEvaluationRequest::query()->lockForUpdate()->findOrFail($evaluationRequest->id);

            if (! $locked->isPending()) {
                throw ValidationException::withMessages([
                    'status' => ['Solo se puede asignar tratamiento a una solicitud pendiente.'],
                ]);
            }

            // R2: si la solicitud es la hija de un reenvío, la evaluación nace
            // con `forwarded_by` = el Subgestor, y así `CommercialCounterpartyService`
            // se la atribuye a él (FR-013). La raíz de S también queda ASSIGNED,
            // enlazada a la misma evaluación.
            $parent = $locked->parent_request_id !== null
                ? WasteEvaluationRequest::query()->lockForUpdate()->findOrFail($locked->parent_request_id)
                : null;

            $approval = $this->creator->create($request, $actor, $waste, $branchTreatment, $parent?->recipient_organization_id);

            foreach (array_filter([$locked, $parent]) as $assigned) {
                $assigned->forceFill([
                    'status' => WasteEvaluationRequest::STATUS_ASSIGNED,
                    'waste_treatment_approval_id' => $approval->id,
                ])->save();
            }

            $this->logSecurityEvent(
                $request, 'WASTE_EVALUATION_ASSIGNED', 'SUCCESS',
                "Tratamiento asignado a la solicitud de evaluación del residuo '{$waste->name}'.", $actor,
                [
                    'waste_id' => $waste->id,
                    'waste_evaluation_request_id' => $locked->id,
                    'waste_treatment_approval_id' => $approval->id,
                    'organization_id' => $locked->recipient_organization_id,
                    'requested_by_organization_id' => $locked->requested_by_organization_id,
                    'recipient_organization_id' => $locked->recipient_organization_id,
                ],
            );

            return $approval;
        });

        // FR-012: en un reenvío se avisa al Subgestor, DESPUÉS de confirmar la
        // asignación.
        $evaluationRequest->refresh();

        if ($evaluationRequest->parent_request_id !== null) {
            OrganizationNotifier::notify(
                $evaluationRequest->requested_by_organization_id,
                'treatment_approvals.create',
                new WasteEvaluationAssignedNotification(
                    $waste,
                    $evaluationRequest->recipient?->legal_name ?? 'El Gestor',
                    $branchTreatment->treatment?->name,
                    evaluationRequest: $evaluationRequest,
                ),
            );
        }

        return response()->json([
            'evaluation_request' => $this->serialize($evaluationRequest),
            'treatment_approval' => ['id' => $approval->id],
        ]);
    }

    /**
     * POST /evaluation-requests/{id}/forward (FR-010). El Subgestor
     * destinatario reenvía eligiendo SOLO el Gestor, sin tratamiento: la raíz
     * queda FORWARDED y se crea una hija PENDING para el Gestor, que asigna él.
     * El Gestor debe tener vínculo activo con el Subgestor
     * (`subgestor_gestor_relationships`, R3: el reenvío viejo no lo exigía) y
     * operar en EcoLink; a un Gestor externo se le registra la evaluación por
     * la asignación delegada (FR-011).
     */
    public function forward(Request $request, WasteEvaluationRequest $evaluationRequest): JsonResponse
    {
        Gate::authorize('forward', $evaluationRequest);
        $actor = $request->user();

        $data = $request->validate([
            'gestor_organization_id' => ['required', 'integer'],
        ]);
        $gestorId = (int) $data['gestor_organization_id'];

        $this->assertPending($evaluationRequest, 'Solo se puede reenviar una solicitud pendiente.');

        $hasLink = SubgestorGestorRelationship::query()
            ->where('subgestor_organization_id', $evaluationRequest->recipient_organization_id)
            ->where('gestor_organization_id', $gestorId)
            ->where('is_active', true)
            ->exists();

        if (! $hasLink) {
            throw ValidationException::withMessages([
                'gestor_organization_id' => ['Ese Gestor no tiene un vínculo activo con su organización.'],
            ]);
        }

        $gestor = Organization::query()->findOrFail($gestorId);

        if (! $gestor->isOperationalGestor()) {
            throw ValidationException::withMessages([
                'gestor_organization_id' => ['Ese Gestor no opera dentro de EcoLink: registre su evaluación como asignación delegada.'],
            ]);
        }

        $waste = $evaluationRequest->waste;

        try {
            $child = DB::transaction(function () use ($request, $actor, $evaluationRequest, $waste, $gestor) {
                // T029b A1/M5: residuo bloqueado y abierto antes que la solicitud.
                $waste = $this->lockWaste($waste);
                $this->assertWasteAttendable($waste);

                $root = WasteEvaluationRequest::query()->lockForUpdate()->findOrFail($evaluationRequest->id);
                $this->assertPending($root, 'Solo se puede reenviar una solicitud pendiente.');

                $root->forceFill(['status' => WasteEvaluationRequest::STATUS_FORWARDED])->save();

                $child = new WasteEvaluationRequest([
                    'waste_id' => $root->waste_id,
                    'requested_by_organization_id' => $root->recipient_organization_id,
                    'recipient_organization_id' => $gestor->id,
                    'recipient_role' => WasteEvaluationRequest::ROLE_GESTOR,
                    'parent_request_id' => $root->id,
                ]);
                $child->forceFill(['status' => WasteEvaluationRequest::STATUS_PENDING, 'created_by' => $actor->id])->save();

                // Sin el nombre del Gestor en la descripción y fuera de la
                // Actividad que ve el Generador (FR-013): el reenvío es interno
                // de la cadena S -> G.
                $this->logSecurityEvent(
                    $request, 'WASTE_EVALUATION_FORWARDED', 'SUCCESS',
                    "Solicitud de evaluación del residuo '{$waste->name}' reenviada a un Gestor.", $actor,
                    [
                        'waste_id' => $waste->id,
                        'waste_evaluation_request_id' => $root->id,
                        'child_waste_evaluation_request_id' => $child->id,
                        'organization_id' => $root->recipient_organization_id,
                        'gestor_organization_id' => $gestor->id,
                        // T029b M3: el reenvío lo pide S y lo recibe G.
                        'requested_by_organization_id' => $root->recipient_organization_id,
                        'recipient_organization_id' => $gestor->id,
                        'hidden_from_generator' => true,
                    ],
                );

                return $child;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'gestor_organization_id' => ['Ese Gestor ya tiene una solicitud activa de este residuo.'],
            ]);
        }

        // FR-015: aviso a G nombrando a S como solicitante, nunca al Generador.
        OrganizationNotifier::notify(
            $gestor->id,
            'treatment_approvals.evaluate',
            new WasteEvaluationRequestedNotification($waste, $evaluationRequest->recipient?->legal_name ?? 'Un Subgestor', isForward: true, evaluationRequest: $child),
        );

        return response()->json(['evaluation_request' => $this->serialize($evaluationRequest->fresh())]);
    }

    /**
     * POST /evaluation-requests/{id}/decline (FR-014). El destinatario
     * declina con motivo, sin asignar tratamiento.
     *   - Hija (reenvío S -> G): la raíz de S vuelve a PENDING y se avisa a S;
     *     el Generador no se entera hasta que S decida (US5-3).
     *   - Raíz: se avisa al Generador y el residuo vuelve a Declarado si no le
     *     queda trabajo de evaluación activo (R4, `returnToDeclaredIfIdle()`).
     */
    public function decline(Request $request, WasteEvaluationRequest $evaluationRequest): JsonResponse
    {
        Gate::authorize('decline', $evaluationRequest);
        $actor = $request->user();

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $this->assertPending($evaluationRequest, 'Solo se puede declinar una solicitud pendiente.');

        $waste = $evaluationRequest->waste;
        $isChild = $evaluationRequest->parent_request_id !== null;

        DB::transaction(function () use ($request, $actor, $evaluationRequest, $waste, $data, $isChild) {
            // T029b A1/M5: residuo bloqueado y abierto antes que la solicitud.
            $waste = $this->lockWaste($waste);
            $this->assertWasteAttendable($waste);

            $locked = WasteEvaluationRequest::query()->lockForUpdate()->findOrFail($evaluationRequest->id);
            $this->assertPending($locked, 'Solo se puede declinar una solicitud pendiente.');

            $locked->forceFill([
                'status' => WasteEvaluationRequest::STATUS_DECLINED,
                'decline_reason' => $data['reason'],
                'declined_by' => $actor->id,
                'declined_at' => now(),
            ])->save();

            if ($isChild) {
                $root = WasteEvaluationRequest::query()->lockForUpdate()->findOrFail($locked->parent_request_id);

                if ($root->status === WasteEvaluationRequest::STATUS_FORWARDED) {
                    $root->forceFill(['status' => WasteEvaluationRequest::STATUS_PENDING])->save();
                }
            }

            $this->logSecurityEvent(
                $request, 'WASTE_EVALUATION_DECLINED', 'SUCCESS',
                "Solicitud de evaluación del residuo '{$waste->name}' declinada: {$data['reason']}", $actor,
                [
                    'waste_id' => $waste->id,
                    'waste_evaluation_request_id' => $locked->id,
                    'organization_id' => $locked->recipient_organization_id,
                    'requested_by_organization_id' => $locked->requested_by_organization_id,
                    'recipient_organization_id' => $locked->recipient_organization_id,
                    'reason' => $data['reason'],
                    // La declinación de un reenvío es interna de la cadena.
                    'hidden_from_generator' => $isChild,
                ],
            );

            if (! $isChild) {
                $this->status->returnToDeclaredIfIdle(
                    $request, $actor, $waste,
                    'Residuo devuelto a Declarado: se declinó la solicitud de evaluación y no queda ninguna en curso.',
                    ['waste_evaluation_request_id' => $locked->id, 'organization_id' => $waste->organization_id],
                );
            }
        });

        // Aviso a quien la pidió (FR-014), DESPUÉS de confirmar.
        $evaluationRequest->refresh();
        OrganizationNotifier::notify(
            $evaluationRequest->requested_by_organization_id,
            $isChild ? 'treatment_approvals.create' : 'wastes.update',
            new WasteEvaluationDeclinedNotification(
                $waste,
                $isChild ? ($evaluationRequest->recipient?->legal_name ?? 'El Gestor') : $this->visibleRecipientName($evaluationRequest),
                $data['reason'],
                isForward: $isChild,
                evaluationRequest: $evaluationRequest,
            ),
        );

        return response()->json(['evaluation_request' => $this->serialize($evaluationRequest)]);
    }

    /**
     * El destinatario visible para el Generador en una raíz es el propio
     * destinatario: el Generador le pidió a esa organización.
     */
    private function visibleRecipientName(WasteEvaluationRequest $evaluationRequest): string
    {
        return $evaluationRequest->recipient?->legal_name ?? 'La organización evaluadora';
    }

    /**
     * T029b M5: toda transacción que lea o cambie el estado del residuo lo
     * bloquea primero. Orden fijo residuo -> solicitudes para no cruzar
     * bloqueos con `WasteController::reject()`.
     */
    private function lockWaste(Waste $waste): Waste
    {
        return Waste::query()->lockForUpdate()->findOrFail($waste->id);
    }

    /**
     * Crear una solicitud nueva (FR-005, R3): solo con el residuo Declarado o
     * En Revisión.
     */
    private function assertWasteOpen(Waste $waste): void
    {
        if (! in_array($waste->status, [Waste::STATUS_DECLARED, Waste::STATUS_IN_REVIEW], true)) {
            throw ValidationException::withMessages([
                'waste' => ['El residuo ya no está Declarado ni En Revisión: no se puede solicitar su evaluación.'],
            ]);
        }
    }

    /**
     * Atender una solicitud viva (asignar, reenviar, declinar): mientras el
     * residuo no esté en Borrador ni Suspendido. Revisión de código
     * (2026-11-06): las evaluaciones van en paralelo, así que si otra
     * contraparte ya lo clasificó o aprobó, las demás solicitudes se siguen
     * atendiendo. El Borrador lo cubre además el cierre automático al pedir
     * corrección (T029b A1).
     */
    private function assertWasteAttendable(Waste $waste): void
    {
        if (in_array($waste->status, [Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED], true)) {
            throw ValidationException::withMessages([
                'waste' => ['El residuo está en Borrador o Suspendido: la solicitud no se puede atender.'],
            ]);
        }
    }

    private function assertPending(WasteEvaluationRequest $evaluationRequest, string $message): void
    {
        if (! $evaluationRequest->isPending()) {
            throw ValidationException::withMessages(['status' => [$message]]);
        }
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{organization: Organization, role: 'GESTOR'|'SUBGESTOR'}>
     */
    private function counterpartiesOf(Waste $waste)
    {
        $generator = Organization::query()->findOrFail($waste->organization_id);

        return (new CommercialCounterpartyService)->counterpartiesFor($generator);
    }

    /** Solo raíces (T029b M1): una hija es otro canal. */
    private function hasActiveRequestTo(Waste $waste, int $recipientId): bool
    {
        return WasteEvaluationRequest::query()
            ->where('waste_id', $waste->id)
            ->whereNull('parent_request_id')
            ->where('recipient_organization_id', $recipientId)
            ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
            ->exists();
    }

    /**
     * Forma fijada en contracts/api.md ("Formas de respuesta", etapa 1).
     *
     * `requested_by_organization` va en null cuando hay que ocultarle el
     * Generador al destinatario (R8): una solicitud hija cuyo solicitante
     * fuera el propio Generador. Hoy no ocurre -- el solicitante de una hija
     * es siempre el Subgestor que reenvió --, pero la regla queda aquí para
     * que ningún camino futuro la filtre.
     *
     * @return array<string, mixed>
     */
    private function serialize(WasteEvaluationRequest $evaluationRequest): array
    {
        $evaluationRequest->loadMissing(['waste:id,code,name,organization_id', 'requester:id,legal_name', 'recipient:id,legal_name']);
        $waste = $evaluationRequest->waste;

        $hidesRequester = $evaluationRequest->parent_request_id !== null
            && $evaluationRequest->requested_by_organization_id === $waste?->organization_id;

        return [
            'id' => $evaluationRequest->id,
            'uuid' => $evaluationRequest->uuid,
            'waste_id' => $evaluationRequest->waste_id,
            'status' => $evaluationRequest->status,
            'recipient_role' => $evaluationRequest->recipient_role,
            'parent_request_id' => $evaluationRequest->parent_request_id,
            'waste_treatment_approval_id' => $evaluationRequest->waste_treatment_approval_id,
            'decline_reason' => $evaluationRequest->decline_reason,
            'declined_at' => $evaluationRequest->declined_at?->toJSON(),
            'created_at' => $evaluationRequest->created_at?->toJSON(),
            'waste' => $waste ? ['id' => $waste->id, 'code' => $waste->code, 'name' => $waste->name] : null,
            'requested_by_organization' => $hidesRequester || $evaluationRequest->requester === null
                ? null
                : ['id' => $evaluationRequest->requester->id, 'legal_name' => $evaluationRequest->requester->legal_name],
            'recipient_organization' => $evaluationRequest->recipient
                ? ['id' => $evaluationRequest->recipient->id, 'legal_name' => $evaluationRequest->recipient->legal_name]
                : null,
        ];
    }
}
