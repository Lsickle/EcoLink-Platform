<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteTreatmentApproval;

/**
 * "Evaluación del Gestor". Acceso CRUZADO controlado (distinto del acceso
 * dual platform-staff-vs-tenant del resto del proyecto): AMBOS lados de la
 * relación (el Gestor evaluador y el dueño del residuo) pueden VER la fila
 * -- `WasteTreatmentApproval::isAccessibleBy()` --, pero solo el Gestor
 * evaluador (o platform staff) puede EDITARLA/EVALUARLA --
 * `WasteTreatmentApproval::isEditableBy()`.
 *
 * Decisión de este lote (no confirmada por Catálogo de Permisos.md, mismo
 * GAP ya documentado en otros módulos): se separa `treatment_approvals.update`
 * (edición de términos comerciales/técnicos vía update()) de
 * `treatment_approvals.evaluate` (las 4 transiciones de
 * technical_status/commercial_status) -- mismo criterio granular ya usado
 * en el proyecto para separar `.activate`/`.deactivate` de `.update`, pero
 * aplicado aquí porque "aprobar/rechazar una evaluación" es una acción de
 * mayor impacto de negocio que "editar el precio", y podría necesitar
 * asignarse a un cargo distinto (TECNICO_AMBIENTAL/COMERCIAL, eje 3) sin dar
 * acceso de edición de términos.
 */
class WasteTreatmentApprovalPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('treatment_approvals.read');
    }

    public function view(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $actor->hasPermission('treatment_approvals.read') && $treatmentApproval->isAccessibleBy($actor);
    }

    /**
     * Creación real vive en `WasteController`/`Gate::authorize('update',
     * $waste)` (el Generador crea desde SU residuo) -- este método solo
     * cubre el caso de uso "Gestor con permiso propio", si llegara a
     * existir un flujo de creación directo fuera de ese contexto.
     */
    public function create(User $actor): bool
    {
        return $actor->hasPermission('treatment_approvals.create');
    }

    /**
     * Sin uso desde la spec 008 (revisión T031 B1): `update()` del controlador
     * autoriza por grupo de términos con `evaluateTechnical`,
     * `evaluateCommercial` y `evaluateIntermediaryCommercial`. Se conserva
     * hasta que se decida retirar el permiso `treatment_approvals.update`.
     */
    public function update(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $actor->hasPermission('treatment_approvals.update') && $treatmentApproval->isEditableBy($actor);
    }

    /**
     * Spec 008 (R4, FR-011): técnica del GESTOR. Permiso de evaluar en la
     * organización evaluadora (o EcoLink). El estado lo valida el controlador
     * (422). `approveFinal` se retiró con el paso "Aprobar Residuo" (FR-006).
     */
    public function evaluateTechnical(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $actor->hasPermission('treatment_approvals.evaluate') && $treatmentApproval->isEditableBy($actor);
    }

    /**
     * Spec 008 (R4, FR-003, FR-011): técnica del SUBGESTOR. Permiso de evaluar
     * en la organización intermediaria (o EcoLink), y solo con la técnica del
     * Gestor ya aprobada y la propia pendiente. Alimenta
     * `can_evaluate_intermediary_technical`.
     */
    public function evaluateIntermediaryTechnical(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $this->actsAsIntermediary($actor, $treatmentApproval, 'treatment_approvals.evaluate')
            && $treatmentApproval->hasIntermediary()
            && $treatmentApproval->technical_status === 'APPROVED'
            && $treatmentApproval->intermediary_technical_status === 'PENDING';
    }

    /**
     * Spec 008 (R4, FR-011): comercial del GESTOR. Permiso de APROBAR
     * (decisión del usuario: lo ejecuta el comercial de cada organización).
     */
    public function evaluateCommercial(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $actor->hasPermission('treatment_approvals.approve') && $treatmentApproval->isEditableBy($actor);
    }

    /**
     * Spec 008 (R4, FR-009): comercial del SUBGESTOR, frente al Generador.
     * Sin condición de estado: se habilita desde que hay tratamiento asignado.
     */
    public function evaluateIntermediaryCommercial(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $this->actsAsIntermediary($actor, $treatmentApproval, 'treatment_approvals.approve')
            && $treatmentApproval->hasIntermediary();
    }

    /**
     * Dueño de la parte del Subgestor, sin condición de estado ni de
     * existencia del intermediario: lo usa el controlador para responder 403
     * (no es el dueño) antes que 422 (sin intermediario, o el estado no lo
     * permite), como dice contracts/api.md. EcoLink siempre pasa.
     */
    public function actsAsIntermediary(User $actor, WasteTreatmentApproval $treatmentApproval, string $permission): bool
    {
        if (! $actor->hasPermission($permission)) {
            return false;
        }

        if ($actor->isPlatformStaff()) {
            return true;
        }

        return $treatmentApproval->hasIntermediary()
            && $treatmentApproval->intermediaryOrganizationId() === $actor->tenant_organization_id;
    }

    public function evaluate(User $actor, WasteTreatmentApproval $treatmentApproval): bool
    {
        return $actor->hasPermission('treatment_approvals.evaluate') && $treatmentApproval->isEditableBy($actor);
    }
}
