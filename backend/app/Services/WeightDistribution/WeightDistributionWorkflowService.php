<?php

namespace App\Services\WeightDistribution;

use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Spec 020 (research R2, D-WF-06): transición de
 * `weight_distributions.weight_distribution_status_id` por el motor de
 * Workflow genérico (`entity_type = WEIGHT_DISTRIBUTION`,
 * `WeightDistributionWorkflowSeeder`). Copia de `ConciliationWorkflowService`.
 *
 *   - Flujo único (R2, como la 019): resuelve SIEMPRE el workflow de sistema
 *     (`resolveFor('WEIGHT_DISTRIBUTION', null)`); un clon ligado a una
 *     organización se ignora y `WorkflowController::clone()` lo rechaza.
 *   - `transition()`: la confirmación del Subgestor. Valida el rol del actor
 *     contra la transición (`assertActorAuthorizedForTransition`); la parte,
 *     el modo y la organización activa los valida `WeightDistributionPolicy`
 *     antes de llegar aquí (doble control).
 *   - `transitionAsSystem()`: la distribución automática (R3). No hay persona
 *     que confirme, así que no revisa roles; el `WorkflowLog` queda con
 *     `source = system` y `user_id` = el usuario cuya acción la disparó
 *     (cierre o acuerdo), solo para trazar. H3 (revisión T047): solo acepta
 *     una distribución AUTOMATIC y solo DRAFT -> CONFIRMED (T058 A2); si
 *     no, lanza `LogicException` sin escribir nada.
 *   - La anulación (CONFIRMED -> ANNULLED, R13, FR-025) va por
 *     `transition()`, con revisión de rol; `actorMayAnnul()` la anticipa para
 *     la policy.
 *   - Escribe el estado y los atributos de la confirmación en una sola
 *     escritura, con el `WorkflowLog` (`process_type = WEIGHT_DISTRIBUTION`,
 *     tenant de la transportadora) en la misma transacción.
 */
class WeightDistributionWorkflowService
{
    public const PROCESS_TYPE = 'WEIGHT_DISTRIBUTION';

    private const MEMO_KEY = 'weight_distribution_workflow';

    /**
     * @param  array<string, mixed>  $attributes  columnas que se escriben junto con el estado
     */
    public static function transition(WeightDistribution $distribution, User $actor, string $toCode, array $attributes = []): WeightDistribution
    {
        return self::apply($distribution, $actor, $toCode, $attributes, asSystem: false);
    }

    /**
     * R2/R3: confirmación automática, sin revisión de rol.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function transitionAsSystem(WeightDistribution $distribution, ?User $trigger, string $toCode, array $attributes = []): WeightDistribution
    {
        if (! $distribution->isAutomatic()) {
            throw new LogicException("transitionAsSystem solo aplica a una distribución AUTOMATIC; la {$distribution->id} es {$distribution->mode} (spec 020, H3).");
        }

        // T058 A2: el sistema solo confirma (DRAFT -> CONFIRMED); la anulación
        // pasa siempre por `transition()` con revisión de rol.
        $fromCode = $distribution->loadMissing('status')->status?->code;

        if ($fromCode !== WeightDistributionStatus::DRAFT || $toCode !== WeightDistributionStatus::CONFIRMED) {
            throw new LogicException("transitionAsSystem solo hace DRAFT -> CONFIRMED; se pidió {$fromCode} -> {$toCode} para la {$distribution->id} (spec 020, T058 A2).");
        }

        return self::apply($distribution, $trigger, $toCode, $attributes, asSystem: true);
    }

    /**
     * R2/R8: si el actor tiene alguno de los roles de la transición
     * DRAFT -> CONFIRMED del workflow de sistema. `WeightDistributionPolicy::
     * manage()` lo exige: quien no puede confirmar tampoco guarda borradores.
     * Memo por petición; sin transición configurada responde `false`.
     */
    public static function actorMayConfirm(User $actor, WeightDistribution $distribution): bool
    {
        return self::actorMayTransition($actor, WeightDistributionStatus::DRAFT, WeightDistributionStatus::CONFIRMED);
    }

    /**
     * R13 (FR-025): si el actor tiene alguno de los roles de la transición
     * CONFIRMED -> ANNULLED del workflow de sistema. Lo exige
     * `WeightDistributionPolicy::annul()`; el motor lo vuelve a validar al
     * anular.
     */
    public static function actorMayAnnul(User $actor, WeightDistribution $distribution): bool
    {
        return self::actorMayTransition($actor, WeightDistributionStatus::CONFIRMED, WeightDistributionStatus::ANNULLED);
    }

    /** Memo por petición; sin transición configurada responde `false`. */
    private static function actorMayTransition(User $actor, string $from, string $to): bool
    {
        $attributes = request()->attributes;
        $key = self::MEMO_KEY.".actor.{$actor->getKey()}.{$from}.{$to}";

        if (! $attributes->has($key)) {
            $transition = self::transitionBetween($from, $to);
            $attributes->set($key, $transition !== null && self::actorMatchesTransitionRoles($actor, $transition));
        }

        return $attributes->get($key);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private static function apply(WeightDistribution $distribution, ?User $actor, string $toCode, array $attributes, bool $asSystem): WeightDistribution
    {
        $distribution->loadMissing('status');
        $fromCode = $distribution->status?->code;

        if ($fromCode === $toCode) {
            return $distribution;
        }

        $transition = Workflow::resolveFor('WEIGHT_DISTRIBUTION', null)?->currentVersion
            ?->transitions()
            ->where('from_status_code', $fromCode)
            ->where('to_status_code', $toCode)
            ->with(['roles.role', 'roles.businessRole'])
            ->first();

        if ($transition === null) {
            throw ValidationException::withMessages([
                'weight_distribution_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para esta distribución de pesos."],
            ]);
        }

        if (! $asSystem) {
            abort_unless($actor !== null && self::actorMatchesTransitionRoles($actor, $transition), 403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');
        }

        $statusId = WeightDistributionStatus::idFor($toCode);

        return DB::transaction(function () use ($distribution, $actor, $fromCode, $toCode, $statusId, $attributes, $asSystem) {
            $distribution->forceFill([...$attributes, 'weight_distribution_status_id' => $statusId])->save();

            WorkflowLog::query()->create([
                'traceability_uuid' => (string) Str::uuid(),
                'tenant_organization_id' => $distribution->carrier_organization_id,
                'user_id' => $actor?->id,
                'process_type' => self::PROCESS_TYPE,
                'process_id' => $distribution->id,
                'event_code' => "WEIGHT_DISTRIBUTION_{$toCode}",
                'event_name' => "Distribución de pesos transicionada a {$toCode}",
                'description' => "Transición {$fromCode} -> {$toCode} de la distribución de pesos '{$distribution->uuid}'"
                    .($asSystem ? ' (automática).' : '.'),
                'previous_status' => $fromCode,
                'new_status' => $toCode,
                'severity' => 'INFO',
                'source' => $asSystem ? 'system' : 'api',
            ]);

            return $distribution->fresh();
        });
    }

    /** Transición del workflow de sistema, con sus roles; memo por petición. */
    private static function transitionBetween(string $from, string $to): ?WorkflowTransition
    {
        $attributes = request()->attributes;
        $key = self::MEMO_KEY.".transition.{$from}.{$to}";

        if (! $attributes->has($key)) {
            $attributes->set($key, Workflow::resolveFor('WEIGHT_DISTRIBUTION', null)?->currentVersion
                ?->transitions()
                ->where('from_status_code', $from)
                ->where('to_status_code', $to)
                ->with(['roles.role', 'roles.businessRole'])
                ->first());
        }

        return $attributes->get($key);
    }

    /**
     * Mismo criterio exacto que
     * `ConciliationWorkflowService::actorMatchesTransitionRoles()`. El staff
     * pasa aquí; `WeightDistributionPolicy::manage()` lo bloquea antes.
     */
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
