<?php

namespace App\Services\HomeSummary\Cards;

use App\Models\User;
use App\Services\BranchLocationReviewQuery;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 017 (T037a, aclaraciones 18 y 25): "Sedes de clientes por confirmar" =
 * pestaña Clientes (`scope=schedulable`). `transport_schedules.update` es el
 * permiso de la pestaña y el de confirmar
 * (`BranchGeolocationPolicy::manageAsScheduler`); sus demás condiciones son el
 * mismo alcance de la pestaña, y el bloqueo "confirmó la dueña" solo afecta a
 * sedes ya confirmadas, que no se cuentan.
 */
final class ClientBranchesToConfirmCard extends BranchLocationCard
{
    public function key(): string
    {
        return 'client_branches_to_confirm';
    }

    public function label(): string
    {
        return 'Sedes de clientes por confirmar';
    }

    public function permissions(): array
    {
        return ['transport_schedules.update'];
    }

    protected function scope(User $user): Builder
    {
        return $user->tenant_organization_id === null
            ? BranchLocationReviewQuery::own(null)
            : BranchLocationReviewQuery::schedulable((int) $user->tenant_organization_id);
    }

    public function href(User $user, string $today): string
    {
        return '/admin/branches/location-review?scope=schedulable';
    }
}
