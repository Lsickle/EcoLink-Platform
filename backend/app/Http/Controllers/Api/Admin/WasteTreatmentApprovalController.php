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
use App\Services\CommercialCounterpartyService;
use App\Services\PreapprovedCatalogPresenter;
use App\Services\PreapprovedTreatmentInheritanceService;
use App\Services\PreapprovedVisibilityService;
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

        $search = $request->input('search');
        $technicalStatus = $request->input('technical_status');
        $commercialStatus = $request->input('commercial_status');
        $wasteId = $request->input('waste_id');

        $approvals = WasteTreatmentApproval::query()
            ->when(! $actor->isPlatformStaff(), fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))
            ->when($search, function ($query) use ($search) {
                $query->whereHas('waste', function ($query) use ($search) {
                    $query->where('name', 'ILIKE', "%{$search}%")->orWhere('code', 'ILIKE', "%{$search}%");
                });
            })
            ->when($technicalStatus, fn ($query) => $query->technicalStatusCode($technicalStatus))
            ->when($commercialStatus, fn ($query) => $query->commercialStatusCode($commercialStatus))
            ->when($wasteId, fn ($query) => $query->where('waste_id', $wasteId))
            ->with([
                'organization:id,legal_name',
                'waste:id,name,code,organization_id,status',
                'waste.organization:id,legal_name',
                'forwardedByOrganization:id,legal_name',
                'branchTreatment:id,operational_name,branch_id,treatment_id',
            ])
            ->orderByDesc('created_at')
            ->paginate($request->integer('per_page', 15));

        if (! $actor->isPlatformStaff()) {
            $approvals->getCollection()->each(fn (WasteTreatmentApproval $approval) => $this->maskForwardedWasteOrganization($approval));
        }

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

        // Spec 006 (FR-013): el inverso -- al lado del Generador dueño no se le
        // muestra el Gestor que evaluó a través de un Subgestor.
        if (! $request->user()->isPlatformStaff() && $treatmentApproval->waste?->organization_id === $request->user()->tenant_organization_id) {
            $this->maskEvaluatorForGenerator($treatmentApproval);
        }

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
     * Spec 006 (FR-013, research R6): al Generador que pidió la evaluación a
     * un Subgestor se le muestra al Subgestor como evaluador -- "gana el
     * intermediario", la misma regla de `CommercialCounterpartyService`. Solo
     * proyecta la respuesta; la base no cambia. Quita además lo que
     * identifica al Gestor real: su id, la sede y el nombre operativo del
     * tratamiento, y los usuarios que aprobaron. El tratamiento en sí (su
     * nombre) se conserva.
     */
    private function maskEvaluatorForGenerator(WasteTreatmentApproval $approval): void
    {
        (new CommercialCounterpartyService)->maskApprovalForGenerator($approval);
    }

    /**
     * PUT /admin/treatment-approvals/{treatmentApproval} -- SOLO el Gestor
     * evaluador edita términos comerciales/técnicos. El dueño del residuo
     * NO puede editar esta fila (`WasteTreatmentApprovalPolicy::update()`
     * exige `isEditableBy()`, no `isAccessibleBy()`).
     */
    public function update(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('update', $treatmentApproval);

        $data = $request->validate($this->validationRules());

        $treatmentApproval->fill($data);
        $treatmentApproval->save();

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_UPDATED', 'SUCCESS',
            "Evaluación de tratamiento '{$treatmentApproval->id}' modificada.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh(['organization:id,legal_name', 'branchTreatment.treatment'])]);
    }

    /**
     * POST .../approve-technical -- PENDING -> APPROVED.
     *
     * `RESTRICTED` ("Aprobado con Restricciones") se RETIRÓ el 2026-08-18 por
     * decisión del usuario, para consultarlo con los stakeholders antes de
     * reintroducirlo. Antes este método lo producía AUTOMÁTICAMENTE en cuanto
     * el body traía `restrictions` no vacío, y ese estado no contaba como
     * tratamiento viable en la mitad del sistema (`hasViableTreatment()`, los
     * dos scopes, y la ruta de preaprobados). O sea: escribir "máximo
     * 500 kg/mes" dejaba el residuo en un callejón sin salida, sin que nadie
     * lo advirtiera -- una condición de servicio se comportaba como un rechazo.
     *
     * El parámetro `restrictions` se retira de aquí a propósito: aprobar es
     * aprobar. Las restricciones siguen existiendo como TÉRMINO editable de la
     * evaluación (`update()`), que es además donde vive el campo en la UI.
     */
    public function approveTechnical(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        if ($treatmentApproval->technical_status !== 'PENDING') {
            throw ValidationException::withMessages([
                'technical_status' => ['Solo se puede aprobar técnicamente una evaluación en estado Pendiente.'],
            ]);
        }

        $toStatus = 'APPROVED';

        $transition = $this->resolveWorkflowTransition($treatmentApproval, 'TECH_PENDING', "TECH_{$toStatus}");
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        $treatmentApproval->forceFill([
            'technical_status' => $toStatus,
            'technical_approved_at' => now(),
            'technical_approved_by' => $request->user()->id,
        ])->save();

        $this->logWorkflowTransition(
            $request, $treatmentApproval, 'TECH_PENDING', "TECH_{$toStatus}",
            "WASTE_TREATMENT_APPROVAL_TECHNICAL_{$toStatus}", "Evaluación técnica resuelta como {$toStatus}",
        );

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED', 'SUCCESS',
            "Evaluación técnica '{$treatmentApproval->id}' resuelta como '{$treatmentApproval->technical_status}'.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        // Tratamiento asignado -> el residuo queda CLASIFICADO. Falta la
        // aprobacion final para que pueda usarse en Solicitudes de Servicio.
        $this->syncWasteStatus(
            $request, $treatmentApproval, Waste::STATUS_CLASSIFIED,
            'WASTE_CLASSIFIED', 'Residuo clasificado: un Gestor le asigno un tratamiento.',
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
    }

    /**
     * POST .../approve-final -- CLASIFICADO -> APROBADO.
     *
     * Segundo par de ojos dentro de la MISMA organizacion Gestora: quien
     * asigna el tratamiento (`treatment_approvals.evaluate`) y quien da el
     * visto bueno final (`treatment_approvals.approve`) son personas
     * distintas, separadas por PERMISO -- no por rol, para que cada
     * organizacion se lo asigne al cargo que corresponda.
     *
     * Es la unica via hacia APROBADO, y APROBADO es lo unico que habilita una
     * Solicitud de Servicio.
     *
     * El eje COMERCIAL no participa: se completa fuera de la plataforma y no
     * bloquea (confirmado por el usuario, 2026-08-14).
     */
    public function approveFinal(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('approveFinal', $treatmentApproval);

        // `RESTRICTED` retirado (2026-08-18) -- ver docblock de approveTechnical().
        if ($treatmentApproval->technical_status !== 'APPROVED') {
            throw ValidationException::withMessages([
                'technical_status' => ['Solo se puede aprobar un residuo cuyo tratamiento ya fue aprobado tecnicamente.'],
            ]);
        }

        if (! $treatmentApproval->is_active) {
            throw ValidationException::withMessages([
                'is_active' => ['Esta evaluacion no esta vigente.'],
            ]);
        }

        $waste = $treatmentApproval->waste;

        if ($waste === null || $waste->status !== Waste::STATUS_CLASSIFIED) {
            throw ValidationException::withMessages([
                'status' => ['Solo se puede aprobar un residuo en estado Clasificado.'],
            ]);
        }

        $this->syncWasteStatus(
            $request, $treatmentApproval, Waste::STATUS_APPROVED,
            'WASTE_APPROVED', 'Residuo aprobado: ya puede usarse en Solicitudes de Servicio.',
        );

        return response()->json(['waste' => $waste->fresh(), 'treatment_approval' => $treatmentApproval->fresh()]);
    }

    /**
     * El estado del residuo lo gobierna la EVALUACION, no su dueno (modelo
     * confirmado por el usuario, 2026-08-14). Estas transiciones son
     * AUTOMATICAS: no hay un boton aparte que se pueda olvidar, ni forma de
     * que el residuo quede diciendo "Declarado" mientras ya tiene tratamiento.
     *
     * NUNCA toca un residuo APROBADO o SUSPENDIDO: una vez aprobado, solo
     * EcoLink puede moverlo (`WasteController::suspend()/reactivate()`). Eso
     * protege la trazabilidad de las solicitudes, programaciones y
     * certificados que ya cuelgan de el.
     */
    private function syncWasteStatus(Request $request, WasteTreatmentApproval $treatmentApproval, string $toStatus, string $eventType, string $description): void
    {
        // Centralizado en el servicio (/code-review de la spec 004): la
        // herencia del preaprobado usa el mismo.
        app(WasteEvaluationStatusService::class)->syncWasteStatus($request, $request->user(), $treatmentApproval, $toStatus, $eventType, $description);
    }

    /**
     * POST .../reject-technical -- PENDING -> REJECTED. Requiere
     * `technical_notes`.
     */
    public function rejectTechnical(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        $data = $request->validate([
            'technical_notes' => ['required', 'string', 'max:1000'],
        ]);

        if ($treatmentApproval->technical_status !== 'PENDING') {
            throw ValidationException::withMessages([
                'technical_status' => ['Solo se puede rechazar técnicamente una evaluación en estado Pendiente.'],
            ]);
        }

        $transition = $this->resolveWorkflowTransition($treatmentApproval, 'TECH_PENDING', 'TECH_REJECTED');
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        // Spec 006, T029b M5: el residuo se bloquea al inicio, antes que la
        // evaluación (orden residuo -> solicitudes/evaluaciones).
        DB::transaction(function () use ($request, $treatmentApproval, $data) {
            $lockedWaste = $treatmentApproval->waste_id !== null
                ? Waste::query()->lockForUpdate()->find($treatmentApproval->waste_id)
                : null;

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

            // Vuelve a DECLARADO, no a Borrador: sigue visible para los demas
            // Gestores vinculados, que pueden evaluarlo. El rechazo es de ESTA
            // evaluacion, no del residuo. Spec 006 (R4, confirmado por el
            // usuario el 2026-11-05): solo si NO queda trabajo de evaluacion
            // activo NI un tratamiento viable.
            if ($lockedWaste !== null) {
                app(WasteEvaluationStatusService::class)->returnToDeclaredIfIdle(
                    $request, $request->user(), $lockedWaste,
                    'Residuo devuelto a Declarado tras un rechazo tecnico: '.$data['technical_notes'],
                    ['waste_treatment_approval_id' => $treatmentApproval->id, 'organization_id' => $treatmentApproval->organization_id],
                );
            }
        });

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
    }



    /**
     * POST .../approve-commercial -- -> APPROVED. Requiere `unit_price` ya
     * fijado (422 legible si no) y que el eje comercial NO esté ya en un
     * estado final.
     */
    public function approveCommercial(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        $this->assertCommercialNotFinal($treatmentApproval);

        if ($treatmentApproval->unit_price === null) {
            throw ValidationException::withMessages([
                'unit_price' => ['Debe fijar el precio unitario antes de aprobar comercialmente la evaluación.'],
            ]);
        }

        $fromStatus = $treatmentApproval->commercial_status;
        $transition = $this->resolveWorkflowTransition($treatmentApproval, "COM_{$fromStatus}", 'COM_APPROVED');
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        $treatmentApproval->forceFill([
            'commercial_status' => 'APPROVED',
            'commercial_approved_at' => now(),
            'commercial_approved_by' => $request->user()->id,
        ])->save();

        $this->logWorkflowTransition(
            $request, $treatmentApproval, "COM_{$fromStatus}", 'COM_APPROVED',
            'WASTE_TREATMENT_APPROVAL_COMMERCIAL_APPROVED', 'Evaluación comercial aprobada',
        );

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_COMMERCIAL_APPROVED', 'SUCCESS',
            "Evaluación comercial '{$treatmentApproval->id}' aprobada.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
    }

    /**
     * POST .../reject-commercial -- -> REJECTED.
     */
    public function rejectCommercial(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        // Obligatorio, por simetria con el rechazo tecnico: un rechazo sin
        // motivo deja a la contraparte sin saber que corregir.
        $data = $request->validate([
            'commercial_notes' => ['required', 'string', 'max:1000'],
        ]);

        $this->assertCommercialNotFinal($treatmentApproval);

        $fromStatus = $treatmentApproval->commercial_status;
        $transition = $this->resolveWorkflowTransition($treatmentApproval, "COM_{$fromStatus}", 'COM_REJECTED');
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        $treatmentApproval->forceFill([
            'commercial_status' => 'REJECTED',
            'commercial_notes' => $data['commercial_notes'],
        ])->save();

        $this->logWorkflowTransition(
            $request, $treatmentApproval, "COM_{$fromStatus}", 'COM_REJECTED',
            'WASTE_TREATMENT_APPROVAL_COMMERCIAL_REJECTED', 'Evaluación comercial rechazada',
        );

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_COMMERCIAL_REJECTED', 'SUCCESS',
            "Evaluación comercial '{$treatmentApproval->id}' rechazada.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
    }

    /**
     * POST .../quote -- DRAFT -> QUOTED.
     */
    public function quote(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        if ($treatmentApproval->commercial_status !== 'DRAFT') {
            throw ValidationException::withMessages([
                'commercial_status' => ['Solo se puede cotizar una evaluación en estado Borrador.'],
            ]);
        }

        $transition = $this->resolveWorkflowTransition($treatmentApproval, 'COM_DRAFT', 'COM_QUOTED');
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        $treatmentApproval->forceFill(['commercial_status' => 'QUOTED'])->save();

        $this->logWorkflowTransition(
            $request, $treatmentApproval, 'COM_DRAFT', 'COM_QUOTED',
            'WASTE_TREATMENT_APPROVAL_QUOTED', 'Evaluación comercial cotizada',
        );

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_QUOTED', 'SUCCESS',
            "Evaluación comercial '{$treatmentApproval->id}' cotizada.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
    }

    /**
     * POST .../negotiate -- -> NEGOTIATING.
     */
    public function negotiate(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        $this->assertCommercialNotFinal($treatmentApproval);

        $fromStatus = $treatmentApproval->commercial_status;
        $transition = $this->resolveWorkflowTransition($treatmentApproval, "COM_{$fromStatus}", 'COM_NEGOTIATING');
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        $treatmentApproval->forceFill(['commercial_status' => 'NEGOTIATING'])->save();

        $this->logWorkflowTransition(
            $request, $treatmentApproval, "COM_{$fromStatus}", 'COM_NEGOTIATING',
            'WASTE_TREATMENT_APPROVAL_NEGOTIATING', 'Evaluación comercial en negociación',
        );

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_NEGOTIATING', 'SUCCESS',
            "Evaluación comercial '{$treatmentApproval->id}' en negociación.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
    }

    /**
     * POST .../cancel -- -> CANCELLED.
     */
    public function cancel(Request $request, WasteTreatmentApproval $treatmentApproval)
    {
        Gate::authorize('evaluate', $treatmentApproval);

        if ($treatmentApproval->commercial_status === 'CANCELLED') {
            throw ValidationException::withMessages([
                'commercial_status' => ['La evaluación comercial ya está cancelada.'],
            ]);
        }

        $fromStatus = $treatmentApproval->commercial_status;
        $transition = $this->resolveWorkflowTransition($treatmentApproval, "COM_{$fromStatus}", 'COM_CANCELLED');
        $this->assertActorAuthorizedForTransition($request->user(), $transition);

        $treatmentApproval->forceFill(['commercial_status' => 'CANCELLED'])->save();

        $this->logWorkflowTransition(
            $request, $treatmentApproval, "COM_{$fromStatus}", 'COM_CANCELLED',
            'WASTE_TREATMENT_APPROVAL_CANCELLED', 'Evaluación comercial cancelada',
        );

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_CANCELLED', 'SUCCESS',
            "Evaluación comercial '{$treatmentApproval->id}' cancelada.", $request->user(),
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'waste_id' => $treatmentApproval->waste_id, 'organization_id' => $treatmentApproval->organization_id],
        );

        return response()->json(['treatment_approval' => $treatmentApproval->fresh()]);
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

        // Spec 006 (FR-013): el Generador ve a su contraparte, no al Gestor
        // que evaluó a través de ella.
        if ($isWasteOwnerSide && ! $actor->isPlatformStaff()) {
            $approvals->getCollection()->each(fn (WasteTreatmentApproval $approval) => $this->maskEvaluatorForGenerator($approval));
        }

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
        return response()->json(['matches' => $presenter->present($matches)]);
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
    private function resolveWorkflowTransition(WasteTreatmentApproval $treatmentApproval, string $fromCode, string $toCode): WorkflowTransition
    {
        $workflow = Workflow::resolveFor('TREATMENT', $treatmentApproval->organization_id);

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
    ): void {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $treatmentApproval->organization_id,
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
     * APROBADO y lleva el residuo directo a `CLS`. No es un atajo: es que la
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
        $approval->forceFill([
            'technical_status' => 'APPROVED',
            'technical_approved_at' => now(),
            'technical_approved_by' => $actor->id,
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

        $approval->setRelation('waste', $waste);
        $this->syncWasteStatus(
            $request, $approval, Waste::STATUS_CLASSIFIED,
            'WASTE_CLASSIFIED', 'Residuo clasificado: tratamiento asignado por delegación.',
        );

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
