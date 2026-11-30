<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Models\CertificateStatus;
use App\Models\User;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 021 (research R6, D-WF-06; FR-007, FR-020, FR-028): transición de
 * `certificates.certificate_status_id` por el motor de Workflow genérico
 * (`entity_type = CERTIFICATE`, `CertificateWorkflowSeeder`). Copia de
 * `WeightDistributionWorkflowService`, **sin** `transitionAsSystem()`: en
 * un certificado siempre firma (DRAFT -> ISSUED) o revoca (ISSUED -> REVOKED)
 * una persona; el borrador lo crea Readiness sin transición (nace DRAFT).
 *
 *   - Flujo único: resuelve SIEMPRE el workflow de sistema
 *     (`resolveFor('CERTIFICATE', null)`); un clon ligado a una organización
 *     se ignora y `WorkflowController::clone()` lo rechaza.
 *   - `transition()` valida el rol del actor contra la transición
 *     (`actorMatchesTransitionRoles`), salvo en DRAFT -> ISSUED (spec 029,
 *     Clarification 11; `isPermissionDriven()`): ahí no hay roles, decide el
 *     permiso de cada casilla (`CertificatePolicy::signSlot()`). La
 *     perspectiva (gestor emisor, staff) y la organización activa las valida
 *     `CertificatePolicy` antes de llegar aquí (doble control; sin
 *     vencimiento desde la spec 029). El staff pasa aquí, como en la 020: el
 *     ADMINISTRADOR de EcoLink revoca cualquiera (D-CER-04) y la policy le
 *     niega firmar.
 *   - Escribe el estado y los atributos en una sola escritura, con el
 *     `WorkflowLog` (`process_type = CERTIFICATE`, tenant = gestor emisor)
 *     en la misma transacción.
 *   - `actorMayIssue()` / `actorMayRevoke()` anticipan el motor para la
 *     policy y el `permissions` del detalle.
 */
class CertificateWorkflowService
{
    public const PROCESS_TYPE = 'CERTIFICATE';

    private const MEMO_KEY = 'certificate_workflow';

    /**
     * @param  array<string, mixed>  $attributes  columnas que se escriben junto con el estado
     */
    public static function transition(Certificate $certificate, User $actor, string $toCode, array $attributes = []): Certificate
    {
        $certificate->loadMissing('status');
        $fromCode = $certificate->status?->code;

        if ($fromCode === $toCode) {
            return $certificate;
        }

        $transition = self::transitionBetween($fromCode, $toCode);

        if ($transition === null) {
            throw ValidationException::withMessages([
                'certificate_status' => ["No existe una transición configurada de {$fromCode} a {$toCode} para este certificado."],
            ]);
        }

        // Spec 029 (Clarification 11): emitir no depende de roles del motor; lo decide el permiso de cada casilla.
        abort_unless(self::isPermissionDriven($fromCode, $toCode) || self::actorMatchesTransitionRoles($actor, $transition), 403, 'El actor no tiene el rol requerido por el workflow configurado para esta transición.');

        $statusId = CertificateStatus::idFor($toCode);

        return DB::transaction(function () use ($certificate, $actor, $fromCode, $toCode, $statusId, $attributes) {
            $certificate->forceFill([...$attributes, 'certificate_status_id' => $statusId])->save();

            WorkflowLog::query()->create([
                'traceability_uuid' => (string) Str::uuid(),
                'tenant_organization_id' => $certificate->gestor_organization_id,
                'user_id' => $actor->id,
                'process_type' => self::PROCESS_TYPE,
                'process_id' => $certificate->id,
                'event_code' => "CERTIFICATE_{$toCode}",
                'event_name' => "Certificado transicionado a {$toCode}",
                'description' => "Transición {$fromCode} -> {$toCode} del certificado '{$certificate->uuid}'.",
                'previous_status' => $fromCode,
                'new_status' => $toCode,
                'severity' => 'INFO',
                'source' => 'api',
            ]);

            return $certificate->fresh();
        });
    }

    /**
     * Spec 029 (Clarification 11): DRAFT -> ISSUED no exige roles del motor
     * (las casillas las autoriza `CertificatePolicy` por permiso); solo que la
     * transición exista.
     */
    public static function actorMayIssue(User $actor): bool
    {
        return self::transitionBetween(CertificateStatus::DRAFT, CertificateStatus::ISSUED) !== null;
    }

    /** Spec 029 (Clarification 11): transiciones que decide el permiso, no el rol del motor. */
    private static function isPermissionDriven(?string $from, string $to): bool
    {
        return $from === CertificateStatus::DRAFT && $to === CertificateStatus::ISSUED;
    }

    /** FR-020 (Clarification 18): si el actor tiene un rol de ISSUED -> REVOKED. */
    public static function actorMayRevoke(User $actor): bool
    {
        return self::actorMayTransition($actor, CertificateStatus::ISSUED, CertificateStatus::REVOKED);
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

    /** Transición del workflow de sistema, con sus roles; memo por petición. */
    private static function transitionBetween(?string $from, string $to): ?WorkflowTransition
    {
        $attributes = request()->attributes;
        $key = self::MEMO_KEY.".transition.{$from}.{$to}";

        if (! $attributes->has($key)) {
            $attributes->set($key, Workflow::resolveFor('CERTIFICATE', null)?->currentVersion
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
     * `WeightDistributionWorkflowService::actorMatchesTransitionRoles()`. El
     * staff pasa aquí; `CertificatePolicy` le niega firmar.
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
