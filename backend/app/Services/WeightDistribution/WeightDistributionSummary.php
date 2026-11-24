<?php

namespace App\Services\WeightDistribution;

use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Policies\WeightDistributionPolicy;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 020 (US4, T042; contracts §7, FR-023, FR-024): estado de la
 * distribución de un descargue para las pantallas de la recepción (spec 015)
 * y de la conciliación (spec 019).
 *
 *   - `AWAITING_CONCILIATION`: cerrado, sin distribución y con un grupo que
 *     requiere conciliación sin acordar (o sin abrir);
 *   - `NOT_PREPARED`: cerrado, con base en todos los grupos y sin
 *     distribución (la preparación falló o no corrió); `can_request` dice si
 *     el actor puede "Solicitar distribución" (contracts §1b);
 *   - `PENDING` (sin borrador guardado), `DRAFT` o `CONFIRMED`: con
 *     distribución.
 *
 * Describe la distribución VIGENTE (`UnloadReception::weightDistribution`
 * excluye las anuladas, FR-025). FR-026 (Clarification 22, H11): `null` para
 * quien ve la recepción sin ser parte de la distribución
 * (`WeightDistributionPolicy::isPartyOfReceptionOrStaff`: transportadora,
 * receptora de una PLATFORM o staff), como la tripulación de otra
 * organización o quien solo ve el recorrido.
 *
 * `null` si el descargue no está cerrado. Sin `weight_distributions.read`,
 * solo `status` (H7 de la 019); el `uuid` solo si además el actor la ve
 * (`WeightDistributionPolicy::view`). Todo en memoria sobre las relaciones de
 * {@see self::RECEPTION_RELATIONS} (sin N+1).
 */
final class WeightDistributionSummary
{
    public const AWAITING_CONCILIATION = 'AWAITING_CONCILIATION';

    public const NOT_PREPARED = 'NOT_PREPARED';

    public const PENDING = 'PENDING';

    public const DRAFT = 'DRAFT';

    public const CONFIRMED = 'CONFIRMED';

    /**
     * La distribución vigente de la recepción y su estado. Quien ya carga los
     * grupos con su conciliación (`UnloadReceptionResource`) solo necesita
     * estas.
     */
    public const DISTRIBUTION_RELATIONS = [
        'weightDistribution:id,uuid,unload_reception_id,mode,weight_distribution_status_id,draft_saved_at,confirmed_at,carrier_organization_id,receiving_organization_id',
        'weightDistribution.status:id,code',
    ];

    /** Relaciones de la recepción que necesita {@see self::for()}. */
    public const RECEPTION_RELATIONS = [
        'groups:id,unload_reception_id,requires_conciliation,received_weight_kg',
        'groups.conciliation:id,unload_reception_group_id,agreed_at,agreed_quantity_kg',
        ...self::DISTRIBUTION_RELATIONS,
    ];

    /**
     * {@see self::RECEPTION_RELATIONS} bajo la relación `$prefix` hacia la
     * recepción (p. ej. `reception` desde una conciliación).
     *
     * @return list<string>
     */
    public static function receptionRelationsUnder(string $prefix): array
    {
        return array_map(fn (string $relation) => "{$prefix}.{$relation}", self::RECEPTION_RELATIONS);
    }

    /**
     * @return array{status: string, mode?: ?string, uuid?: ?string, can_request?: bool}|null
     */
    public static function for(UnloadReception $reception, User $actor): ?array
    {
        if (! $reception->isClosed() || ! WeightDistributionPolicy::isPartyOfReceptionOrStaff($actor, $reception)) {
            return null;
        }

        $distribution = $reception->weightDistribution;
        $status = $distribution === null ? self::withoutDistribution($reception) : self::statusOf($distribution);

        if ($status === null) {
            return null;
        }

        if (! $actor->hasPermission(WeightDistributionPolicy::READ_PERMISSION)) {
            return ['status' => $status];
        }

        $distribution?->setRelation('reception', $reception);

        return [
            'status' => $status,
            'mode' => $distribution?->mode,
            'uuid' => $distribution !== null && Gate::forUser($actor)->allows('view', $distribution) ? $distribution->uuid : null,
            'can_request' => $status === self::NOT_PREPARED && Gate::forUser($actor)->allows('request', [WeightDistribution::class, $reception]),
        ];
    }

    public static function statusOf(WeightDistribution $distribution): string
    {
        if ($distribution->isConfirmed() || $distribution->status?->code === WeightDistributionStatus::CONFIRMED) {
            return self::CONFIRMED;
        }

        return $distribution->draft_saved_at === null ? self::PENDING : self::DRAFT;
    }

    /** FR-001: misma regla de base que `WeightDistributionReadiness` (`conciliatedWeightKg()`). */
    private static function withoutDistribution(UnloadReception $reception): ?string
    {
        $groups = $reception->groups;

        if ($groups->isEmpty()) {
            return null;
        }

        if ($groups->contains(fn (UnloadReceptionGroup $group) => $group->requires_conciliation && $group->conciliatedWeightKg() === null)) {
            return self::AWAITING_CONCILIATION;
        }

        return $groups->every(fn (UnloadReceptionGroup $group) => $group->conciliatedWeightKg() !== null) ? self::NOT_PREPARED : null;
    }
}
