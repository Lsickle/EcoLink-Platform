<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Services\BranchLocationReviewQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 017 (T037a, aclaraciones 18 y 25): "Sedes propias por confirmar" =
 * pestaña Propias (`scope=own`, `branches.read`), solo para quien puede
 * confirmar ahí la ubicación (`branches.update`,
 * `BranchGeolocationPolicy::manageAsOwner`).
 */
final class OwnBranchesToConfirmCard extends BranchLocationCard
{
    public function key(): string
    {
        return 'own_branches_to_confirm';
    }

    public function label(): string
    {
        return 'Sedes propias por confirmar';
    }

    public function permissions(): array
    {
        return ['branches.read'];
    }

    public function requiredPermissions(): array
    {
        return ['branches.update'];
    }

    protected function scope(User $user): Builder
    {
        return BranchLocationReviewQuery::own($user->tenant_organization_id === null ? null : (int) $user->tenant_organization_id);
    }

    public function href(User $user, string $today): string
    {
        return '/admin/branches/location-review?scope=own';
    }
}
