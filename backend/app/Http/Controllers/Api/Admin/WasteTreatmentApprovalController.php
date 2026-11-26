<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Models\BranchTreatment;
use App\Models\Organization;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteTreatmentApproval;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use App\Notifications\WasteIntermediaryTechnicalPendingNotification;
use App\Services\CommercialCounterpartyService;
use App\Services\OrganizationNotifier;
use App\Services\PreapprovedCatalogPresenter;
use App\Services\PreapprovedTreatmentInheritanceService;
use App\Services\PreapprovedVisibilityService;
use App\Services\TreatmentApprovalPresenter;
use App\Services\TreatmentApprovalCreator;
use App\Services\WasteEvaluationStatusService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Evaluación del Gestor" (`waste_treatment_approvals`). Mecanismo de
 * negocio confirmado (no se reabre): cualquier organización puede
 * declarar/clasificar residuos; SOLO organizaciones GESTOR
 * (`can_treat_waste=true`) evalúan si uno de SUS tratamientos es viable para
 * un residuo. El "mecanismo de invitación" es simple: el Generador (dueño
 * del residuo) elige un `branch_treatment_id` de un Gestor concreto y crea
 * la solicitud -- esa elección ES la invitación, no hay paso de invitación
 * aparte.
 *
 * Corrección del modelo de negocio, 2026-08-12: un Gestor con relación
 * `generator_gestor_relationships` ACTIVA ya NO necesita esa invitación --
 * ve el residuo del Generador vinculado de inmediato (`WastePolicy::view()`)
 * y puede crear la solicitud él mismo, ofreciendo un tratamiento de SU
 * PROPIA organización (`storeForWaste()`, caso "Gestor ofrece"). Sigue
 * siendo el ÚNICO camino de creación de esta tabla -- solo se amplió QUIÉN
 * puede iniciarlo, no se agregó una vía nueva.
 *
 * Acceso CRUZADO controlado, distinto del acceso dual platform-staff-vs-
 * tenant del resto del proyecto: `organization_id` de la fila es SIEMPRE el
 * Gestor evaluador; `waste_id` puede pertenecer a CUALQUIER otra
 * organización (el Generador). AMBOS lados pueden VER la fila
 * (`WasteTreatmentApproval::isAccessibleBy()`), pero solo el Gestor puede
 * EDITARLA/EVALUARLA (`isEditableBy()`) -- ver
 * `WasteTreatmentApprovalPolicy`.
 *
 * Motor de Workflow genérico (item 17/D-WF-01, D-WF-02): cada transición de
 * `technical_status`/`commercial_status` (approveTechnical/rejectTechnical/
 * approveCommercial/rejectCommercial/quote/negotiate/cancel) resuelve el
 * workflow vigente para `organization_id` (el Gestor evaluador) vía
 * `Workflow::resolveFor('TREATMENT', ...)` y exige que exista una
 * `workflow_transition` real desde el código actual hacia el destino --
 * las validaciones de estado YA existentes en cada método (`!== 'PENDING'`,
 * `assertCommercialNotFinal()`, etc.) se CONSERVAN tal cual (no se migran a
 * `workflow_transition_rules` en este lote, decisión explícita: para las 17
 * transiciones del workflow BASE no hay reglas más allá de las que ya vive
 * el controller -- ver docblock de `WorkflowSeeder`) y siguen siendo la
 * PRIMERA barrera; el motor de Workflow es una segunda capa que además
 * permite que un Gestor con workflow personalizado (`workflow_service_bindings`)
 * quite/agregue transiciones sin tocar código.
 */
class WasteTreatmentApprovalController extends Controller
{
    use LogsSecurityEvents;

    private const TERMINAL_COMMERCIAL_STATUSES = ['APPROVED', 'REJECTED', 'CANCELLED'];

    /**
     * GET /admin/treatment-approvals -- listado GENERAL desde la
     * perspectiva del Gestor. Mismo criterio de acceso dual dentro del eje
     * Gestor (`organization_id`) que el resto del proyecto: platform staff
     * ve todas, un Gestor solo las suyas.
     *
     * Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
     * reales, 2026-08-09): para un actor NO platform-staff, TODAS las filas
     * devueltas tienen `organization_id === actor` por el scoping de arriba
     * -- es decir, el actor es SIEMPRE el Gestor evaluador de cada fila que
     * ve aquí (nunca el dueño del residuo ni el Subgestor que reenvió, esos
     * casos no pasan este filtro). Por eso el ocultamiento de
     * `waste.organization` (ver `maskForwardedWasteOrganization()`) se
     * aplica sin distinción adicional cuando `forwarded_by_organization_id`
     * no es NULL -- el dato NO se borra de la base de datos, solo se omite
     * de esta respuesta JSON.
     */
    public function index(Request $request)
    {
        Gate::authorize('viewAny', WasteTreatmentApproval::class);
        $actor = $request->user();

        // Spec 017 (T020, aclaración 6): "Esperando mi decisión".
        // Spec 017 (T027): `perspective=owner` deja solo las filas que el
        // actor ve como dueño del residuo (organización con dos perspectivas).
        $request->validate([
            'awaiting' => ['sometimes', 'string', 'in:me'],
            'perspective' => ['sometimes', 'string', 'in:owner'],
            // Hallazgo #7 (revisión T033): tope de página.
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $awaitingMe = $request->input('awaiting') === 'me' && ! $actor->isPlatformStaff() && $actor->tenantOrganization !== null;
        $ownerPerspective = $request->input('perspective') === 'owner' && ! $actor->isPlatformStaff() && $actor->tenant_organization_id !== null;

        $search = $request->input('search');
        $technicalStatus = $request->input('technical_status');
        $commercialStatus = $request->input('commercial_status');
        $wasteId = $request->input('waste_id');

        $tenantId = $actor->tenant_organization_id;

        // Lado evaluador de la fila: Gestor, o Subgestor que reenvió o
        // registró por delegación (spec 008, T029/F1).
        $evaluatorSide = fn ($query) => $query
            ->where('organization_id', $tenantId)
            ->orWhere('forwarded_by_organization_id', $tenantId)
            ->orWhere('delegated_by_organization_id', $tenantId);

        // Decisión del usuario 2026-11-06: el Generador también ve aquí las
        // evaluaciones de los residuos de SU organización (proyectadas con la
        // máscara del Generador). Una fila en la que además es evaluador se
        // ve como evaluador (GESTOR > INTERMEDIARY > OWNER).
        // `IS DISTINCT FROM`: las columnas del intermediario suelen ser NULL y
        // un NOT (... OR NULL) descartaría la fila.
        $ownerOnly = fn ($query) => $query->ownedOnlyBy((int) $tenantId);

        $approvals = WasteTreatmentApproval::query()
            ->when(! $actor->isPlatformStaff(), fn ($query) => $query->where(fn ($query) => $query
                ->where(fn ($query) => $evaluatorSide($query))
                ->orWhereHas('waste', fn ($query) => $query->where('organization_id', $tenantId))))
            // Spec 017 (T020): sobre el alcance del listado; el staff lo ignora.
            ->when($awaitingMe, fn ($query) => $query->awaitingTechnicalResponseBy($actor->tenantOrganization))
            ->when($ownerPerspective, fn ($query) => $query->where(fn ($query) => $ownerOnly($query)))
            ->when($search, function ($query) use ($search) {
                $query->whereHas('waste', function ($query) use ($search) {
                    $query->where('name', 'ILIKE', "%{$search}%")->orWhere('code', 'ILIKE', "%{$search}%");
                });
            })
            // Para las filas del Generador, los filtros de estado usan lo que
            // él ve: la técnica combinada y la comercial de su contraparte.
            ->when($technicalStatus, fn ($query) => $actor->isPlatformStaff()
                ? $query->technicalStatusCode($technicalStatus)
                : $query->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where(fn ($query) => $evaluatorSide($query))->technicalStatusCode($technicalStatus))
                    ->orWhere(fn ($query) => $ownerOnly($query)->ownerTechnicalStatusCode($technicalStatus))))
            ->when($commercialStatus, fn ($query) => $actor->isPlatformStaff()
                ? $query->commercialStatusCode($commercialStatus)
                : $query->where(fn ($query) => $query
                    ->where(fn ($query) => $query->where(fn ($query) => $evaluatorSide($query))->commercialStatusCode($commercialStatus))
                    ->orWhere(fn ($query) => $ownerOnly($query)->ownerCommercialStatusCode($commercialStatus))))
            ->when($wasteId, fn ($query) => $query->where('waste_id', $wasteId))
            ->with([
                'organization:id,legal_name',
                'waste:id,name,code,organization_id,status',
                'waste.organization:id,legal_name',
                'forwardedByOrganization:id,legal_name',
                // Proyección del Generador sin una consulta por fila.
                'delegatedByOrganization:id,legal_name',
                'branchTreatment:id,operational_name,branch_id,treatment_id',
                'branchTreatment.treatment:id,name',
            ])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        $presenter = new TreatmentApprovalPresenter;

        $approvals->getCollection()->each(function (WasteTreatmentApproval $approval) use ($actor, $presenter) {
            // El Generador queda oculto solo para el Gestor evaluador.
            if (! $actor->isPlatformStaff() && $approval->organization_id === $actor->tenant_organization_id) {
                $this->maskForwardedWasteOrganization($approval);
            }

            // Spec 008 (T018/T025): capacidades y campos por perspectiva.
            $presenter->present($approval, $actor);
            $approval->setAttribute('viewer_perspective', $presenter->viewerPerspective($approval, $actor));
        });

        return response()->json($approvals);
    }

    /**
     * GET /admin/treatment-approvals/{treatmentApproval} -- ahora TRES lados
     * de la relación pueden ver el detalle (Gestor evaluador, dueño del
     * residuo, y -- cadena Generador -> Subgestor -> Gestor, 2026-08-09 --
     * el Subgestor que reenvió), ninguno puede editar el lado ajeno (ver
     * update()/las transiciones).
     */
    public function show(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('view', $treatmentApproval);

        $treatmentApproval->load([
            'organization:id,legal_name',
            'waste:id,name,code,organization_id,status',
            'waste.organization:id,legal_name',
            'forwardedByOrganization:id,legal_name',
            'delegatedByOrganization:id,legal_name',
            // El Gestor evaluador (dueño de organization_id de esta fila) NO
            // tiene acceso directo a GET /admin/wastes/{id} -- WastePolicy::view()
            // lo bloquea correctamente para quien no es dueño del residuo ni
            // platform staff. Esta es la ÚNICA vía autorizada para que vea QUÉ
            // está evaluando (corrientes Y/A, códigos UN, características de
            // peligrosidad del residuo referenciado).
            'waste.wasteStreamAssignments.wasteStream',
            'waste.wasteUnCodes.unCode',
            'waste.wasteHazardCharacteristics.hazardCharacteristic',
            'branchTreatment.treatment',
            'branchTreatment.branch:id,name',
            'technicalApprovedBy:id,username',
            'commercialApprovedBy:id,username',
        ]);

        // Ocultamiento SOLO para el Gestor evaluador viendo una evaluación
        // que le llegó vía reenvío de un Subgestor -- ni el dueño del
        // residuo ni el propio Subgestor (que ya conoce ambas identidades)
        // se ven afectados por esta rama.
        if (! $request->user()->isPlatformStaff() && $treatmentApproval->organization_id === $request->user()->tenant_organization_id) {
            $this->maskForwardedWasteOrganization($treatmentApproval);
        }

        // Spec 006 (FR-013) y spec 008 (R6): al Generador dueño no se le
        // muestra el Gestor de una cadena; al Subgestor y al Gestor, sus
        // capacidades y sus campos (T018/T025).
        (new TreatmentApprovalPresenter)->present($treatmentApproval, $request->user());

        return response()->json(['treatment_approval' => $treatmentApproval]);
    }

    /**
     * Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
     * reales, 2026-08-09): cuando la fila tiene `forwarded_by_organization_id`
     * (ruta indirecta), oculta la relación `waste.organization` YA CARGADA
     * en memoria -- el dato sigue intacto en base de datos
     * (`waste.organization_id` no cambia), esto es puramente una proyección
     * condicional de la respuesta JSON. Sin efecto si la ruta fue directa
     * (`forwarded_by_organization_id` NULL, comportamiento sin cambios).
     */
    private function maskForwardedWasteOrganization(WasteTreatmentApproval $approval): void
    {
        if ($approval->forwarded_by_organization_id !== null) {
            $approval->waste?->setRelation('organization', null);
        }
    }

    /**
     * Spec 008 (R4): grupos de términos por dueño. Cada grupo se edita con
     * su política y queda bloqueado cuando su eje está en un estado final.
     */
    private const TECHNICAL_TERMS = [
        'requires_lab_analysis', 'requires_sds', 'requires_special_transport', 'requires_special_ppe',
        'restrictions', 'technical_notes', 'detailed_notes',
    ];

    private const COMMERCIAL_TERMS = [
        'unit_price', 'currency', 'billing_unit', 'minimum_quantity', 'maximum_quantity',
        'commercial_notes', 'valid_from', 'valid_until',
    ];

    private const INTERMEDIARY_COMMERCIAL_TERMS = [
        'intermediary_unit_price', 'intermediary_currency', 'intermediary_billing_unit', 'intermediary_commercial_notes',
    ];

    /**
     * PUT /admin/treatment-approvals/{treatmentApproval} -- spec 008 (R4,
     * contracts/api.md): los campos se agrupan por dueño y cada grupo exige su
     * política -- técnicos: `evaluateTechnical`; comerciales del Gestor:
     * `evaluateCommercial`; comerciales del Subgestor:
     * `evaluateIntermediaryCommercial`. Un pedido mixto exige todas. 422 si
     * el eje del grupo está en un estado final. El dueño del residuo nunca
     * pasa ninguna.
     *
     * Revisión T031 (B1): `treatment_approvals.update` YA NO gobierna la
     * edición de términos de una evaluación -- el permiso es el del eje
     * (evaluar para lo técnico, aprobar para lo comercial). La política
     * `WasteTreatmentApprovalPolicy::update()` queda sin uso.
     */
    public function update(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        $groups = [
            'evaluateTechnical' => self::TECHNICAL_TERMS,
            'evaluateCommercial' => self::COMMERCIAL_TERMS,
            'evaluateIntermediaryCommercial' => self::INTERMEDIARY_COMMERCIAL_TERMS,
        ];

        $touched = array_filter($groups, fn (array $fields) => $request->hasAny($fields));

        if ($touched === []) {
            abort_unless(
                collect(array_keys($groups))->contains(fn (string $ability) => Gate::allows($ability, $treatmentApproval)),
                403,
                'No tiene permiso para modificar esta evaluación.',
            );
        }

        foreach (array_keys($touched) as $ability) {
            Gate::authorize($ability, $treatmentApproval);
            $this->assertChainLinksActive(
                $request, $treatmentApproval,
                $ability === 'evaluateIntermediaryCommercial' ? CommercialCounterpartyService::SIDE_INTERMEDIARY : CommercialCounterpartyService::SIDE_GESTOR,
            );
        }

        $data = $request->validate($this->validationRules());

        // Revisión de seguridad (2026-11-06): cierre por defecto -- un campo
        // validado fuera de los grupos autorizados no se guarda nunca.
        $this->assertEveryFieldAuthorized($data, array_keys($touched));

        $this->assertTermGroupsOpen($treatmentApproval, array_keys($touched));

        $treatmentApproval->fill($data);
        $treatmentApproval->save();

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_UPDATED', 'SUCCESS',
            "Evaluación de tratamiento '{$treatmentApproval->id}' modificada.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return $this->respondWith($request, $treatmentApproval, ['organization:id,legal_name', 'branchTreatment.treatment']);
    }

    /**
     * Spec 008 (R4) -- revisión de seguridad automática (Medio, 2026-11-06):
     * el control por grupos cierra por defecto. Cada clave validada tiene que
     * pertenecer a un grupo cuya política ya se autorizó; si alguna queda
     * fuera (p. ej. una regla nueva en `validationRules()` sin grupo), 403 y
     * no se guarda nada.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $authorizedAbilities
     */
    private function assertEveryFieldAuthorized(array $data, array $authorizedAbilities): void
    {
        $groups = [
            'evaluateTechnical' => self::TECHNICAL_TERMS,
            'evaluateCommercial' => self::COMMERCIAL_TERMS,
            'evaluateIntermediaryCommercial' => self::INTERMEDIARY_COMMERCIAL_TERMS,
        ];

        $allowed = array_merge(...array_values(array_intersect_key($groups, array_flip($authorizedAbilities))), ...[[]]);

        abort_if(
            array_diff(array_keys($data), $allowed) !== [],
            403,
            'No tiene permiso para modificar alguno de los campos enviados.',
        );
    }

    /**
     * @param  list<string>  $abilities
     */
    private function assertTermGroupsOpen(WasteTreatmentApproval $treatmentApproval, array $abilities): void
    {
        if (in_array('evaluateTechnical', $abilities, true) && $treatmentApproval->technical_status !== 'PENDING') {
            throw ValidationException::withMessages([
                'technical_status' => ['La evaluación técnica ya se resolvió: sus términos no se pueden modificar.'],
            ]);
        }

        if (in_array('evaluateCommercial', $abilities, true)) {
            $this->assertCommercialNotFinal($treatmentApproval);
        }

        if (in_array('evaluateIntermediaryCommercial', $abilities, true)
            && in_array($treatmentApproval->intermediary_commercial_status, self::TERMINAL_COMMERCIAL_STATUSES, true)) {
            throw ValidationException::withMessages([
                'intermediary_commercial_status' => ['La evaluación comercial del Subgestor ya se encuentra en un estado final.'],
            ]);
        }
    }

    /**
     * POST .../approve-technical -- PENDING -> APPROVED.
     *
     * `RESTRICTED` ("Aprobado con Restricciones") se RETIRÓ el 2026-08-18 por
     * decisión del usuario, para consultarlo con los stakeholders antes de
     * reintroducirlo. Antes este método lo producía AUTOMÁTICAMENTE en cuanto
     * el body traía `restrictions` no vacío, y ese estado no contaba como
     * tratamiento viable en la mitad del sistema. Aprobar es aprobar: las
     * restricciones siguen siendo un TÉRMINO editable (`update()`).
     *
     * Spec 008: directa -> residuo APR (FR-001); con Subgestor -> CLS y correo
     * al Subgestor (FR-002, R8). Revisión de seguridad T031: M2 (residuo en
     * BR/SUS -> 422) y M3 (estado revalidado con la fila bloqueada).
     */
    public function approveTechnical(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        // Spec 008 (R4, FR-011): técnica del Gestor, permiso de evaluar.
        Gate::authorize('evaluateTechnical', $treatmentApproval);
        $this->assertChainLinksActive($request, $treatmentApproval, CommercialCounterpartyService::SIDE_GESTOR);

        DB::transaction(function () use ($request, $treatmentApproval) {
            $this->lockForTransition($treatmentApproval);

            if ($treatmentApproval->technical_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'technical_status' => ['Solo se puede aprobar técnicamente una evaluación en estado Pendiente.'],
                ]);
            }

            $transition = $this->resolveWorkflowTransition($treatmentApproval, 'TECH_PENDING', 'TECH_APPROVED');
            $this->assertActorAuthorizedForTransition($request->user(), $transition);

            $treatmentApproval->forceFill([
                'technical_status' => 'APPROVED',
                'technical_approved_at' => now(),
                'technical_approved_by' => $request->user()->id,
            ])->save();

            $this->logWorkflowTransition(
                $request, $treatmentApproval, 'TECH_PENDING', 'TECH_APPROVED',
                'WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED', 'Evaluación técnica resuelta como APPROVED',
            );

            $this->logSecurityEvent(
                $request, 'WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED', 'SUCCESS',
                "Evaluación técnica '{$treatmentApproval->id}' resuelta como 'APPROVED'.", $request->user(),
                ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
            );

            // Spec 008 (R2): directa -> APR (FR-001); con Subgestor -> CLS a la
            // espera de su aprobación técnica (FR-002). Sin "Aprobar Residuo".
            app(WasteEvaluationStatusService::class)->syncAfterTechnicalChange($request, $request->user(), $treatmentApproval);
        });

        $this->notifyIntermediaryTechnicalPending($treatmentApproval);

        return $this->respondWith($request, $treatmentApproval);
    }

    /**
     * Spec 008 (R8): en una cadena, tras la técnica del Gestor, avisa al
     * Subgestor que le toca su aprobación técnica. Después de confirmar la
     * transacción, como los correos de la spec 006.
     */
    private function notifyIntermediaryTechnicalPending(WasteTreatmentApproval $treatmentApproval): void
    {
        $treatmentApproval->refresh();

        if (! $treatmentApproval->hasIntermediary() || $treatmentApproval->intermediary_technical_status !== 'PENDING') {
            return;
        }

        $treatmentApproval->loadMissing(['waste', 'organization:id,legal_name', 'branchTreatment.treatment:id,name']);

        if ($treatmentApproval->waste === null) {
            return;
        }

        OrganizationNotifier::notify(
            $treatmentApproval->intermediaryOrganizationId(),
            'treatment_approvals.evaluate',
            new WasteIntermediaryTechnicalPendingNotification(
                $treatmentApproval->waste,
                $treatmentApproval->organization?->legal_name ?? 'El Gestor',
                $treatmentApproval->branchTreatment?->treatment?->name,
                $treatmentApproval,
            ),
        );
    }

    /**
     * POST .../reject-technical -- PENDING -> REJECTED. Requiere
     * `technical_notes`. Vuelve a DECLARADO (no a Borrador) solo si no queda
     * trabajo de evaluación activo ni un tratamiento viable (spec 006 R4,
     * spec 008 R2).
     */
    public function rejectTechnical(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        // Spec 008 (R4, FR-011): técnica del Gestor, permiso de evaluar.
        Gate::authorize('evaluateTechnical', $treatmentApproval);

        $this->assertChainLinksActive($request, $treatmentApproval, CommercialCounterpartyService::SIDE_GESTOR);

        $data = $request->validate([
            'technical_notes' => ['required', 'string', 'max:1000'],
        ]);

        DB::transaction(function () use ($request, $treatmentApproval, $data) {
            $this->lockForTransition($treatmentApproval);

            if ($treatmentApproval->technical_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'technical_status' => ['Solo se puede rechazar técnicamente una evaluación en estado Pendiente.'],
                ]);
            }

            $transition = $this->resolveWorkflowTransition($treatmentApproval, 'TECH_PENDING', 'TECH_REJECTED');
            $this->assertActorAuthorizedForTransition($request->user(), $transition);

            $treatmentApproval->forceFill([
                'technical_status' => 'REJECTED',
                'technical_notes' => $data['technical_notes'],
            ])->save();

            $this->logWorkflowTransition(
                $request, $treatmentApproval, 'TECH_PENDING', 'TECH_REJECTED',
                'WASTE_TREATMENT_APPROVAL_TECHNICAL_REJECTED', 'Evaluación técnica rechazada',
            );

            $this->logSecurityEvent(
                $request, 'WASTE_TREATMENT_APPROVAL_TECHNICAL_REJECTED', 'SUCCESS',
                "Evaluación técnica '{$treatmentApproval->id}' rechazada: {$data['technical_notes']}", $request->user(),
                ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
            );

            app(WasteEvaluationStatusService::class)->syncAfterTechnicalChange($request, $request->user(), $treatmentApproval);
        });

        return $this->respondWith($request, $treatmentApproval);
    }

    /**
     * POST .../approve-commercial -- -> APPROVED. Exige que el eje comercial
     * NO esté ya en un estado final. Spec 008 (FR-009): ya no exige precio.
     */
    public function approveCommercial(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionGestorCommercial(
            $request, $treatmentApproval, 'APPROVED',
            'WASTE_TREATMENT_APPROVAL_COMMERCIAL_APPROVED', 'Evaluación comercial aprobada', 'aprobada',
        );
    }

    /**
     * POST .../reject-commercial -- -> REJECTED. El motivo es obligatorio,
     * por simetría con el rechazo técnico.
     */
    public function rejectCommercial(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionGestorCommercial(
            $request, $treatmentApproval, 'REJECTED',
            'WASTE_TREATMENT_APPROVAL_COMMERCIAL_REJECTED', 'Evaluación comercial rechazada', 'rechazada',
        );
    }

    /** POST .../quote -- DRAFT -> QUOTED. */
    public function quote(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionGestorCommercial(
            $request, $treatmentApproval, 'QUOTED',
            'WASTE_TREATMENT_APPROVAL_QUOTED', 'Evaluación comercial cotizada', 'cotizada',
        );
    }

    /** POST .../negotiate -- -> NEGOTIATING. */
    public function negotiate(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionGestorCommercial(
            $request, $treatmentApproval, 'NEGOTIATING',
            'WASTE_TREATMENT_APPROVAL_NEGOTIATING', 'Evaluación comercial en negociación', 'en negociación',
        );
    }

    /** POST .../cancel -- -> CANCELLED (desde cualquier estado salvo CANCELLED). */
    public function cancel(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionGestorCommercial(
            $request, $treatmentApproval, 'CANCELLED',
            'WASTE_TREATMENT_APPROVAL_CANCELLED', 'Evaluación comercial cancelada', 'cancelada',
        );
    }

    /**
     * Una transición del registro comercial del GESTOR. Spec 008 (R4, FR-011):
     * permiso de aprobar en la organización evaluadora; sin efecto en el
     * residuo (FR-010). Revisión T031: residuo en BR/SUS -> 422 (M2) y estado
     * revalidado con la fila bloqueada, dentro de una transacción (M3).
     */
    private function transitionGestorCommercial(Request $request, WasteTreatmentApproval $treatmentApproval, string $toStatus, string $eventCode, string $eventName, string $verb)
    {
        Gate::authorize('evaluateCommercial', $treatmentApproval);
        $this->assertChainLinksActive($request, $treatmentApproval, CommercialCounterpartyService::SIDE_GESTOR);

        $data = $toStatus === 'REJECTED'
            ? $request->validate(['commercial_notes' => ['required', 'string', 'max:1000']])
            : [];

        DB::transaction(function () use ($request, $treatmentApproval, $toStatus, $eventCode, $eventName, $verb, $data) {
            $this->lockForTransition($treatmentApproval);

            $fromStatus = $treatmentApproval->commercial_status;

            if ($toStatus === 'QUOTED' && $fromStatus !== 'DRAFT') {
                throw ValidationException::withMessages([
                    'commercial_status' => ['Solo se puede cotizar una evaluación en estado Borrador.'],
                ]);
            }

            if ($toStatus === 'CANCELLED' && $fromStatus === 'CANCELLED') {
                throw ValidationException::withMessages([
                    'commercial_status' => ['La evaluación comercial ya está cancelada.'],
                ]);
            }

            if (in_array($toStatus, ['APPROVED', 'REJECTED', 'NEGOTIATING'], true)) {
                $this->assertCommercialNotFinal($treatmentApproval);
            }

            $transition = $this->resolveWorkflowTransition($treatmentApproval, "COM_{$fromStatus}", "COM_{$toStatus}");
            $this->assertActorAuthorizedForTransition($request->user(), $transition);

            $attributes = ['commercial_status' => $toStatus];

            if ($toStatus === 'APPROVED') {
                $attributes['commercial_approved_at'] = now();
                $attributes['commercial_approved_by'] = $request->user()->id;
            }

            if ($toStatus === 'REJECTED') {
                $attributes['commercial_notes'] = $data['commercial_notes'];
            }

            $treatmentApproval->forceFill($attributes)->save();

            $this->logWorkflowTransition($request, $treatmentApproval, "COM_{$fromStatus}", "COM_{$toStatus}", $eventCode, $eventName);

            $this->logSecurityEvent(
                $request, $eventCode, 'SUCCESS',
                "Evaluación comercial '{$treatmentApproval->id}' {$verb}.", $request->user(),
                ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
            );
        });

        return $this->respondWith($request, $treatmentApproval);
    }

    /**
     * POST .../intermediary/approve-technical -- spec 008 (FR-002, FR-003):
     * aprobación técnica del SUBGESTOR, solo después de la del Gestor. Deja
     * el residuo Aprobado (R2).
     */
    public function approveIntermediaryTechnical(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionIntermediaryTechnical(
            $request, $treatmentApproval, 'APPROVED', null,
            'WASTE_TREATMENT_APPROVAL_SUB_TECH_APPROVED', 'Aprobación técnica del Subgestor',
        );
    }

    /**
     * POST .../intermediary/reject-technical -- spec 008 (FR-004): rechazo
     * técnico del SUBGESTOR, con motivo obligatorio. La evaluación deja de
     * ser viable y el residuo vuelve a Declarado si queda ocioso.
     */
    public function rejectIntermediaryTechnical(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        $this->authorizeIntermediaryAction($request, $treatmentApproval, 'treatment_approvals.evaluate');

        $data = $request->validate([
            'notes' => ['required', 'string', 'max:1000'],
        ]);

        return $this->transitionIntermediaryTechnical(
            $request, $treatmentApproval, 'REJECTED', $data['notes'],
            'WASTE_TREATMENT_APPROVAL_SUB_TECH_REJECTED', 'Rechazo técnico del Subgestor',
        );
    }

    /**
     * Técnica del Subgestor (spec 008, R2/R4): workflow de la organización
     * intermediaria, estado revalidado con la fila bloqueada (T031 M3) y la
     * regla del residuo.
     */
    private function transitionIntermediaryTechnical(Request $request, WasteTreatmentApproval $treatmentApproval, string $toStatus, ?string $notes, string $eventCode, string $eventName)
    {
        $this->authorizeIntermediaryAction($request, $treatmentApproval, 'treatment_approvals.evaluate');

        DB::transaction(function () use ($request, $treatmentApproval, $toStatus, $notes, $eventCode, $eventName) {
            $this->lockForTransition($treatmentApproval);
            $this->assertIntermediaryTechnicalOpen($treatmentApproval, $toStatus === 'APPROVED' ? 'aprobar' : 'rechazar');

            $intermediaryId = $treatmentApproval->intermediaryOrganizationId();
            $transition = $this->resolveWorkflowTransition($treatmentApproval, 'TECH_PENDING', "TECH_{$toStatus}", $intermediaryId);
            $this->assertActorAuthorizedForTransition($request->user(), $transition);

            $attributes = ['intermediary_technical_status' => $toStatus];

            if ($toStatus === 'APPROVED') {
                $attributes['intermediary_technical_approved_at'] = now();
                $attributes['intermediary_technical_approved_by'] = $request->user()->id;
            } else {
                $attributes['intermediary_technical_notes'] = $notes;
            }

            $treatmentApproval->forceFill($attributes)->save();

            $this->logWorkflowTransition($request, $treatmentApproval, 'TECH_PENDING', "TECH_{$toStatus}", $eventCode, $eventName, $intermediaryId);

            $this->logSecurityEvent(
                $request, $eventCode, 'SUCCESS',
                "{$eventName} sobre la evaluación '{$treatmentApproval->id}'".($notes !== null ? ": {$notes}" : '.'), $request->user(),
                ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $intermediaryId],
            );

            app(WasteEvaluationStatusService::class)->syncAfterTechnicalChange($request, $request->user(), $treatmentApproval);
        });

        return $this->respondWith($request, $treatmentApproval);
    }

    /** POST .../intermediary/quote -- spec 008 (FR-008): comercial del Subgestor, DRAFT -> QUOTED. */
    public function quoteIntermediary(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionIntermediaryCommercial($request, $treatmentApproval, 'QUOTED', 'WASTE_TREATMENT_APPROVAL_SUB_QUOTED', 'Comercial del Subgestor cotizada');
    }

    /** POST .../intermediary/negotiate -- spec 008 (FR-008): -> NEGOTIATING. */
    public function negotiateIntermediary(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionIntermediaryCommercial($request, $treatmentApproval, 'NEGOTIATING', 'WASTE_TREATMENT_APPROVAL_SUB_NEGOTIATING', 'Comercial del Subgestor en negociación');
    }

    /** POST .../intermediary/approve-commercial -- spec 008 (FR-008, FR-009): -> APPROVED, precio opcional. */
    public function approveIntermediaryCommercial(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionIntermediaryCommercial($request, $treatmentApproval, 'APPROVED', 'WASTE_TREATMENT_APPROVAL_SUB_COM_APPROVED', 'Comercial del Subgestor aprobada');
    }

    /** POST .../intermediary/reject-commercial -- spec 008 (FR-008): -> REJECTED, con `notes` obligatorio. */
    public function rejectIntermediaryCommercial(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionIntermediaryCommercial($request, $treatmentApproval, 'REJECTED', 'WASTE_TREATMENT_APPROVAL_SUB_COM_REJECTED', 'Comercial del Subgestor rechazada');
    }

    /** POST .../intermediary/cancel -- spec 008 (FR-008): -> CANCELLED. */
    public function cancelIntermediary(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        return $this->transitionIntermediaryCommercial($request, $treatmentApproval, 'CANCELLED', 'WASTE_TREATMENT_APPROVAL_SUB_CANCELLED', 'Comercial del Subgestor cancelada');
    }

    /**
     * Spec 008 (R4, FR-008..FR-010): una transición del registro comercial
     * del Subgestor. Mismas reglas de estado que las del Gestor (`quote` solo
     * desde DRAFT, `cancel` desde cualquiera salvo CANCELLED, el resto no
     * desde un estado final), workflow de la organización intermediaria y
     * NINGÚN efecto en el residuo. T031 M3: dentro de una transacción, con el
     * estado revalidado sobre la fila bloqueada.
     */
    private function transitionIntermediaryCommercial(Request $request, WasteTreatmentApproval $treatmentApproval, string $toStatus, string $eventCode, string $eventName)
    {
        $this->authorizeIntermediaryAction($request, $treatmentApproval, 'treatment_approvals.approve');

        $data = $toStatus === 'REJECTED'
            ? $request->validate(['notes' => ['required', 'string', 'max:1000']])
            : [];

        DB::transaction(function () use ($request, $treatmentApproval, $toStatus, $eventCode, $eventName, $data) {
            $this->lockForTransition($treatmentApproval);

            $fromStatus = $treatmentApproval->intermediary_commercial_status;
            $allowed = match ($toStatus) {
                'QUOTED' => $fromStatus === 'DRAFT',
                'CANCELLED' => $fromStatus !== 'CANCELLED',
                default => ! in_array($fromStatus, self::TERMINAL_COMMERCIAL_STATUSES, true),
            };

            if (! $allowed) {
                throw ValidationException::withMessages([
                    'intermediary_commercial_status' => ['La evaluación comercial del Subgestor no admite esta acción en su estado actual.'],
                ]);
            }

            $intermediaryId = $treatmentApproval->intermediaryOrganizationId();
            $transition = $this->resolveWorkflowTransition($treatmentApproval, "COM_{$fromStatus}", "COM_{$toStatus}", $intermediaryId);
            $this->assertActorAuthorizedForTransition($request->user(), $transition);

            $attributes = ['intermediary_commercial_status' => $toStatus];

            if ($toStatus === 'APPROVED') {
                $attributes['intermediary_commercial_approved_at'] = now();
                $attributes['intermediary_commercial_approved_by'] = $request->user()->id;
            }

            if ($toStatus === 'REJECTED') {
                $attributes['intermediary_commercial_notes'] = $data['notes'];
            }

            $treatmentApproval->forceFill($attributes)->save();

            $this->logWorkflowTransition($request, $treatmentApproval, "COM_{$fromStatus}", "COM_{$toStatus}", $eventCode, $eventName, $intermediaryId);

            $this->logSecurityEvent(
                $request, $eventCode, 'SUCCESS',
                "{$eventName} en la evaluación '{$treatmentApproval->id}'.", $request->user(),
                ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $intermediaryId],
            );
        });

        return $this->respondWith($request, $treatmentApproval);
    }

    /**
     * Spec 008 (contracts/api.md): 403 si el actor no es la organización
     * intermediaria (o EcoLink) con el permiso; 422 si la evaluación no tiene
     * intermediario o el residuo está en Borrador o Suspendido (spec 006).
     */
    private function authorizeIntermediaryAction(Request $request, WasteTreatmentApproval $treatmentApproval, string $permission): void
    {
        abort_unless(
            Gate::allows('actsAsIntermediary', [$treatmentApproval, $permission]),
            403,
            'Solo el Subgestor de esta evaluación puede ejecutar esta acción.',
        );

        if (! $treatmentApproval->hasIntermediary()) {
            throw ValidationException::withMessages([
                'intermediary' => ['Esta evaluación no pasó por un Subgestor.'],
            ]);
        }

        $this->assertWasteOpen($treatmentApproval);
        $this->assertChainLinksActive($request, $treatmentApproval, CommercialCounterpartyService::SIDE_INTERMEDIARY);
    }

    /**
     * Decisión del usuario 2026-11-06 (revisión T031 B2): sin el vínculo
     * comercial activo que sustenta la cadena, la evaluación queda congelada
     * para el Gestor y el Subgestor. EcoLink queda exento.
     */
    private function assertChainLinksActive(Request $request, WasteTreatmentApproval $treatmentApproval, string $side): void
    {
        if ($request->user()->isPlatformStaff()) {
            return;
        }

        if (! (new CommercialCounterpartyService)->chainLinksActive($treatmentApproval, $side)) {
            throw ValidationException::withMessages([
                'relationship' => ['El vínculo comercial que sustenta esta evaluación ya no está activo: la evaluación queda congelada.'],
            ]);
        }
    }

    /**
     * Spec 006 / spec 008 (Edge Cases; T031 M2): un residuo en Borrador o
     * Suspendido no admite acciones técnicas ni comerciales, del Gestor ni
     * del Subgestor.
     */
    private function assertWasteOpen(WasteTreatmentApproval $treatmentApproval): void
    {
        if (in_array($treatmentApproval->waste?->status, [Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED], true)) {
            throw ValidationException::withMessages([
                'waste' => ['El residuo está en Borrador o Suspendido: no admite acciones de evaluación.'],
            ]);
        }
    }

    /** Spec 008 (FR-003): la técnica del Gestor aprobada y la del Subgestor pendiente. */
    private function assertIntermediaryTechnicalOpen(WasteTreatmentApproval $treatmentApproval, string $verb): void
    {
        if ($treatmentApproval->technical_status !== 'APPROVED') {
            throw ValidationException::withMessages([
                'technical_status' => ['Falta la aprobación técnica del Gestor: el Subgestor decide después.'],
            ]);
        }

        if ($treatmentApproval->intermediary_technical_status !== 'PENDING') {
            throw ValidationException::withMessages([
                'intermediary_technical_status' => ["Solo se puede {$verb} la aprobación técnica del Subgestor en estado Pendiente."],
            ]);
        }
    }

    /**
     * Spec 006, T029b M5: el residuo se bloquea antes que la evaluación
     * (orden residuo -> solicitudes/evaluaciones). La relación queda apuntando
     * a la fila bloqueada, que es la que lee `syncAfterTechnicalChange()`.
     */
    private function lockWasteOf(WasteTreatmentApproval $treatmentApproval): ?Waste
    {
        $lockedWaste = $treatmentApproval->waste_id !== null
            ? Waste::query()->lockForUpdate()->find($treatmentApproval->waste_id)
            : null;

        $treatmentApproval->setRelation('waste', $lockedWaste);

        return $lockedWaste;
    }

    /**
     * Revisión de seguridad T031 (M3, carreras): dentro de la transacción,
     * bloquea el residuo y DESPUÉS la evaluación, y recarga en memoria sus
     * columnas desde la fila bloqueada. Las validaciones de estado que siguen
     * leen así el estado real, no el que cargó el binding de la ruta. Revalida
     * también el residuo bloqueado (M2).
     */
    private function lockForTransition(WasteTreatmentApproval $treatmentApproval): void
    {
        $this->lockWasteOf($treatmentApproval);

        $locked = WasteTreatmentApproval::query()->lockForUpdate()->findOrFail($treatmentApproval->id);
        $treatmentApproval->setRawAttributes($locked->getAttributes(), true);

        $this->assertWasteOpen($treatmentApproval);
    }

    /**
     * Revisión de seguridad T031 (A1): toda respuesta de una evaluación pasa
     * por el presentador -- `can_*`, campos `intermediary_*` solo para el
     * Subgestor y EcoLink, máscara para el Generador.
     *
     * @param  list<string>  $relations
     */
    private function respondWith(Request $request, WasteTreatmentApproval $treatmentApproval, array $relations = [])
    {
        $fresh = $treatmentApproval->fresh($relations);
        (new TreatmentApprovalPresenter)->present($fresh, $request->user());

        return response()->json(['treatment_approval' => $fresh]);
    }

    /**
     * GET /admin/wastes/{waste}/treatment-approvals -- visible para el
     * dueño del residuo (ve TODAS las que él generó, de cualquier Gestor),
     * cada Gestor solo ve LA SUYA dentro de esa lista si no es el dueño del
     * residuo, y -- cadena Generador -> Subgestor -> Gestor, confirmado por
     * stakeholders reales 2026-08-09 -- un Subgestor autorizado
     * (`Waste::isForwardableBySubgestor()`) ve SOLO las que él mismo
     * reenvió (no las que el propio Generador haya solicitado directamente
     * a otro Gestor, ni las de otro Subgestor). Sin ocultamiento de
     * `waste.organization` en este endpoint -- nunca se expuso aquí (el
     * `waste` ya es el contexto de la propia pantalla que lo llama).
     */
    public function indexForWaste(Request $request, Waste $waste)
    {
        abort_unless($request->user()->hasPermission('treatment_approvals.read'), 403, 'No tiene permiso para consultar evaluaciones de tratamiento.');

        $actor = $request->user();
        $isWasteOwnerSide = $waste->isAccessibleBy($actor);
        $isForwardingSubgestor = ! $isWasteOwnerSide && $waste->isForwardableBySubgestor($actor);
        // Corrección del modelo de negocio, 2026-08-12: un Gestor con
        // relación activa tiene la MISMA visibilidad directa que ya tenía el
        // Subgestor reenviando -- puede navegar las evaluaciones existentes
        // de este residuo SIN necesitar tener ya una propia (para decidir si
        // ofrecer su tratamiento tiene sentido, ej. si ya hay una aprobada).
        $isOfferingGestor = ! $isWasteOwnerSide && ! $isForwardingSubgestor && $waste->isForwardableByGestor($actor);

        if (! $isWasteOwnerSide && ! $isForwardingSubgestor && ! $isOfferingGestor) {
            $hasOwnEvaluation = WasteTreatmentApproval::query()
                ->where('waste_id', $waste->id)
                ->where('organization_id', $actor->tenant_organization_id)
                ->exists();

            abort_unless($hasOwnEvaluation, 403, 'No tiene acceso a las evaluaciones de tratamiento de este residuo.');
        }

        $approvals = WasteTreatmentApproval::query()
            ->where('waste_id', $waste->id)
            // El Subgestor ve las que REENVIO y tambien las que registro por
            // DELEGACION (Fase 2, 2026-08-15). Sin la segunda mitad, quien
            // acaba de registrar una evaluacion externa no la ve en la lista:
            // esa fila pertenece al Gestor de referencia y su
            // `forwarded_by_organization_id` es NULL.
            ->when($isForwardingSubgestor, fn ($query) => $query->where(function ($query) use ($actor) {
                $query->where('forwarded_by_organization_id', $actor->tenant_organization_id)
                    ->orWhere('delegated_by_organization_id', $actor->tenant_organization_id);
            }))
            // Ya cubre al Gestor que ofrece directo ($isOfferingGestor): ni
            // dueño ni Subgestor reenviando -> solo ve SU PROPIA evaluación
            // (`organization_id` = el Gestor evaluador), sin cambios aquí.
            ->when(! $isWasteOwnerSide && ! $isForwardingSubgestor, fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))
            // Revisión de código (2026-11-06): las intermediarias se precargan
            // para la proyección del Generador, sin una consulta por fila.
            ->with([
                'organization:id,legal_name', 'branchTreatment.treatment', 'branchTreatment.branch:id,name',
                'forwardedByOrganization:id,legal_name', 'delegatedByOrganization:id,legal_name',
            ])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        // Spec 006 (FR-013) y spec 008 (R6): el Generador ve a su contraparte
        // y un solo estado técnico (con `technical_stage`); los demás, sus
        // capacidades.
        $presenter = new TreatmentApprovalPresenter;
        $approvals->getCollection()->each(function (WasteTreatmentApproval $approval) use ($waste, $actor, $presenter) {
            $approval->setRelation('waste', $waste);
            $presenter->present($approval, $actor);
            $approval->unsetRelation('waste');
        });

        return response()->json($approvals);
    }

    /**
     * POST /admin/wastes/{waste}/treatment-approvals -- "Ofrecer mi
     * tratamiento" (corrección del modelo de negocio, 2026-08-12): un Gestor
     * con relación activa con el Generador ofrece un tratamiento de SU PROPIA
     * organización, sin que nadie lo invite. `organization_id` de la fila se
     * fija server-side al dueño del tratamiento y `forwarded_by_organization_id`
     * queda en NULL (no es un reenvío de un tercero).
     *
     * Spec 006 (research R3): es el ÚNICO modo que queda. El dueño del residuo
     * ya no escoge tratamiento -- pide la evaluación a una contraparte por
     * `WasteEvaluationRequestController` (FR-002) -- y el Subgestor reenvía
     * sobre su solicitud eligiendo solo el Gestor (FR-010). Ambos reciben 403
     * aquí (`WastePolicy::offerTreatment()`).
     *
     * La creación (validaciones de capacidad, Gestor operativo y duplicado,
     * auditoría y paso a En Revisión) vive en `TreatmentApprovalCreator`
     * (spec 006, R2), compartida con la asignación de tratamiento a una
     * solicitud.
     */
    public function storeForWaste(Request $request, Waste $waste, TreatmentApprovalCreator $creator)
    {
        Gate::authorize('offerTreatment', $waste);
        $actor = $request->user();

        $data = $request->validate([
            'branch_treatment_id' => [
                'required', 'integer',
                Rule::exists('branch_treatments', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
        ]);

        $branchTreatment = BranchTreatment::query()->findOrFail($data['branch_treatment_id']);
        $this->assertBranchTreatmentBelongsToActor($branchTreatment, $actor);

        $approval = $creator->create($request, $actor, $waste, $branchTreatment);

        return response()->json(['treatment_approval' => $approval->fresh(['organization:id,legal_name', 'branchTreatment.treatment'])], 201);
    }

    /**
     * GET /admin/wastes/{waste}/preapproved-matches -- "Tratamiento
     * Preaprobado Detectado". Busca residuos EXISTENTES de tipo
     * `PREAPPROVED` que compartan AL MENOS UNA corriente Y/A o código UN con
     * este residuo Y tengan al menos una evaluación con el eje TÉCNICO
     * aprobado -- de solo lectura, no crea nada.
     *
     * Spec 004 (FR-001..FR-004, FR-017): solo preaprobados VISIBLES para la
     * organización dueña del residuo (relación comercial activa, directa o
     * vía Subgestor), nunca según la del actor (FR-002). Antes no filtraba
     * por relación: cualquier Generador veía preaprobados, organización,
     * tratamiento y sede de cualquier Gestor de la plataforma.
     */
    public function preapprovedMatches(Request $request, Waste $waste, PreapprovedVisibilityService $visibility, PreapprovedCatalogPresenter $presenter)
    {
        Gate::authorize('view', $waste);

        // Hallazgo A1 (especialista-seguridad, 2026-11-04): `view` deja pasar
        // a Gestores/Subgestores vinculados una vez declarado el residuo, y
        // verían los preaprobados de sus competidores. La sugerencia es para
        // quien puede usarla (`usePreapprovedMatch()` exige `update`); al
        // resto, `[]` en vez de 403 para no romper el detalle que la consume.
        if (! Gate::allows('update', $waste)) {
            return response()->json(['matches' => []]);
        }

        // FR-018: un residuo armado con la tarjeta "Residuo Preaprobado" ya
        // trae su tratamiento; la sugerencia pasiva no aplica.
        if ($waste->isClassificationLocked()) {
            return response()->json(['matches' => []]);
        }

        $wasteStreamIds = $waste->wasteStreams()->pluck('waste_streams.id');
        $unCodeIds = $waste->unCodes()->pluck('un_codes.id');

        if ($wasteStreamIds->isEmpty() && $unCodeIds->isEmpty()) {
            return response()->json(['matches' => []]);
        }

        // El eje COMERCIAL dejo de exigirse (Fase 3, 2026-08-15): se resuelve
        // fuera de la plataforma y no debe bloquear. El servicio exige solo
        // evaluación activa con técnico APPROVED sobre un PREAPPROVED activo.
        $matches = $visibility->visibleApprovalsQuery($waste->organization_id)
            ->where('waste_id', '!=', $waste->id)
            ->whereHas('waste', function ($query) use ($wasteStreamIds, $unCodeIds) {
                $query->where(function ($query) use ($wasteStreamIds, $unCodeIds) {
                    $query->when(
                        $wasteStreamIds->isNotEmpty(),
                        fn ($query) => $query->orWhereHas('wasteStreams', fn ($query) => $query->whereIn('waste_streams.id', $wasteStreamIds)),
                    )->when(
                        $unCodeIds->isNotEmpty(),
                        fn ($query) => $query->orWhereHas('unCodes', fn ($query) => $query->whereIn('un_codes.id', $unCodeIds)),
                    );
                });
            })
            ->with(PreapprovedCatalogPresenter::RELATIONS)
            ->get();

        // Misma proyección explícita que el catálogo (hallazgo A1): antes se
        // devolvía la evaluación completa, con precios y notas del Gestor.
        // Spec 006 US8 (T029c): el Generador ve al Subgestor, no al Gestor.
        return response()->json(['matches' => $presenter->present($matches, PreapprovedCatalogPresenter::generatorViewerOrganizationId($request->user(), $waste))]);
    }

    /**
     * POST /admin/wastes/{waste}/preapproved-matches/{treatmentApproval}/use
     * -- el usuario usa la sugerencia "Tratamiento Preaprobado Detectado".
     *
     * Usarla HEREDA la aprobación técnica del Gestor (Fase 3, commit 014a1b8,
     * 2026-08-18; el usuario confirmó conservarlo el 2026-11-04): la
     * evaluación nueva nace técnicamente APPROVED con quién/cuándo del
     * ORIGEN, comercial en borrador, y el residuo queda CLASIFICADO, nunca
     * APROBADO. El Gestor NO vuelve a confirmar nada. (El docblock anterior
     * decía que nacía PENDING "pendiente de confirmación del Gestor": estaba
     * desactualizado desde la Fase 3.)
     *
     * Spec 004 (research D3):
     * - Visibilidad (FR-001..FR-005): el preaprobado debe ser visible para la
     *   organización DUEÑA del residuo; si no lo es, 404 idéntico al de un id
     *   inexistente.
     * - Residuo en BORRADOR: solo deja elegido el origen (`SUGGESTION`) y
     *   responde 200 `{waste, inherited:false}`. La herencia ocurre al
     *   declarar (`WasteController::submit()`), después de sus validaciones
     *   (FR-017b). Antes heredaba aquí y el residuo saltaba BR -> CLS sin
     *   pasar por la declaración (defecto 2 de research.md).
     * - Residuo ya declarado (DEC/REV, caso del detalle): hereda en el momento,
     *   como antes, vía `PreapprovedTreatmentInheritanceService`; 201
     *   `{treatment_approval, inherited:true}`.
     * - FR-012: 422 si ya hay una evaluación activa del mismo tratamiento.
     */
    public function usePreapprovedMatch(
        Request $request,
        Waste $waste,
        WasteTreatmentApproval $treatmentApproval,
        PreapprovedVisibilityService $visibility,
        PreapprovedTreatmentInheritanceService $inheritance,
    ) {
        Gate::authorize('update', $waste);
        abort_unless($request->user()->hasPermission('treatment_approvals.create'), 403, 'No tiene permiso para solicitar evaluaciones de tratamiento.');

        // FR-005: misma respuesta que si el id no existiera (incluye las
        // evaluaciones inactivas o sin técnico aprobado, que ya no se
        // distinguen con un 422 propio).
        if (! $visibility->isApprovalVisibleForWaste($waste, $treatmentApproval)) {
            // Hallazgo B5: el intento queda auditado.
            $this->logSecurityEvent(
                $request, 'WASTE_PREAPPROVED_ACCESS_DENIED', 'FAILURE',
                "Intento de usar la evaluación '{$treatmentApproval->id}', no visible para la organización del residuo '{$waste->name}'.", $request->user(),
                ['waste_id' => $waste->id, 'organization_id' => $waste->organization_id, 'treatment_approval_id' => $treatmentApproval->id],
            );

            // Hallazgo B2: el mismo mensaje que el 404 implícito del binding,
            // que usa el valor CRUDO de la ruta (p. ej. con ceros a la
            // izquierda), no la clave del modelo.
            throw (new ModelNotFoundException)->setModel(WasteTreatmentApproval::class, [$request->route()->originalParameter('treatmentApproval')]);
        }

        // FR-018 (preparado para la tarjeta "Residuo Preaprobado"): un residuo
        // con clasificación fija ya tiene su tratamiento; usar una sugerencia
        // lo pasaría a SUGGESTION y desbloquearía la clasificación.
        if ($waste->isClassificationLocked()) {
            throw ValidationException::withMessages([
                'treatment_approval_id' => ['El residuo ya tiene el tratamiento de su residuo preaprobado de origen.'],
            ]);
        }

        $sourceWaste = $treatmentApproval->waste;

        if ($sourceWaste->id === $waste->id || ! $inheritance->sharesClassification($waste, $sourceWaste)) {
            throw ValidationException::withMessages([
                'treatment_approval_id' => ['La evaluación indicada no corresponde a un match preaprobado válido para este residuo.'],
            ]);
        }

        $this->assertNoActiveDuplicateRequest($waste->id, $treatmentApproval->branch_treatment_id);

        if ($waste->status === Waste::STATUS_DRAFT) {
            $waste->forceFill([
                'preapproved_source_approval_id' => $treatmentApproval->id,
                'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_SUGGESTION,
                'updated_by' => $request->user()->id,
            ])->save();

            $this->logSecurityEvent(
                $request, 'WASTE_PREAPPROVED_SOURCE_SET', 'SUCCESS',
                "Tratamiento preaprobado elegido para el residuo '{$waste->name}' (fuente: evaluación '{$treatmentApproval->id}'); se heredará al declarar.", $request->user(),
                [
                    'waste_id' => $waste->id,
                    'organization_id' => $waste->organization_id,
                    'mode' => Waste::PREAPPROVED_SOURCE_SUGGESTION,
                    'source_approval_id' => $treatmentApproval->id,
                    'source_waste_id' => $sourceWaste->id,
                ],
            );

            return response()->json(['waste' => $waste->fresh(), 'inherited' => false]);
        }

        // /code-review punto 4 (como B1 en submit): dos `use` simultáneos
        // pasaban ambos el chequeo de duplicado de arriba. Se relee el residuo
        // con bloqueo de fila y se repiten los chequeos dentro.
        $newApproval = DB::transaction(function () use ($request, $waste, $treatmentApproval, $inheritance) {
            $locked = Waste::query()->whereKey($waste->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === Waste::STATUS_DRAFT || $locked->isClassificationLocked()) {
                throw ValidationException::withMessages([
                    'treatment_approval_id' => ['El residuo cambió mientras se usaba la sugerencia. Vuelva a intentarlo.'],
                ]);
            }

            $this->assertNoActiveDuplicateRequest($waste->id, $treatmentApproval->branch_treatment_id);
            $waste->setRawAttributes($locked->getAttributes(), true);

            return $inheritance->inherit(
                $waste, $treatmentApproval, $request->user(),
                'WASTE_TREATMENT_APPROVAL_PREAPPROVED_MATCH_USED',
            );
        });

        return response()->json([
            'treatment_approval' => $newApproval->fresh(['organization:id,legal_name', 'branchTreatment.treatment']),
            'inherited' => true,
        ], 201);
    }

    private function validationRules(): array
    {
        return [
            'unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'max:10'],
            'billing_unit' => ['sometimes', 'string', 'max:20'],
            'minimum_quantity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'maximum_quantity' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            // "Características especiales" (2026-08-13): las marca el GESTOR
            // al evaluar, no el Generador al declarar -- ver el docblock de la
            // migración add_special_requirements_to_waste_treatment_approvals.
            'requires_lab_analysis' => ['sometimes', 'boolean'],
            'requires_sds' => ['sometimes', 'boolean'],
            'requires_special_transport' => ['sometimes', 'boolean'],
            'requires_special_ppe' => ['sometimes', 'boolean'],
            'restrictions' => ['sometimes', 'nullable', 'string'],
            'commercial_notes' => ['sometimes', 'nullable', 'string'],
            'technical_notes' => ['sometimes', 'nullable', 'string'],
            'valid_from' => ['sometimes', 'nullable', 'date'],
            'valid_until' => ['sometimes', 'nullable', 'date', 'after_or_equal:valid_from'],
            'detailed_notes' => ['sometimes', 'nullable', 'string'],
            // Spec 008 (R1): términos comerciales del Subgestor, mismos tipos que los del Gestor.
            'intermediary_unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'intermediary_currency' => ['sometimes', 'nullable', 'string', 'max:10'],
            'intermediary_billing_unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'intermediary_commercial_notes' => ['sometimes', 'nullable', 'string'],
        ];
    }

    private function assertCommercialNotFinal(WasteTreatmentApproval $treatmentApproval): void
    {
        if (in_array($treatmentApproval->commercial_status, self::TERMINAL_COMMERCIAL_STATUSES, true)) {
            throw ValidationException::withMessages([
                'commercial_status' => ['La evaluación comercial ya se encuentra en un estado final.'],
            ]);
        }
    }

    /**
     * Motor de Workflow genérico (item 17/D-WF-01): resuelve el workflow
     * vigente para el Gestor evaluador (`organization_id` de la fila, NUNCA
     * el del residuo) y busca, en su versión PUBLICADA, la
     * `workflow_transition` exacta `from_status_code` -> `to_status_code`
     * (códigos PREFIJADOS de `respel_statuses`, ver
     * `WasteTreatmentApproval::respelStatusIdForCode()`). Si no existe --
     * porque el Gestor personalizó su workflow y la quitó, o porque el
     * estado de origen no es válido para esta acción -- 422 legible: el
     * Gestor debe ver "esta acción no está configurada", no un error
     * genérico de servidor.
     */
    private function resolveWorkflowTransition(WasteTreatmentApproval $treatmentApproval, string $fromCode, string $toCode, ?int $organizationId = null): WorkflowTransition
    {
        // Spec 008 (R4): las transiciones del Subgestor usan el workflow de la
        // organización intermediaria, con los mismos códigos TECH_*/COM_*.
        $workflow = Workflow::resolveFor('TREATMENT', $organizationId ?? $treatmentApproval->organization_id);

        $transition = $workflow?->currentVersion
            ?->transitions()
            ->where('from_status_code', $fromCode)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();

        if ($transition === null) {
            throw ValidationException::withMessages([
                'workflow' => ['Esta transición no está permitida por el workflow configurado.'],
            ]);
        }

        return $transition;
    }

    /**
     * `workflow_transition_roles` de la transición resuelta contra el actor.
     * `isPlatformStaff()` siempre pasa (mismo override ya usado en el resto
     * del proyecto). Si la transición no tiene ninguna fila de
     * `workflow_transition_roles` configurada, no hay restricción adicional
     * (el workflow no la definió) y la autoridad es el PERMISO que
     * `Gate::authorize(...)` ya exigió más arriba en cada método.
     *
     * Ese es hoy el caso del workflow BASE: sus 17 transiciones se siembran
     * SIN filas de rol (2026-08-14). Antes estaban atadas a `ADMINISTRADOR`,
     * lo que producía un bug vivo -- un `TECNICO_AMBIENTAL` con el permiso
     * `treatment_approvals.evaluate` recibía 403 de aquí. Un Gestor con
     * workflow personalizado sí puede atar sus transiciones a un `role` o
     * `business_role` propio; ese camino sigue vigente y probado.
     */
    private function assertActorAuthorizedForTransition(User $actor, WorkflowTransition $transition): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        $transitionRoles = $transition->roles;

        if ($transitionRoles->isEmpty()) {
            return;
        }

        foreach ($transitionRoles as $transitionRole) {
            if ($transitionRole->role_id !== null && $transitionRole->role !== null && $actor->hasRole($transitionRole->role->code)) {
                return;
            }

            if ($transitionRole->business_role_id !== null
                && $actor->tenantOrganization?->businessRoles()
                    ->where('business_roles.id', $transitionRole->business_role_id)
                    ->wherePivot('is_active', true)
                    ->exists()) {
                return;
            }
        }

        abort(403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');
    }

    /**
     * `workflow_logs` de la transición aplicada -- `process_type=TREATMENT`/
     * `process_id=$treatmentApproval->id` (entidad principal), códigos
     * PREFIJADOS en `previous_status`/`new_status` (mismo vocabulario que
     * `workflow_transitions.from_status_code`/`to_status_code`, no el código
     * corto expuesto en la API).
     *
     * Fix de seguridad (revisión `especialista-seguridad` sobre
     * `WorkflowController`, requisito 5): `tenant_organization_id` debe ser
     * el de la ORGANIZACIÓN DUEÑA de la evaluación
     * (`$treatmentApproval->organization_id`, el Gestor evaluador), NUNCA el
     * tenant del actor (`$request->user()->tenant_organization_id`) -- de lo
     * contrario, cuando actúa platform staff (tenant distinto del Gestor)
     * sobre la evaluación de un Gestor, el log quedaba atribuido al tenant
     * PLATAFORMA en vez de al Gestor real dueño del proceso, rompiendo la
     * trazabilidad multi-tenant del log.
     */
    private function logWorkflowTransition(
        Request $request,
        WasteTreatmentApproval $treatmentApproval,
        string $fromCode,
        string $toCode,
        string $eventCode,
        string $eventName,
        ?int $tenantOrganizationId = null,
    ): void {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            // Spec 008: las transiciones del Subgestor se atribuyen a él.
            'tenant_organization_id' => $tenantOrganizationId ?? $treatmentApproval->organization_id,
            'user_id' => $request->user()->id,
            'process_type' => 'TREATMENT',
            'process_id' => $treatmentApproval->id,
            'event_code' => $eventCode,
            'event_name' => $eventName,
            'description' => "Transición {$fromCode} -> {$toCode} de la evaluación de tratamiento '{$treatmentApproval->id}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }

    /**
     * Mismo criterio de defensa en profundidad que
     * `BranchTreatmentController::assertOrganizationCanTreatWaste()`: SOLO
     * organizaciones con business_role GESTOR (`can_treat_waste=true`)
     * pueden ser evaluadoras.
     */

    /**
     * POST /admin/wastes/{waste}/delegated-treatment-approvals -- registra la
     * evaluacion de un Gestor DE REFERENCIA (Fase 2, 2026-08-15).
     *
     * El Gestor resolvio la evaluacion en SU propia plataforma; aqui solo se
     * deja constancia del resultado, por eso nace con el eje tecnico ya
     * APROBADO. Spec 008 (FR-005): cuenta también como la aprobación técnica
     * del Subgestor y lleva el residuo a `APR`. No es un atajo: es que la
     * evaluacion ya ocurrio, fuera.
     *
     * Quien puede: EcoLink (staff de plataforma) y un Subgestor CON vinculo
     * comercial activo hacia ese Gestor (`subgestor_gestor_relationships`).
     * Sin ese vinculo, un Subgestor con el permiso podria registrar
     * evaluaciones en nombre de cualquier Gestor del sistema.
     *
     * `delegated_by_organization_id` deja en la fila quien la registro -- es lo
     * que pediste que quedara en la trazabilidad.
     */
    public function storeDelegatedForWaste(Request $request, Waste $waste)
    {
        $actor = $request->user();
        abort_unless(
            $actor->hasPermission('treatment_approvals.assign_delegated'),
            403,
            'No tiene permiso para asignar tratamientos en nombre de un Gestor.',
        );
        // No pasa por `WastePolicy` (autoriza con assertActorMayDelegateTo):
        // mismo cierre que la Policy para los residuos PREAPPROVED
        // (/code-review de la spec 004).
        abort_if($waste->isPreapprovedReference(), 403, 'Un residuo preaprobado solo se gestiona desde Residuos Preaprobados.');
        // Spec 006 (FR-002, FR-020): el Generador nunca escoge tratamiento,
        // tampoco por la delegada. `assertActorMayDelegateTo()` lo frenaba solo
        // de hecho (el Generador no suele tener vínculo Subgestor-Gestor); si su
        // organización figuraba además como Subgestor vinculada al Gestor
        // externo, pasaba.
        abort_if(! $actor->isPlatformStaff() && $waste->isAccessibleBy($actor), 403, 'El dueño del residuo no registra evaluaciones: el tratamiento lo define el Gestor.');

        $data = $request->validate([
            'branch_treatment_id' => [
                'required', 'integer',
                Rule::exists('branch_treatments', 'id')->where('is_active', true)->whereNull('deleted_at'),
            ],
            'technical_notes' => ['required', 'string', 'max:1000'],
            // Spec 006 (FR-011): enlaza la solicitud de evaluación que el
            // Generador le hizo al Subgestor y la deja ASSIGNED.
            'evaluation_request_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        $branchTreatment = BranchTreatment::query()->findOrFail($data['branch_treatment_id']);
        $this->assertBranchTreatmentOrganizationCanTreatWaste($branchTreatment);
        $this->assertGestorIsReference($branchTreatment);
        $this->assertActorMayDelegateTo($actor, $branchTreatment, $waste);
        $this->assertNoActiveDuplicateRequest($waste->id, $branchTreatment->id);

        $evaluationRequestId = isset($data['evaluation_request_id']) ? (int) $data['evaluation_request_id'] : null;

        return DB::transaction(fn () => $this->createDelegatedApproval($request, $actor, $waste, $branchTreatment, $data['technical_notes'], $evaluationRequestId));
    }

    /**
     * Cuerpo de `storeDelegatedForWaste()` dentro de la transacción: si viene
     * una solicitud de evaluación, se relee con bloqueo y queda ASSIGNED junto
     * con la evaluación (spec 006, FR-011).
     */
    private function createDelegatedApproval(Request $request, User $actor, Waste $waste, BranchTreatment $branchTreatment, string $technicalNotes, ?int $evaluationRequestId)
    {
        // Spec 006, T029b M5: el residuo se bloquea primero (orden residuo ->
        // solicitudes).
        $waste = Waste::query()->lockForUpdate()->findOrFail($waste->id);
        $evaluationRequest = null;

        if ($evaluationRequestId !== null) {
            $evaluationRequest = WasteEvaluationRequest::query()->lockForUpdate()->find($evaluationRequestId);
            $this->assertLinkableEvaluationRequest($evaluationRequest, $actor, $waste);
        } elseif (! $actor->isPlatformStaff() && $actor->tenant_organization_id !== null) {
            // T029b B3: sin `evaluation_request_id`, si el Generador le pidió la
            // evaluación de este residuo al Subgestor, se enlaza sola; si no,
            // la solicitud quedaría pendiente aunque ya hubiera evaluación.
            $evaluationRequest = WasteEvaluationRequest::query()
                ->where('waste_id', $waste->id)
                ->whereNull('parent_request_id')
                ->where('recipient_organization_id', $actor->tenant_organization_id)
                ->where('recipient_role', WasteEvaluationRequest::ROLE_SUBGESTOR)
                // Revisión de código (2026-11-06): también una raíz ya
                // reenviada (FORWARDED); la delegada cierra la cadena.
                ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
                ->lockForUpdate()
                ->first();
        }

        // T029b A1 (ajustado en la revisión de código, 2026-11-06): una
        // solicitud se atiende mientras el residuo no esté en Borrador ni
        // Suspendido; si otra contraparte ya lo clasificó, sigue abierta.
        if ($evaluationRequest !== null && in_array($waste->status, [Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED], true)) {
            throw ValidationException::withMessages([
                'waste' => ['El residuo está en Borrador o Suspendido: la solicitud no se puede atender.'],
            ]);
        }

        $approval = WasteTreatmentApproval::query()->create([
            'organization_id' => $branchTreatment->organization_id,
            'waste_id' => $waste->id,
            'branch_treatment_id' => $branchTreatment->id,
            'delegated_by_organization_id' => $actor->tenant_organization_id,
            'technical_notes' => $technicalNotes,
            'is_active' => true,
        ]);

        // `technical_status` es un atributo VIRTUAL sobre `technical_status_id`
        // y NO esta en $fillable -- pasarlo por `create()` lo descarta en
        // silencio. Mismo `forceFill()` que usa `approveTechnical()`.
        //
        // Nace ya APROBADO tecnicamente: la evaluacion real ocurrio en la
        // plataforma del Gestor, aqui solo se deja constancia del resultado.
        // Spec 008 (FR-005, decisión 4): el registro es también la
        // aprobación técnica del Subgestor; su comercial nace en DRAFT (hook
        // `creating` del modelo).
        $approval->forceFill([
            'technical_status' => 'APPROVED',
            'technical_approved_at' => now(),
            'technical_approved_by' => $actor->id,
            'intermediary_technical_status' => 'APPROVED',
            'intermediary_technical_approved_at' => now(),
            'intermediary_technical_approved_by' => $actor->id,
        ])->save();

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_DELEGATED', 'SUCCESS',
            // T029b M2: sin el id del Gestor en la descripción, que la ve el
            // Generador en la Actividad; queda en la metadata.
            "Tratamiento asignado por delegación en nombre de un Gestor externo para el residuo '{$waste->name}'.", $actor,
            [
                'waste_treatment_approval_id' => $approval->id,
                'waste_id' => $waste->id,
                'organization_id' => $approval->organization_id,
                'delegated_by_organization_id' => $approval->delegated_by_organization_id,
            ],
        );

        if ($evaluationRequest !== null) {
            // Revisión de código (2026-11-06): si el Subgestor ya había
            // reenviado, la hija viva del Gestor se cierra -- la delegada
            // resuelve la cadena. Sin correo al Gestor: la solicitud deja de
            // existir para él sin que haya hecho nada, y se ve en su listado.
            WasteEvaluationRequest::query()
                ->where('parent_request_id', $evaluationRequest->id)
                ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
                ->lockForUpdate()
                ->get()
                ->each(fn (WasteEvaluationRequest $child) => $child->forceFill([
                    'status' => WasteEvaluationRequest::STATUS_DECLINED,
                    'decline_reason' => WasteEvaluationRequest::CLOSED_BY_DELEGATION_REASON,
                    'declined_by' => $actor->id,
                    'declined_at' => now(),
                ])->save());

            $evaluationRequest->forceFill([
                'status' => WasteEvaluationRequest::STATUS_ASSIGNED,
                'waste_treatment_approval_id' => $approval->id,
            ])->save();

            $this->logSecurityEvent(
                $request, 'WASTE_EVALUATION_ASSIGNED', 'SUCCESS',
                "Solicitud de evaluación del residuo '{$waste->name}' atendida con una asignación delegada.", $actor,
                [
                    'waste_id' => $waste->id,
                    'waste_evaluation_request_id' => $evaluationRequest->id,
                    'waste_treatment_approval_id' => $approval->id,
                    'organization_id' => $evaluationRequest->recipient_organization_id,
                    'requested_by_organization_id' => $evaluationRequest->requested_by_organization_id,
                    'recipient_organization_id' => $evaluationRequest->recipient_organization_id,
                ],
            );
        }

        // Spec 008 (R2): técnicamente completa -> APR.
        $approval->setRelation('waste', $waste);
        app(WasteEvaluationStatusService::class)->syncAfterTechnicalChange($request, $actor, $approval);

        return response()->json(['treatment_approval' => $approval->fresh(['organization:id,legal_name', 'branchTreatment.treatment'])], 201);
    }

    /**
     * Spec 006 (FR-011): solo se enlaza una solicitud raíz VIVA (PENDING, o
     * FORWARDED si el Subgestor ya la había reenviado) de ESTE residuo dirigida
     * a un Subgestor, y -- salvo el personal de EcoLink -- dirigida a la
     * organización del actor. Cualquier otra cosa es 422, sin crear nada.
     */
    private function assertLinkableEvaluationRequest(?WasteEvaluationRequest $evaluationRequest, User $actor, Waste $waste): void
    {
        $isLinkable = $evaluationRequest !== null
            && $evaluationRequest->waste_id === $waste->id
            && $evaluationRequest->parent_request_id === null
            && in_array($evaluationRequest->status, WasteEvaluationRequest::ACTIVE_STATUSES, true)
            && $evaluationRequest->recipient_role === WasteEvaluationRequest::ROLE_SUBGESTOR
            && ($actor->isPlatformStaff() || $evaluationRequest->isRecipient($actor));

        if (! $isLinkable) {
            throw ValidationException::withMessages([
                'evaluation_request_id' => ['La solicitud indicada no es una solicitud pendiente de este residuo dirigida a su organización.'],
            ]);
        }
    }

    /**
     * EcoLink puede delegar sobre cualquier Gestor de referencia. Un Subgestor
     * solo sobre los que tenga vinculados, y solo para residuos de Generadores
     * que sean clientes suyos -- las dos mitades del vinculo, no una sola.
     */
    private function assertActorMayDelegateTo(User $actor, BranchTreatment $branchTreatment, Waste $waste): void
    {
        if ($actor->isPlatformStaff()) {
            return;
        }

        $hasGestorLink = SubgestorGestorRelationship::query()
            ->where('subgestor_organization_id', $actor->tenant_organization_id)
            ->where('gestor_organization_id', $branchTreatment->organization_id)
            ->where('is_active', true)
            ->exists();

        abort_unless($hasGestorLink, 403, 'No tiene un vínculo activo con ese Gestor.');

        abort_unless(
            $waste->isAccessibleBy($actor) || $waste->isForwardableBySubgestor($actor),
            403,
            'No tiene acceso a este residuo.',
        );
    }

    /**
     * BARRERA DEL CRUCE entre los dos caminos de evaluacion (Fase 2,
     * 2026-08-15): la via delegada solo aplica sobre Gestores DE REFERENCIA.
     * Su espejo -- solicitar o asignar solo sobre un Gestor OPERATIVO -- vive
     * desde la spec 006 en `TreatmentApprovalCreator::assertGestorOperatesInPlatform()`.
     * Sin estas dos barreras, un Subgestor podria registrar una evaluacion "en
     * nombre de" un Gestor que si entra a la plataforma y podria desmentirla.
     */
    private function assertGestorIsReference(BranchTreatment $branchTreatment): void
    {
        $organization = Organization::query()->find($branchTreatment->organization_id);

        if (! $organization?->isReferenceGestor()) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['Ese Gestor opera dentro de EcoLink: debe evaluar el residuo el mismo, no se le puede asignar por delegacion.'],
            ]);
        }
    }

    private function assertBranchTreatmentOrganizationCanTreatWaste(BranchTreatment $branchTreatment): void
    {
        $organization = Organization::query()->find($branchTreatment->organization_id);

        if (! $organization || ! $organization->hasCapability('can_treat_waste')) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['El tratamiento de sede indicado no pertenece a una organización Gestor.'],
            ]);
        }
    }

    /**
     * Corrección del modelo de negocio, 2026-08-12: un Gestor que ofrece
     * directo (sin ser el dueño del residuo ni un Subgestor reenviando) SOLO
     * puede elegir un tratamiento de SU PROPIA organización -- nunca el de
     * otro Gestor. Enrutar hacia un tercero sigue siendo exclusivo del
     * Subgestor (`isForwardableBySubgestor()`, sin este límite).
     */
    private function assertBranchTreatmentBelongsToActor(BranchTreatment $branchTreatment, User $actor): void
    {
        if ($branchTreatment->organization_id !== $actor->tenant_organization_id) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['Solo puede ofrecer un tratamiento de su propia organización.'],
            ]);
        }
    }

    /**
     * Hallazgo Media (especialista-seguridad, 2026-07-16): sin este chequeo,
     * un mismo par (waste_id, branch_treatment_id) podía duplicarse -- por
     * error o intencionalmente -- sin ningún límite, creando ruido en la
     * bandeja del Gestor. Validación a nivel de APLICACIÓN (no índice único
     * de BD): se elige así porque la regla real es "sin solicitud ACTIVA
     * duplicada" (`is_active=true`), no "nunca el mismo par en la historia"
     * -- una vez cancelada (`commercial_status=CANCELLED` no desactiva
     * `is_active`, ver cancel(); is_active se apaga solo por soft-delete/
     * futuros mecanismos de archivado) debe poder solicitarse de nuevo. Un
     * UNIQUE de BD simple bloquearía ese caso legítimo; uno parcial
     * (`WHERE is_active`) sería más blindaje pero exige migración -- diferido
     * porque `storeForWaste()` es la ÚNICA vía de creación de esta tabla
     * (sin importación masiva ni otro endpoint), así que el control de
     * aplicación ya cierra el hallazgo real sin ese costo adicional.
     */
    private function assertNoActiveDuplicateRequest(int $wasteId, int $branchTreatmentId): void
    {
        app(WasteEvaluationStatusService::class)->assertNoActiveDuplicateRequest($wasteId, $branchTreatmentId);
    }
}
