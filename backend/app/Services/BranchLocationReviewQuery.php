<?php

namespace App\Services;

use App\Models\Branch;
use App\Policies\BranchGeolocationPolicy;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 017 (T014, research R2): alcances de "Sedes por confirmar" (spec 012b
 * US6-2, `BranchGeolocationController@review`) extraídos sin cambiar su
 * comportamiento, para que la tarjeta de Inicio y la vista cuenten con el
 * mismo código (SC-002). Los dos alcances son disjuntos (`schedulable`
 * excluye las sedes propias).
 */
final class BranchLocationReviewQuery
{
    /**
     * `scope=own`: sedes de la organización. Hallazgo #4 (T033): con
     * `$organizationId` NULL no devuelve nada, salvo que el llamador indique
     * explícitamente `$allOrganizations` (personal de EcoLink sin filtro).
     */
    public static function own(?int $organizationId, bool $allOrganizations = false): Builder
    {
        return Branch::query()->when(
            $organizationId !== null,
            fn (Builder $query) => $query->where('organization_id', $organizationId),
            fn (Builder $query) => $allOrganizations ? $query : $query->whereRaw('1 = 0'),
        );
    }

    /**
     * `scope=schedulable`: sedes de Generadores clientes que la organización
     * puede confirmar (`BranchGeolocationPolicy::manageAsScheduler` en consulta).
     */
    public static function schedulable(int $organizationId): Builder
    {
        return Branch::query()
            ->where('organization_id', '!=', $organizationId)
            ->whereHas('organization', fn (Builder $query) => $query->withCapability('can_generate_waste'))
            ->where(fn (Builder $query) => $query
                ->whereIn('id', BranchGeolocationPolicy::schedulableRequests($organizationId)->select('branch_id'))
                ->orWhereIn('id', BranchGeolocationPolicy::activeRouteCollections($organizationId)->select('source_branch_id')));
    }
}
