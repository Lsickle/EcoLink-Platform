<?php

namespace App\Services\Treatments;

use App\Models\TreatmentExecutionStatus;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 025 (research R3, FR-008, Clarifications 4 y 5): transición de
 * `waste_treatment_executions.treatment_execution_status_id` por el motor de
 * Workflow (`entity_type = TREATMENT_EXECUTION`,
 * `TreatmentExecutionWorkflowSeeder`). Copia de
 * `WeightDistributionWorkflowService`.
 *
 *   - Flujo único: resuelve SIEMPRE el workflow de sistema.
 *   - Valida el rol del actor contra la transición (ADMINISTRADOR,
 *     OPERACIONES, TECNICO_AMBIENTAL); que sea el gestor dueño lo exige antes
 *     `WasteTreatmentExecutionPolicy`. Sin rol, 403.
 *   - Escribe estado y atributos en una sola escritura y deja el
 *     `WorkflowLog` (`process_type = TREATMENT_EXECUTION`, tenant = gestor),
 *     con `metadata.comment` (p. ej. el motivo de anulación). Debe llamarse
 *     dentro de la transacción del servicio.
 *   - `recordCreation()`: el estado inicial PENDING (no es transición) queda
 *     en el historial.
 */
class TreatmentWorkflowService
{
    public const PROCESS_TYPE = 'TREATMENT_EXECUTION';

    private const MEMO_KEY = 'treatment_execution_workflow';

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function transition(WasteTreatmentExecution $execution, User $actor, string $toCode, array $attributes = [], ?string $comment = null): WasteTreatmentExecution
    {
        $fromCode = $execution->statusCode();
        $transition = self::transitionBetween($fromCode, $toCode);

        if ($transition === null) {
            throw ValidationException::withMessages([
                'treatment_execution_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para este tratamiento."],
            ]);
        }

        abort_unless(self::actorMatchesTransitionRoles($actor, $transition), 403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');

        $execution->forceFill([...$attributes, 'treatment_execution_status_id' => TreatmentExecutionStatus::idFor($toCode)])->save();
        self::log($execution, $actor, $fromCode, $toCode, $comment);

        return $execution->unsetRelation('status');
    }

    /** El estado inicial (PENDING) en el historial. */
    public static function recordCreation(WasteTreatmentExecution $execution, User $actor): void
    {
        self::log($execution, $actor, null, TreatmentExecutionStatus::PENDING, null);
    }

    /** Si el actor puede pasar de `$from` a `$to` (para anticipar permisos en el detalle). */
    public static function actorMayTransition(User $actor, string $from, string $to): bool
    {
        $transition = self::transitionBetween($from, $to);

        return $transition !== null && self::actorMatchesTransitionRoles($actor, $transition);
    }

    private static function log(WasteTreatmentExecution $execution, User $actor, ?string $fromCode, string $toCode, ?string $comment): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $execution->organization_id,
            'user_id' => $actor->id,
            'branch_id' => $execution->branch_id,
            'process_type' => self::PROCESS_TYPE,
            'process_id' => $execution->id,
            'event_code' => "TREATMENT_EXECUTION_{$toCode}",
            'event_name' => "Tratamiento transicionado a {$toCode}",
            'description' => $fromCode === null
                ? "Tratamiento '{$execution->code}' registrado."
                : "Transición {$fromCode} -> {$toCode} del tratamiento '{$execution->code}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
            'metadata' => $comment === null ? [] : ['comment' => $comment],
        ]);
    }

    private static function transitionBetween(?string $from, string $to): ?WorkflowTransition
    {
        $attributes = request()->attributes;
        $key = self::MEMO_KEY.".transition.{$from}.{$to}";

        if (! $attributes->has($key)) {
            $attributes->set($key, $from === null ? null : Workflow::resolveFor('TREATMENT_EXECUTION', null)?->currentVersion
                ?->transitions()
                ->where('from_status_code', $from)
                ->where('to_status_code', $to)
                ->with(['roles.role', 'roles.businessRole'])
                ->first());
        }

        return $attributes->get($key);
    }

    /** Mismo criterio que `WeightDistributionWorkflowService` (la policy ya excluye al staff). */
    private static function actorMatchesTransitionRoles(User $actor, WorkflowTransition $transition): bool
    {
        if ($actor->isPlatformStaff()) {
            return false;
        }

        foreach ($transition->roles as $transitionRole) {
            if ($transitionRole->role_id !== null && $transitionRole->role !== null && $actor->hasRole($transitionRole->role->code)) {
                return true;
            }
        }

        return false;
    }
}
