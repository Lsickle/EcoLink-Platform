<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Services\CollectionRouteBoardQuery;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T010, FR-006, US1-1): "Recorridos de hoy". Mismo alcance que el
 * tablero del Planificador (`CollectionRouteBoardQuery::routesOn`), solo los
 * estados en curso del día, con desglose por estado. Lleva al Planificador
 * en la fecha de hoy.
 */
final class RoutesTodayCard extends HomeSummaryCard
{
    /** Estados que cuentan, en el orden del desglose (data-model "Estados que cuentan"). */
    private const STATUS_LABELS = ['BOR' => 'Borradores', 'CONF' => 'Confirmados', 'EJEC' => 'En ruta'];

    public function key(): string
    {
        return 'routes_today';
    }

    public function module(): string
    {
        return 'LOGISTICA';
    }

    public function label(): string
    {
        return 'Recorridos de hoy';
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
        return array_sum(array_column($this->breakdown($user, $today), 'count'));
    }

    public function breakdown(User $user, string $today): array
    {
        $totals = CollectionRouteBoardQuery::routesOn((int) $user->tenant_organization_id, $today)
            ->join('transport_statuses', 'transport_statuses.id', '=', 'transport_routes.transport_status_id')
            ->whereIn('transport_statuses.code', array_keys(self::STATUS_LABELS))
            ->toBase()
            ->selectRaw('transport_statuses.code as code, count(*) as total')
            ->groupBy('transport_statuses.code')
            ->pluck('total', 'code');

        return array_map(
            fn (string $code) => ['key' => $code, 'label' => self::STATUS_LABELS[$code], 'count' => (int) ($totals[$code] ?? 0)],
            array_keys(self::STATUS_LABELS),
        );
    }

    public function measure(User $user, string $today): array
    {
        $breakdown = $this->breakdown($user, $today);

        return ['count' => array_sum(array_column($breakdown, 'count')), 'breakdown' => $breakdown];
    }

    public function href(User $user, string $today): string
    {
        return '/admin/collection-routes?date='.$today;
    }
}
