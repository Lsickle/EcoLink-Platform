<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Services\CarrierUnloadFollowUpQuery;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T013, FR-006): "Descargues por resolver" = grupos con remanente
 * pendiente de descargue. Mismo alcance que `GET unload-receptions/
 * pending-unload` (`CarrierUnloadFollowUpQuery`).
 *
 * Spec 019 (T024, R9, FR-023): pierde el desglose "Fuera de tolerancia (30
 * días)", que pasa a `ConciliationsPendingCard`, y su enlace deja de pedir
 * `since=30d` (el filtro sigue existiendo en la lista del transportador).
 */
final class UnloadsToResolveCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'unloads_to_resolve';
    }

    public function module(): string
    {
        return 'LOGISTICA';
    }

    public function label(): string
    {
        return 'Descargues por resolver';
    }

    public function permissions(): array
    {
        return ['transport_schedules.read'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_TENANT;
    }

    public function count(User $user, string $today): int
    {
        return $this->measure($user, $today)['count'];
    }

    public function breakdown(User $user, string $today): array
    {
        return [
            ['key' => 'pending_unload', 'label' => 'Remanentes por descargar', 'count' => CarrierUnloadFollowUpQuery::pendingUnloadGroups($user)->count()],
        ];
    }

    public function measure(User $user, string $today): array
    {
        $breakdown = $this->breakdown($user, $today);

        return ['count' => array_sum(array_column($breakdown, 'count')), 'breakdown' => $breakdown];
    }

    public function href(User $user, string $today): string
    {
        return '/admin/unload-receptions/carrier';
    }
}
