<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\Organization;
use App\Models\TransportSchedule;
use App\Models\User;
use App\Models\WasteServiceRequest;

/**
 * Spec 012b (FR-006 opción B, research R6.2): quién ve y quién confirma la
 * UBICACIÓN de una sede. No es `BranchPolicy`: la organización que programa
 * escribe solo la ubicación, nunca la dirección ni otro dato de la sede
 * ("Muelles" usa otra Policy, `BranchLocationPolicy`; de ahí el prefijo).
 *
 *   - dueña (`manageAsOwner`): `branches.update` + misma organización, o staff;
 *   - programadora (`manageAsScheduler`): las 4 condiciones a la vez:
 *       1. `transport_schedules.update` (ADMINISTRADOR, LOGÍSTICA);
 *       2. organización distinta de la dueña;
 *       3. la dueña es Generador (`can_generate_waste`);
 *       4. una solicitud APROBADA que esa organización puede programar en la
 *          sede (`schedulableBy`, la regla de `SchedulingAuthorization`), o
 *          una recolección activa de la sede en un recorrido TRIP no
 *          finalizado de esa organización;
 *   - ver (`view`): dueña con `branches.read` o programadora autorizada. El
 *     controlador responde 404 al resto (no revela la sede).
 *
 * "Prevalece" (FR-006): la confirmación de la dueña bloquea a la programadora
 * (409 en el controlador); entre programadoras no hay prioridad (P3).
 */
class BranchGeolocationPolicy
{
    /** @var array<string, bool> memo por actor y sede (listados sin repetir consultas) */
    private array $schedulerMemo = [];

    public function view(User $actor, Branch $branch): bool
    {
        return ($actor->hasPermission('branches.read') && $branch->isAccessibleBy($actor))
            || $this->manageAsScheduler($actor, $branch);
    }

    public function manageAsOwner(User $actor, Branch $branch): bool
    {
        return $actor->hasPermission('branches.update') && $branch->isAccessibleBy($actor);
    }

    public function manageAsScheduler(User $actor, Branch $branch): bool
    {
        $key = $actor->id.':'.$branch->id;

        return $this->schedulerMemo[$key] ??= $this->resolveScheduler($actor, $branch);
    }

    /** Puede escribir la ubicación (dueña o programadora), sin contar la precedencia. */
    public function manage(User $actor, Branch $branch): bool
    {
        return $this->manageAsOwner($actor, $branch) || $this->manageAsScheduler($actor, $branch);
    }

    /**
     * FR-006 "prevalece": la programadora no puede confirmar ni sugerir sobre
     * una ubicación que confirmó la dueña. NULL si puede; si no, el motivo.
     */
    public function blockedReason(User $actor, Branch $branch): ?string
    {
        if ($this->manageAsOwner($actor, $branch)) {
            return null;
        }

        return $this->manageAsScheduler($actor, $branch) && $branch->isLocationConfirmedByOwner() ? 'LOCATION_CONFIRMED_BY_OWNER' : null;
    }

    public function canConfirm(User $actor, Branch $branch): bool
    {
        return $this->manage($actor, $branch) && $this->blockedReason($actor, $branch) === null;
    }

    private function resolveScheduler(User $actor, Branch $branch): bool
    {
        $organizationId = $actor->tenant_organization_id;

        if ($organizationId === null
            || (int) $organizationId === (int) $branch->organization_id
            || ! $actor->hasPermission('transport_schedules.update')) {
            return false;
        }

        $ownerIsGenerator = Organization::query()
            ->whereKey($branch->organization_id)
            ->withCapability('can_generate_waste')
            ->exists();

        if (! $ownerIsGenerator) {
            return false;
        }

        return self::schedulableRequests((int) $organizationId)->where('branch_id', $branch->id)->exists()
            || self::activeRouteCollections((int) $organizationId)->where('source_branch_id', $branch->id)->exists();
    }

    /** Solicitudes APROBADAS que `$organizationId` puede programar (misma regla que pendientes). */
    public static function schedulableRequests(int $organizationId)
    {
        return WasteServiceRequest::query()
            ->whereHas('serviceStatus', fn ($query) => $query->where('code', 'APPROVED'))
            ->schedulableBy($organizationId);
    }

    /** Recolecciones activas en recorridos TRIP no finalizados de `$organizationId`. */
    public static function activeRouteCollections(int $organizationId)
    {
        return TransportSchedule::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->whereHas('transportStatus', fn ($query) => $query->whereNotIn('code', ['FIN', 'CANC']))
            ->whereIn('id', fn ($query) => $query->select('transport_route_stops.transport_schedule_id')
                ->from('transport_route_stops')
                ->join('transport_routes', 'transport_routes.id', '=', 'transport_route_stops.transport_route_id')
                ->where('transport_routes.route_kind', 'TRIP')
                ->where('transport_routes.organization_id', $organizationId)
                ->whereNull('transport_routes.deleted_at')
                ->whereNotNull('transport_route_stops.transport_schedule_id'));
    }
}
