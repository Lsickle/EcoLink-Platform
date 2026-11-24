<?php

namespace App\Policies;

use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Services\WeightDistribution\WeightDistributionWorkflowService;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 020 (research R3 y R8): quién ve y quién gestiona una distribución de
 * pesos.
 *
 *   - `view`: la transportadora (`carrier_organization_id`) con
 *     `weight_distributions.read`; la receptora con el permiso solo si la
 *     recepción es PLATFORM (H2 de la 019, `ConciliationPolicy::
 *     partiesClause`); el staff con el permiso. Los generadores no son parte
 *     en modo SUBGESTOR (Clarification 8); en AUTOMATIC, el generador en
 *     autotransporte es la transportadora.
 *   - `manage` (guardar, confirmar, plantilla): la transportadora, no staff,
 *     organización activa, modo SUBGESTOR, `weight_distributions.manage`, un
 *     rol de la transición DRAFT -> CONFIRMED
 *     (`WeightDistributionWorkflowService::actorMayConfirm()`) y la
 *     distribución en DRAFT. El motor vuelve a validar el rol al confirmar
 *     (doble control, R2).
 *   - `annul` (FR-025, R13, Clarification 21): la transportadora, no staff,
 *     organización activa, `weight_distributions.annul`, un rol de la
 *     transición CONFIRMED -> ANNULLED y la distribución CONFIRMED (no
 *     anulada). Aplica a SUBGESTOR y AUTOMATIC. El motor vuelve a validar el
 *     rol al anular.
 *   - Quien no es parte ni staff recibe `denyAsNotFound()` (404 idéntico);
 *     quien es parte y no puede, 403.
 */
class WeightDistributionPolicy
{
    public const READ_PERMISSION = 'weight_distributions.read';

    public const MANAGE_PERMISSION = 'weight_distributions.manage';

    /** Spec 020 (data-model §6, FR-025): anular una confirmada. */
    public const ANNUL_PERMISSION = 'weight_distributions.annul';

    private const ANNUL_DENIED_MESSAGE = 'No puede anular esta distribución de pesos.';

    private const MANAGE_DENIED_MESSAGE = 'No puede gestionar esta distribución de pesos.';

    /** Contracts §1b: el mismo 404 para un descargue inexistente, mal formado o no visible. */
    public const RECEPTION_NOT_FOUND_MESSAGE = 'No se encontró el descargue.';

    /**
     * R8: espejo en memoria de {@see self::applyVisibility()}
     * (`WeightDistribution::scopeVisibleTo()`); `WeightDistributionPolicyTest`
     * cruza los dos.
     */
    public function view(User $actor, WeightDistribution $distribution): bool
    {
        return $actor->hasPermission(self::READ_PERMISSION) && self::isPartyOrStaff($actor, $distribution);
    }

    /** R8: guardar el borrador, confirmar, descargar y cargar la plantilla. */
    public function manage(User $actor, WeightDistribution $distribution): Response
    {
        if (! self::isPartyOrStaff($actor, $distribution)) {
            return Response::denyAsNotFound(WeightDistribution::NOT_FOUND_MESSAGE);
        }

        return self::canManage($actor, $distribution) ? Response::allow() : Response::deny(self::MANAGE_DENIED_MESSAGE);
    }

    /**
     * Contracts §4b (FR-025): anular. `permissions.annul` del detalle sale de
     * aquí.
     */
    public function annul(User $actor, WeightDistribution $distribution): Response
    {
        if (! self::isPartyOrStaff($actor, $distribution)) {
            return Response::denyAsNotFound(WeightDistribution::NOT_FOUND_MESSAGE);
        }

        $allowed = $distribution->isConfirmed()
            && ! $distribution->isAnnulled()
            && $distribution->statusCode() === WeightDistributionStatus::CONFIRMED
            && self::mayAnnulIgnoringState($actor, $distribution);

        return $allowed ? Response::allow() : Response::deny(self::ANNUL_DENIED_MESSAGE);
    }

    /**
     * Contracts §4b: todo lo de `annul` salvo el estado, para responder 422
     * `NOT_CONFIRMED` / `ALREADY_ANNULLED` (y no 403) a quien sí podría
     * anularla si estuviera confirmada.
     */
    public static function mayAnnulIgnoringState(User $actor, WeightDistribution $distribution): bool
    {
        return ! $actor->isPlatformStaff()
            && self::isMemberOf($actor, $distribution->carrier_organization_id)
            && $actor->tenantOrganization?->is_active === true
            && $actor->hasPermission(self::ANNUL_PERMISSION)
            && WeightDistributionWorkflowService::actorMayAnnul($actor, $distribution);
    }

    /**
     * FR-026 (Clarification 22, H11): partes de la distribución de un
     * descargue, tenga o no distribución: la transportadora, la receptora si
     * la recepción es PLATFORM y el staff. Mismo criterio que
     * {@see self::isPartyOrStaff()}, sobre la recepción.
     */
    public static function isPartyOfReceptionOrStaff(User $actor, UnloadReception $reception): bool
    {
        if ($actor->isPlatformStaff() || self::isMemberOf($actor, $reception->tenant_organization_id)) {
            return true;
        }

        return self::isMemberOf($actor, $reception->receiving_organization_id) && $reception->isPlatform();
    }

    /**
     * T025b (contracts §1b, FR-024): "Solicitar distribución" de un
     * descargue. La transportadora, no staff, con la organización activa y
     * `weight_distributions.manage`. La receptora (PLATFORM) y el staff ven
     * el descargue y reciben 403; los demás (incluida la receptora de una
     * EXTERNAL), el 404 idéntico. Se invoca con
     * `[WeightDistribution::class, $reception]` (la recepción tiene su propia
     * policy).
     */
    public function request(User $actor, UnloadReception $reception): Response
    {
        $isCarrier = self::isMemberOf($actor, $reception->tenant_organization_id);
        $isReceiver = self::isMemberOf($actor, $reception->receiving_organization_id) && $reception->isPlatform();

        if (! $actor->isPlatformStaff() && ! $isCarrier && ! $isReceiver) {
            return Response::denyAsNotFound(self::RECEPTION_NOT_FOUND_MESSAGE);
        }

        $allowed = ! $actor->isPlatformStaff()
            && $isCarrier
            && $actor->tenantOrganization?->is_active === true
            && $actor->hasPermission(self::MANAGE_PERMISSION);

        return $allowed ? Response::allow() : Response::deny('No puede solicitar la distribución de este descargue.');
    }

    /**
     * Si el actor es parte (o staff), sin mirar el permiso: decide entre el
     * 403 y el 404 idéntico. El lado receptor solo si la recepción es
     * PLATFORM. Espejo en memoria de {@see self::applyVisibility()}.
     */
    public static function isPartyOrStaff(User $actor, WeightDistribution $distribution): bool
    {
        if ($actor->isPlatformStaff() || self::isMemberOf($actor, $distribution->carrier_organization_id)) {
            return true;
        }

        return self::isMemberOf($actor, $distribution->receiving_organization_id)
            && $distribution->reception?->isPlatform() === true;
    }

    /**
     * R8: definición ÚNICA, del lado SQL, de quién ve una distribución. Sin
     * `weight_distributions.read` o sin organización, nada; el staff con el
     * permiso, todo; los demás, la transportadora o la receptora de una
     * recepción PLATFORM (`ConciliationPolicy::partiesClause`, H2).
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query
     * @param  string  $receptionRelation  relación de `$query` hacia `unload_receptions`
     */
    public static function applyVisibility(Builder $query, User $actor, string $carrierColumn, string $receiverColumn, string $receptionRelation): void
    {
        if (! $actor->hasPermission(self::READ_PERMISSION)) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($actor->isPlatformStaff()) {
            return;
        }

        if ($actor->tenant_organization_id === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        ConciliationPolicy::partiesClause(
            $query, $actor->tenant_organization_id, $carrierColumn, $receiverColumn,
            fn (Builder $receiver) => $receiver->whereHas($receptionRelation, fn (Builder $reception) => $reception->where('mode', UnloadReception::MODE_PLATFORM)),
        );
    }

    private static function canManage(User $actor, WeightDistribution $distribution): bool
    {
        return self::mayActOn($actor, $distribution)
            && ! $distribution->isConfirmed()
            && $distribution->statusCode() === WeightDistributionStatus::DRAFT;
    }

    /**
     * T016 (contracts §3, §4): todo lo de `manage` salvo el estado. Sirve
     * para responder 422 `CONFIRMED_IMMUTABLE` (y no 403) a quien sí podría
     * gestionarla si siguiera en borrador.
     */
    public static function mayActOn(User $actor, WeightDistribution $distribution): bool
    {
        return ! $actor->isPlatformStaff()
            && $actor->tenant_organization_id !== null
            && $actor->tenant_organization_id === $distribution->carrier_organization_id
            && $actor->tenantOrganization?->is_active === true
            && $distribution->mode === WeightDistribution::MODE_SUBGESTOR
            && $actor->hasPermission(self::MANAGE_PERMISSION)
            && WeightDistributionWorkflowService::actorMayConfirm($actor, $distribution);
    }

    private static function isMemberOf(User $actor, ?int $organizationId): bool
    {
        return $actor->tenant_organization_id !== null && $actor->tenant_organization_id === $organizationId;
    }
}
