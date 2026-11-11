<?php

namespace App\Services;

use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Módulo Manifiesto de Cargue, Fase 3 -- mecánica de transición de
 * `manifest_loads.manifest_status_id` vía el motor de Workflow genérico
 * (`entity_type=MANIFEST`, `ManifestLoadWorkflowSeeder`). Mismo patrón EXACTO
 * que `TransportScheduleWorkflowService`/`ServiceRequestApprovalService::transitionHeader()`:
 * resuelve `Workflow::resolveFor('MANIFEST', $manifestLoad->carrier_organization_id, 'manifest_loads')`
 * (Fase 5: el 3er argumento desambigua frente al workflow "MANIFEST_UNLOAD"
 * de `manifest_unloads`, que comparte el mismo `entity_type=MANIFEST` -- ver
 * docblock de `Workflow::resolveFor()`), valida que exista una `workflow_transition` real desde el código actual
 * hacia el destino, autoriza al actor contra `workflow_transition_roles`, y
 * deja rastro en `workflow_logs` (`process_type=MANIFEST_LOAD`).
 *
 * Reutilizado TANTO por `ManifestLoadController::generate()`/`startTransit()`/
 * `cancel()` (transiciones humanas, autorizadas por rol LOGÍSTICA) COMO por
 * `ManifestLoadSignatureService::sign()` (transiciones AUTOMÁTICAS
 * Generated->PartiallySigned->Signed, disparadas por la firma en vez de por
 * elección manual del actor -- sembradas SIN `workflow_transition_roles`,
 * mismo criterio que la transición automática SUBMITTED->UNDER_REVIEW de
 * `ServiceRequestWorkflowSeeder`).
 *
 * `tenant_organization_id` del `WorkflowLog` = `carrier_organization_id`
 * (organización DUEÑA del manifiesto, la que programó el transporte) --
 * mismo criterio que el resto de servicios de transición de este proyecto:
 * nunca el tenant del actor, para que el log no quede atribuido a la
 * organización PLATAFORMA cuando actúa platform staff.
 */
class ManifestLoadWorkflowService
{
    /**
     * Spec 013 (research R2.2, hallazgo 2): `$authorizeActor = false` solo lo
     * usan los servicios (emisor, firmas, anulación), cuyo permiso ya validó
     * la política del recorrido o del manifiesto. `$attributes` se guarda en
     * el mismo UPDATE que el estado (p. ej. la anulación, que el CHECK
     * `manifest_loads_void_check` exige junto con `is_active = false`).
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function transition(ManifestLoad $manifestLoad, User $actor, string $toCode, bool $authorizeActor = true, array $attributes = []): ManifestLoad
    {
        // Revisión de código de la spec 013 (carrera en cancel/startTransit): el
        // estado de origen sale SIEMPRE de la base, bajo `lockForUpdate`, no del
        // modelo que trae el llamador (puede estar viejo). `version`, si viene,
        // se recalcula sobre la fila bloqueada.
        return DB::transaction(function () use ($manifestLoad, $actor, $toCode, $authorizeActor, $attributes) {
            $locked = ManifestLoad::query()->whereKey($manifestLoad->id)->lockForUpdate()->firstOrFail();
            $fromCode = $locked->statusCode();

            if ($fromCode === $toCode) {
                return $locked;
            }

            $workflow = Workflow::resolveFor('MANIFEST', $locked->carrier_organization_id, 'manifest_loads');

            $transition = $workflow?->currentVersion
                ?->transitions()
                ->where('from_status_code', $fromCode)
                ->where('to_status_code', $toCode)
                ->with(['roles.role', 'roles.businessRole'])
                ->first();

            if ($transition === null) {
                throw ValidationException::withMessages([
                    'manifest_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para este manifiesto."],
                ]);
            }

            if ($authorizeActor) {
                self::assertActorAuthorizedForTransition($actor, $transition);
            }

            $attributes = [...$attributes, 'manifest_status_id' => self::resolveManifestStatusId($toCode)];

            if (array_key_exists('version', $attributes)) {
                $attributes['version'] = $locked->version + 1;
            }

            // Hallazgo Medio (revisión de seguridad, 2026-07-19): `is_active` se
            // apaga al llegar a CANCELLED para liberar la programación y mantener
            // `manifest_loads_active_unique` en sincronía. Spec 013 (P2): VOIDED
            // también libera la programación para el reemplazo.
            if ($toCode === 'CANCELLED' || $toCode === 'VOIDED') {
                $attributes['is_active'] = false;
            }

            $locked->forceFill($attributes)->save();

            self::logWorkflowTransition($locked, $actor, $fromCode, $toCode);

            return $locked->fresh();
        });
    }

    private static function resolveManifestStatusId(string $code): int
    {
        $id = ManifestStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo manifest_statuses sin el valor '{$code}' sembrado.");
        }

        return $id;
    }

    private static function logWorkflowTransition(ManifestLoad $manifestLoad, User $actor, ?string $fromCode, string $toCode): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $manifestLoad->carrier_organization_id,
            'user_id' => $actor->id,
            'process_type' => 'MANIFEST_LOAD',
            'process_id' => $manifestLoad->id,
            'event_code' => "MANIFEST_LOAD_{$toCode}",
            'event_name' => "Manifiesto de cargue transicionado a {$toCode}",
            'description' => "Transición {$fromCode} -> {$toCode} del manifiesto de cargue '{$manifestLoad->manifest_number}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }

    /**
     * Mismo criterio exacto que
     * `TransportScheduleWorkflowService::assertActorAuthorizedForTransition()`.
     * Las transiciones automáticas disparadas por la firma
     * (Generated->PartiallySigned->Signed) se siembran SIN
     * `workflow_transition_roles` -- cualquier actor que haya llegado hasta
     * `ManifestLoadSignatureService::sign()` (que YA validó por su cuenta
     * quién puede firmar como generador/conductor) pasa sin restricción
     * adicional aquí.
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
