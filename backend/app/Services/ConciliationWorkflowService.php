<?php

namespace App\Services;

use App\Models\Conciliation;
use App\Models\ConciliationStatus;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 019 (research R2, D-WF-06): transición de
 * `conciliations.conciliation_status_id` por el motor de Workflow genérico
 * (`entity_type = CONCILIATION`, `ConciliationWorkflowSeeder`). Copia de
 * `ManifestUnloadWorkflowService`.
 *
 *   - Flujo único (H1, decisión del usuario 2026-11-22): resuelve SIEMPRE
 *     el workflow de sistema (`resolveFor('CONCILIATION', null)`); los clones
 *     ligados a una organización se ignoran y `WorkflowController::clone()`
 *     rechaza clonar CONCILIATION.
 *   - Escribe el estado y los atributos del acuerdo (`agreed_*`,
 *     `awaiting_organization_id = NULL`, `version`) en una sola escritura:
 *     los CHECK de turno y acuerdo exigen que lleguen juntos.
 *   - Siempre valida el rol del actor contra la transición
 *     (`assertActorAuthorizedForTransition`) contra el workflow de sistema. La parte, el
 *     turno, la organización activa y el "no staff" los valida
 *     `ConciliationPolicy` antes de llegar aquí (doble control, R2), y la
 *     policy además exige el mismo rol desde el inicio (`actorMayAgree()`).
 *   - Registra un `WorkflowLog` con `process_type = CONCILIATION` y el tenant
 *     de la transportadora.
 *
 * `Workflow::resolveFor()` se llama SIN `$entityTable`: CONCILIATION tiene
 * un único workflow de sistema, igual que TREATMENT o SERVICE.
 */
class ConciliationWorkflowService
{
    public const PROCESS_TYPE = 'CONCILIATION';

    private const MEMO_KEY = 'conciliation_workflow';

    /**
     * @param  array<string, mixed>  $attributes  columnas que se escriben junto con el estado
     */
    public static function transition(Conciliation $conciliation, User $actor, string $toCode, array $attributes = []): Conciliation
    {
        $conciliation->loadMissing('conciliationStatus');
        $fromCode = $conciliation->conciliationStatus?->code;

        if ($fromCode === $toCode) {
            return $conciliation;
        }

        // Flujo único (H1, research R2): siempre el workflow de sistema. Un clon
        // ligado a una organización (creado fuera de `clone()`, que lo rechaza)
        // se ignora, para que ninguna parte defina qué roles de la otra aceptan.
        $workflow = Workflow::resolveFor('CONCILIATION', null);

        $transition = $workflow?->currentVersion
            ?->transitions()
            ->where('from_status_code', $fromCode)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();

        if ($transition === null) {
            throw ValidationException::withMessages([
                'conciliation_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para esta conciliación."],
            ]);
        }

        self::assertActorAuthorizedForTransition($actor, $transition);

        $statusId = ConciliationStatus::idFor($toCode);

        return DB::transaction(function () use ($conciliation, $actor, $fromCode, $toCode, $statusId, $attributes) {
            $conciliation->forceFill([...$attributes, 'conciliation_status_id' => $statusId])->save();

            self::logWorkflowTransition($conciliation, $actor, $fromCode, $toCode);

            return $conciliation->fresh();
        });
    }

    private static function logWorkflowTransition(Conciliation $conciliation, User $actor, ?string $fromCode, string $toCode): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $conciliation->carrier_organization_id,
            'user_id' => $actor->id,
            'process_type' => self::PROCESS_TYPE,
            'process_id' => $conciliation->id,
            'event_code' => "CONCILIATION_{$toCode}",
            'event_name' => "Conciliación transicionada a {$toCode}",
            'description' => "Transición {$fromCode} -> {$toCode} de la conciliación '{$conciliation->reference_number}'.",
            'previous_status' => $fromCode,
            'new_status' => $toCode,
            'severity' => 'INFO',
            'source' => 'api',
        ]);
    }

    /**
     * Revisión de código (hallazgo 1, R2/R4): si el actor tiene alguno de los
     * roles de la transición OPEN -> AGREED del workflow de sistema (flujo
     * único, H1). `ConciliationPolicy::canManage()` lo exige para abrir,
     * contraproponer, registrar una sola parte y calcular los `permissions`,
     * así quien no puede acordar tampoco puede empezar ni seguir una
     * negociación. `transition()` lo vuelve a verificar al acordar.
     *
     * Memo por petición (request attributes): la transición se resuelve una
     * vez y el resultado por usuario también, para no consultar por fila en la
     * bandeja. Sin transición configurada responde `false` (la aceptación
     * fallaría con 422).
     */
    public static function actorMayAgree(User $actor): bool
    {
        $attributes = request()->attributes;
        $key = self::MEMO_KEY.'.actor.'.$actor->getKey();

        if (! $attributes->has($key)) {
            $transition = self::agreeTransition();
            $attributes->set($key, $transition !== null && self::actorMatchesTransitionRoles($actor, $transition));
        }

        return $attributes->get($key);
    }

    /** OPEN -> AGREED del workflow de sistema, con sus roles; memo por petición. */
    private static function agreeTransition(): ?WorkflowTransition
    {
        $attributes = request()->attributes;
        $key = self::MEMO_KEY.'.agree_transition';

        if (! $attributes->has($key)) {
            $attributes->set($key, Workflow::resolveFor('CONCILIATION', null)?->currentVersion
                ?->transitions()
                ->where('from_status_code', ConciliationStatus::OPEN)
                ->where('to_status_code', ConciliationStatus::AGREED)
                ->with(['roles.role', 'roles.businessRole'])
                ->first());
        }

        return $attributes->get($key);
    }

    /**
     * Mismo criterio exacto que
     * `ManifestUnloadWorkflowService::assertActorAuthorizedForTransition()`.
     * El staff pasa aquí; `ConciliationPolicy::act()` lo bloquea antes.
     */
    private static function assertActorAuthorizedForTransition(User $actor, WorkflowTransition $transition): void
    {
        abort_unless(self::actorMatchesTransitionRoles($actor, $transition), 403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');
    }

    private static function actorMatchesTransitionRoles(User $actor, WorkflowTransition $transition): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        $transitionRoles = $transition->roles;

        if ($transitionRoles->isEmpty()) {
            return true;
        }

        foreach ($transitionRoles as $transitionRole) {
            if ($transitionRole->role_id !== null && $transitionRole->role !== null && $actor->hasRole($transitionRole->role->code)) {
                return true;
            }

            if ($transitionRole->business_role_id !== null
                && $actor->tenantOrganization?->businessRoles()
                    ->where('business_roles.id', $transitionRole->business_role_id)
                    ->wherePivot('is_active', true)
                    ->exists()) {
                return true;
            }
        }

        return false;
    }
}
