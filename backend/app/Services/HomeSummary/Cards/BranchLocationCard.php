<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\Branch;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 017 (T037a, aclaración 25): base de las dos tarjetas de sedes por
 * confirmar -- una por pestaña de `GET branches/location-review` --, con el
 * desglose sin ubicación (NONE) / por confirmar (PENDING), que es el filtro
 * por defecto de la vista.
 */
abstract class BranchLocationCard extends HomeSummaryCard
{
    private const STATUS_LABELS = [Branch::LOCATION_NONE => 'Sin ubicación', Branch::LOCATION_PENDING => 'Por confirmar'];

    /** Alcance de la pestaña (`BranchLocationReviewQuery`). */
    abstract protected function scope(User $user): Builder;

    public function module(): string
    {
        return 'ORGANIZACION';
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
        return $this->measure($user, $today)['breakdown'];
    }

    public function measure(User $user, string $today): array
    {
        $totals = $this->scope($user)
            ->whereIn('location_status', array_keys(self::STATUS_LABELS))
            ->toBase()
            ->selectRaw('location_status, count(*) as total')
            ->groupBy('location_status')
            ->pluck('total', 'location_status');

        $breakdown = array_map(
            fn (string $status) => ['key' => $status, 'label' => self::STATUS_LABELS[$status], 'count' => (int) ($totals[$status] ?? 0)],
            array_keys(self::STATUS_LABELS),
        );

        return ['count' => array_sum(array_column($breakdown, 'count')), 'breakdown' => $breakdown];
    }
}
