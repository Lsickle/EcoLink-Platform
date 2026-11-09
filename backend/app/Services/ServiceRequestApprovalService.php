<?php

namespace App\Services;

use App\Models\ServiceStatus;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Transiciones de CABECERA de la Solicitud de Cargue
 * (`waste_service_requests.service_status_id`) vía el motor de Workflow
 * genérico.
 *
 * Spec 011 (FR-001, research R1): se retiró la aprobación/rechazo POR ÍTEM
 * (`approveItem`/`rejectItem`) y el recálculo del agregado de cabecera
 * (`recalculateHeaderStatus`, D-S01): la solicitud se decide completa en
 * {@see ServiceRequestDecisionService}, que usa `transitionHeader()`.
 *
 * D-S27 (confirmado, no se reinterpreta): CUÁNDO disparar cada transición lo
 * decide la capa de aplicación, NO el motor de Workflow genérico -- el motor
 * (`workflows`/`workflow_transitions`/`workflow_transition_roles`) solo sabe
 * "quién puede mover esta entidad de un código a otro".
 *
 * Métodos ESTÁTICOS -- mismo criterio ya establecido en este proyecto para
 * clases de `App\Services` sin estado de instancia (ver
 * {@see \App\Services\UserProvisioningService}).
 */
class ServiceRequestApprovalService
{
    /**
     * Aplica una transición de CABECERA (`waste_service_requests.service_status_id`)
     * vía el motor de Workflow genérico -- `Workflow::resolveFor('SERVICE',
     * $serviceRequest->organization_id)` se resuelve contra el GENERADOR
     * dueño de la solicitud (mismo eje "dueño natural de la entidad que
     * transiciona" que usa `WasteTreatmentApprovalController` contra el
     * Gestor evaluador de `waste_treatment_approvals`).
     *
     * Idempotente: si el estado actual YA es `$toCode`, no hace nada. Si no
     * existe una `workflow_transition` real desde el código actual hacia
     * `$toCode` (o el actor no tiene el rol que la autoriza), 422/403
     * legible -- mismo criterio que
     * `WasteTreatmentApprovalController::resolveWorkflowTransition()`/
     * `assertActorAuthorizedForTransition()`.
     *
     * Público y reutilizado por `ServiceRequestController::submit()`/`cancel()`
     * para las transiciones DRAFT->SUBMITTED, SUBMITTED->UNDER_REVIEW
     * (automática) y cualquier-estado-no-final->CANCELLED -- evita duplicar
     * la resolución del motor de Workflow en el controller.
     */
    public static function transitionHeader(WasteServiceRequest $serviceRequest, User $actor, string $toCode): WasteServiceRequest
    {
        $serviceRequest->loadMissing('serviceStatus');
        $fromCode = $serviceRequest->serviceStatus?->code;

        if ($fromCode === $toCode) {
            return $serviceRequest;
        }

        $workflow = Workflow::resolveFor('SERVICE', $serviceRequest->organization_id);

        $transition = self::findTransition($workflow, $fromCode, $toCode)
            ?? self::intermediaryStepFallback($workflow, $fromCode, $toCode);

        if ($transition === null) {
            throw ValidationException::withMessages([
                'service_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para esta solicitud."],
            ]);
        }

        self::assertActorAuthorizedForTransition($actor, $transition);

        $statusId = self::resolveServiceStatusId($serviceRequest->organization_id, $toCode);

        $serviceRequest->forceFill(['service_status_id' => $statusId, 'updated_by' => $actor->id])->save();

        self::logWorkflowTransition($serviceRequest, $actor, $fromCode, $toCode);

        return $serviceRequest->fresh();
    }

    private static function findTransition(?Workflow $workflow, ?string $fromCode, string $toCode): ?WorkflowTransition
    {
        return $workflow?->currentVersion
            ?->transitions()
            ->where('from_status_code', $fromCode)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();
    }

    /**
     * Spec 011 (T035, hallazgo 2): un workflow SERVICE propio de una
     * organización (`WorkflowController::clone()`) clonado ANTES de la spec
     * 011 no tiene el paso intermedio de la cadena. Ese paso es lógica del
     * sistema, no una personalización: si la versión vigente del workflow
     * propio no menciona `INTERMEDIARY_APPROVED` en NINGUNA transición, las
     * transiciones de ese estado se toman del workflow BASE (con sus roles).
     * Si la organización ya incorporó el estado en su workflow, manda lo suyo
     * (no hay respaldo). El resto de transiciones nunca cae al base.
     *
     * Se prefiere al backfill en el seeder porque no reescribe versiones ya
     * publicadas por la organización (el motor las versiona; editarlas por
     * debajo saltaría ese control).
     */
    private static function intermediaryStepFallback(?Workflow $workflow, ?string $fromCode, string $toCode): ?WorkflowTransition
    {
        if ($workflow === null || $workflow->tenant_organization_id === null
            || ! in_array('INTERMEDIARY_APPROVED', [$fromCode, $toCode], true)) {
            return null;
        }

        $customKnowsTheStep = $workflow->currentVersion?->transitions()
            ->where(fn ($query) => $query->where('from_status_code', 'INTERMEDIARY_APPROVED')->orWhere('to_status_code', 'INTERMEDIARY_APPROVED'))
            ->exists();

        if ($customKnowsTheStep) {
            return null;
        }

        return self::findTransition(Workflow::resolveFor('SERVICE', null), $fromCode, $toCode);
    }

    /**
     * Hallazgo Alta (especialista-seguridad, revisión de
     * `ServiceRequestController`/`ServiceRequestApprovalService`, 2026-07-19):
     * ninguna transición de CABECERA quedaba registrada en `workflow_logs` --
     * a diferencia del patrón ya establecido y corregido por seguridad en
     * `WasteTreatmentApprovalController::logWorkflowTransition()`. Se replica
     * ese mismo patrón aquí, para las 3 vías que mueven
     * `waste_service_requests.service_status_id`: `submit()` (DRAFT->SUBMITTED
     * y la automática SUBMITTED->UNDER_REVIEW, ambas vía `transitionHeader()`),
     * `cancel()` (->CANCELLED), y la decisión de la solicitud completa
     * (spec 011, `ServiceRequestDecisionService`: ->INTERMEDIARY_APPROVED/
     * ->APPROVED/->REJECTED). Como las 3 vías comparten `transitionHeader()`
     * como único punto de escritura de la columna, basta instrumentar AQUÍ --
     * ningún controller necesita loguear por su cuenta.
     *
     * `tenant_organization_id` = organización DUEÑA de la solicitud
     * (`$serviceRequest->organization_id`, el Generador), NUNCA el tenant del
     * actor -- mismo criterio que el fix de seguridad ya aplicado en
     * `WasteTreatmentApprovalController::logWorkflowTransition()` (evita que,
     * cuando actúa platform staff, el log quede atribuido al tenant
     * PLATAFORMA en vez de al Generador real dueño del proceso).
     */
    private static function logWorkflowTransition(WasteServiceRequest $serviceRequest, User $actor, ?string $fromCode, string $toCode): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $serviceRequest->organization_id,
            'user_id' => $actor->id,
            'process_type' => 'SERVICE_REQUEST',
            'process_id' => $serviceRequest->id,
            'event_code' => "SERVICE_REQUEST_{$toCode}",
            'event_name' => "Solicitud de servicio transicionada a {$toCode}",
            'description' => "Transición {$fromCode} -> {$toCode} de la solicitud de servicio '{$serviceRequest->request_code}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }

    /**
     * D-S02: prefiere un `service_statuses` PERSONALIZADO de la propia
     * organización (si existe), cae al catálogo GLOBAL (`organization_id`
     * NULL) en caso contrario -- mismo patrón D-R05 ya usado en el resto del
     * esquema para catálogos con personalización opcional por organización.
     */
    private static function resolveServiceStatusId(int $organizationId, string $code): int
    {
        $id = ServiceStatus::query()->where('organization_id', $organizationId)->where('code', $code)->value('id');
        $id ??= ServiceStatus::query()->whereNull('organization_id')->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo service_statuses sin el valor '{$code}' sembrado.");
        }

        return $id;
    }

    /**
     * Mismo criterio exacto que
     * `WasteTreatmentApprovalController::assertActorAuthorizedForTransition()`:
     * platform staff siempre pasa; si la transición no tiene ninguna fila de
     * `workflow_transition_roles` configurada (ej. la automática
     * SUBMITTED->UNDER_REVIEW), no hay restricción adicional.
     */
    private static function assertActorAuthorizedForTransition(User $actor, WorkflowTransition $transition): void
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

}
