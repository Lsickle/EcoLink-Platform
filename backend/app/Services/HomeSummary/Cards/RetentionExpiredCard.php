<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\ManifestLoad;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T030, FR-015, aclaración 7): "Manifiestos con conservación
 * vencida" (spec 013 FR-022), solo personal de EcoLink con
 * `manifest_loads.read` (`ManifestLoadPolicy::viewRetentionExpired`), con el
 * mismo alcance que el listado (`ManifestLoad::scopeRetentionExpired`).
 */
final class RetentionExpiredCard extends HomeSummaryCard
{
    public function key(): string
    {
        return 'retention_expired';
    }

    public function module(): string
    {
        return self::MODULE_PLATFORM;
    }

    public function label(): string
    {
        return 'Manifiestos con conservación vencida';
    }

    public function permissions(): array
    {
        return ['manifest_loads.read'];
    }

    public function audience(): string
    {
        return self::AUDIENCE_STAFF;
    }

    public function count(User $user, string $today): int
    {
        return ManifestLoad::query()->retentionExpired()->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/manifest-loads/retention-expired';
    }
}
