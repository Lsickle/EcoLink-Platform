<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\Organization;
use App\Models\User;
use App\Services\HomeSummary\HomeSummaryCard;

/**
 * Spec 017 (T030, FR-015, aclaración 4): "Organizaciones por revisar" =
 * Prospecto (PRO) sin activar, con el mismo filtro que
 * `GET organizations?status=PRO&active=0`. Solo exige ser personal de
 * EcoLink, como `OrganizationController@index` y el ítem del menú.
 */
final class OrganizationsToReviewCard extends HomeSummaryCard
{
    public const STATUS_CODE = 'PRO';

    public function key(): string
    {
        return 'organizations_to_review';
    }

    public function module(): string
    {
        return self::MODULE_PLATFORM;
    }

    public function label(): string
    {
        return 'Organizaciones por revisar';
    }

    public function permissions(): array
    {
        return [];
    }

    public function audience(): string
    {
        return self::AUDIENCE_STAFF;
    }

    public function count(User $user, string $today): int
    {
        return Organization::query()->withStatusCode(self::STATUS_CODE)->where('is_active', false)->count();
    }

    public function href(User $user, string $today): string
    {
        return '/admin/organizations?status='.self::STATUS_CODE.'&active=0';
    }
}
