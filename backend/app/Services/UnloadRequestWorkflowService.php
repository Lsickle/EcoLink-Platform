<?php

namespace App\Services;

use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fase 4 "Cita de Recepción en Planta" -- mecánica de transición de
 * `unload_requests.unload_request_status_id` vía el motor de Workflow
 * genérico (`entity_type=TRANSPORT`, `UnloadRequestWorkflowSeeder` -- ver su
 * docblock para el razonamiento completo de por qué `TRANSPORT` y no
 * `SCHEDULING`). Mismo patrón EXACTO que
 * `TransportScheduleWorkflowService`/`ManifestLoadWorkflowService`: resuelve
 * `Workflow::resolveFor('TRANSPORT', $unloadRequest->carrier_organization_id)`,
 * valida que exista una `workflow_transition` real desde el código actual
 * hacia el destino, autoriza al actor contra `workflow_transition_roles`, y
 * deja rastro en `workflow_logs` (`process_type=UNLOAD_REQUEST`).
 *
 * `carrier_organization_id` como ancla de resolución de personalización de
 * organización (mismo criterio que `ManifestLoadWorkflowService`, que usa
 * `carrier_organization_id` en vez de la organización receptora) -- puede
 * ser NULL (caso "anticipada" sin transportador asignado todavía), en cuyo
 * caso `Workflow::resolveFor()` cae directo al workflow BASE del sistema.
 */
class UnloadRequestWorkflowService
{
    /**
     * Spec 009 (T044d, hallazgos C y D de la revisión de seguridad): la fila
     * se BLOQUEA (`lockForUpdate`) dentro de la transacción y el estado se
     * vuelve a leer. Si cambió entre la autorización del llamador y la
     * escritura (otra petición la decidió o la envió), 409 sin escribir.
     *
     * @param  (Closure(UnloadRequest): void)|null  $whileLocked  reglas del llamador que se re-evalúan sobre la fila bloqueada (p. ej. la Policy `decide()`); puede lanzar 403/422
     * @param  array<string, mixed>  $attributes  columnas extra que se escriben junto con el estado, en la misma escritura (p. ej. `rejection_reason`)
     */
    public static function transition(
        UnloadRequest $unloadRequest,
        User $actor,
        string $toCode,
        ?Closure $whileLocked = null,
        array $attributes = [],
        bool $authorizeActor = true,
    ): UnloadRequest {
        $unloadRequest->loadMissing('unloadRequestStatus');
        $fromCode = $unloadRequest->unloadRequestStatus?->code;

        if ($fromCode === $toCode) {
            return $unloadRequest;
        }

        $workflow = Workflow::resolveFor('TRANSPORT', $unloadRequest->carrier_organization_id);

        $transition = $workflow?->currentVersion
            ?->transitions()
            ->where('from_status_code', $fromCode)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();

        if ($transition === null) {
            throw ValidationException::withMessages([
                'unload_request_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para esta solicitud."],
            ]);
        }

        // Spec 012: efecto automático de otra acción ya autorizada (p. ej. la
        // cancelación de la Solicitud de Cargue por el Generador).
        if ($authorizeActor) {
            self::assertActorAuthorizedForTransition($actor, $transition);
        }

        $statusId = self::resolveStatusId($toCode);

        return DB::transaction(function () use ($unloadRequest, $actor, $fromCode, $toCode, $statusId, $whileLocked, $attributes) {
            $locked = UnloadRequest::query()->whereKey($unloadRequest->id)->lockForUpdate()->firstOrFail();
            $locked->load('unloadRequestStatus');

            if ($locked->unloadRequestStatus?->code !== $fromCode) {
                abort(409, 'La solicitud de descargue cambió de estado mientras se procesaba esta acción. Recárguela e intente de nuevo.');
            }

            if ($whileLocked !== null) {
                $whileLocked($locked);
            }

            $attributes = [...$attributes, 'unload_request_status_id' => $statusId, 'updated_by' => $actor->id];

            if ($toCode === 'SUBMITTED') {
                $attributes['submitted_at'] = now();
            }

            // Spec 009 (R3): el primer paso de la aprobación en dos pasos
            // (Subgestor) va en columnas propias; `decided_by/at` siguen
            // siendo la decisión final, de la que dependen la cita y el
            // manifiesto (FR-027).
            if ($toCode === 'INTERMEDIARY_APPROVED') {
                $attributes['intermediary_decided_by'] = $actor->id;
                $attributes['intermediary_decided_at'] = now();
            }

            if (in_array($toCode, ['APPROVED', 'REJECTED'], true)) {
                $attributes['decided_by'] = $actor->id;
                $attributes['decided_at'] = now();
            }

            $locked->forceFill($attributes)->save();

            self::logWorkflowTransition($locked, $actor, $fromCode, $toCode);

            return $locked->fresh();
        });
    }

    private static function resolveStatusId(string $code): int
    {
        $id = UnloadRequestStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo unload_request_statuses sin el valor '{$code}' sembrado.");
        }

        return $id;
    }

    /**
     * `tenant_organization_id` = `unload_requests.tenant_organization_id`
     * (organización DUEÑA de la fila, la CARRIER/creadora) -- mismo criterio
     * que el resto de servicios de transición de este proyecto: nunca el
     * tenant del actor, para que el log no quede atribuido a la organización
     * PLATAFORMA cuando actúa platform staff.
     */
    private static function logWorkflowTransition(UnloadRequest $unloadRequest, User $actor, ?string $fromCode, string $toCode): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $unloadRequest->tenant_organization_id,
            'user_id' => $actor->id,
            'process_type' => 'UNLOAD_REQUEST',
            'process_id' => $unloadRequest->id,
            'event_code' => "UNLOAD_REQUEST_{$toCode}",
            'event_name' => "Solicitud de descargue transicionada a {$toCode}",
            'description' => "Transición {$fromCode} -> {$toCode} de la solicitud de descargue '{$unloadRequest->request_number}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }

    /**
     * Mismo criterio exacto que
     * `TransportScheduleWorkflowService::assertActorAuthorizedForTransition()`.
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
