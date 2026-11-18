<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Services\CollectionRouteBoardQuery;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T011, FR-006, US1-2): "Por programar" = `pending_count` del
 * tablero (`CollectionRouteBoardQuery::pending`). Lleva al Planificador en
 * la fecha de hoy con el panel de pendientes abierto.
 */
final class ToScheduleCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'to_schedule';
    }

    public function module(): string
    {
        return 'LOGISTICA';
    }

    public function label(): string
    {
        return 'Por programar';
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
        return CollectionRouteBoardQuery::pending((int) $user->tenant_organization_id)->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/collection-routes?date='.$today.'&panel=pending';
    }
}
