<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;

/**
 * Solicitudes de evaluación (spec 006). Una solicitud solo la ven el
 * solicitante, el destinatario y el personal de EcoLink (plan, Constraints;
 * FR-006: ningún otro Gestor la ve ni la modifica).
 *
 * Quién atiende (research R5):
 *   - Gestor destinatario: `treatment_approvals.evaluate` (ADMINISTRADOR y
 *     TÉCNICO AMBIENTAL).
 *   - Subgestor destinatario: `treatment_approvals.create` (ADMINISTRADOR y
 *     OPERACIONES) -- reenviar y declinar, en una etapa posterior.
 */
class WasteEvaluationRequestPolicy
{
    /**
     * Crear la solicitud raíz y ver las contrapartes del modal: el dueño del
     * residuo o EcoLink (`WastePolicy::requestEvaluation()`, FR-001/FR-002).
     */
    public function create(User $actor, Waste $waste): bool
    {
        return (new WastePolicy)->requestEvaluation($actor, $waste);
    }

    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('treatment_approvals.read');
    }

    public function view(User $actor, WasteEvaluationRequest $evaluationRequest): bool
    {
        return $actor->hasPermission('treatment_approvals.read')
            && ($actor->isPlatformStaff() || $evaluationRequest->isRecipient($actor) || $evaluationRequest->isRequester($actor));
    }

    /**
     * FR-007: un usuario del Gestor destinatario con permiso para evaluar. El
     * estado PENDING y la pertenencia del tratamiento los valida el
     * controlador (422).
     */
    public function assignTreatment(User $actor, WasteEvaluationRequest $evaluationRequest): bool
    {
        // T029b B1: alineada con `can_assign`: solo asigna un Gestor
        // destinatario; un Subgestor reenvía o registra la delegada.
        return $evaluationRequest->isRecipient($actor)
            && $evaluationRequest->recipient_role === WasteEvaluationRequest::ROLE_GESTOR
            && $actor->hasPermission('treatment_approvals.evaluate');
    }

    /**
     * FR-010: el Subgestor destinatario reenvía con `treatment_approvals.create`
     * (R5: ADMINISTRADOR y OPERACIONES).
     */
    public function forward(User $actor, WasteEvaluationRequest $evaluationRequest): bool
    {
        return $evaluationRequest->isRecipient($actor)
            && $evaluationRequest->recipient_role === WasteEvaluationRequest::ROLE_SUBGESTOR
            && $actor->hasPermission('treatment_approvals.create');
    }

    /**
     * FR-014: declina el destinatario con el permiso de su papel (R5): Gestor
     * `treatment_approvals.evaluate`, Subgestor `treatment_approvals.create`.
     */
    public function decline(User $actor, WasteEvaluationRequest $evaluationRequest): bool
    {
        $permission = $evaluationRequest->recipient_role === WasteEvaluationRequest::ROLE_SUBGESTOR
            ? 'treatment_approvals.create'
            : 'treatment_approvals.evaluate';

        return $evaluationRequest->isRecipient($actor) && $actor->hasPermission($permission);
    }

    /**
     * FR-011: el Subgestor destinatario registra la evaluación de un Gestor
     * externo (asignación delegada, Fase 2) enlazada a su solicitud.
     */
    public function registerDelegated(User $actor, WasteEvaluationRequest $evaluationRequest): bool
    {
        return $evaluationRequest->isRecipient($actor)
            && $evaluationRequest->recipient_role === WasteEvaluationRequest::ROLE_SUBGESTOR
            && $actor->hasPermission('treatment_approvals.assign_delegated');
    }
}
