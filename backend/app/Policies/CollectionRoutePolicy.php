<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 012 (FR-013, FR-015, FR-016, FR-017, research R3/R14): quién ve y
 * quién opera un recorrido de recolección (`transport_routes.route_kind =
 * TRIP`). Reutiliza los permisos de programación de transporte, sin códigos
 * nuevos (supuesto de la spec):
 *   - `transport_schedules.read`: tablero, editor y vista de solo lectura;
 *   - `.create`: crear; `.update`: editar, confirmar, ejecutar, finalizar;
 *   - `.cancel`: cancelar.
 *
 * La autorización fina es por organización: escribe solo la organización
 * dueña del recorrido (la que programa) y el personal de EcoLink. El Gestor
 * de una solicitud de cadena solo LEE, con la vista filtrada
 * `CollectionRouteReadOnlyView`; en la delegada el Gestor de referencia no
 * ve nada (FR-017).
 */
class CollectionRoutePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('transport_schedules.read');
    }

    public function create(User $actor, ?int $organizationId): bool
    {
        if (! $actor->hasPermission('transport_schedules.create') || $organizationId === null) {
            return false;
        }

        if (! $actor->isPlatformStaff() && $organizationId !== $actor->tenant_organization_id) {
            return false;
        }

        return Organization::query()->find($organizationId)?->hasCapability('can_transport_waste') ?? false;
    }

    /**
     * Plantas para el descargue (`GET /collection-routes/unload-branches`):
     * quien puede programar -- crear o editar un recorrido -- para una
     * organización que transporta. El Generador y el usuario sin
     * organización reciben 403.
     */
    public function listUnloadBranches(User $actor, ?int $organizationId): bool
    {
        if ($organizationId === null || ! ($actor->hasPermission('transport_schedules.create') || $actor->hasPermission('transport_schedules.update'))) {
            return false;
        }

        if (! $actor->isPlatformStaff() && $organizationId !== $actor->tenant_organization_id) {
            return false;
        }

        return Organization::query()->find($organizationId)?->hasCapability('can_transport_waste') ?? false;
    }

    /** Vista completa: la organización que programa o EcoLink. */
    public function view(User $actor, TransportRoute $route): bool
    {
        return $actor->hasPermission('transport_schedules.read') && $route->isTrip() && $route->isAccessibleBy($actor);
    }

    /** Editar, confirmar, ejecutar y finalizar (`update`) o cancelar (`cancel`). */
    public function manage(User $actor, TransportRoute $route, string $permission = 'transport_schedules.update'): bool
    {
        return $actor->hasPermission($permission) && $route->isTrip() && $route->isAccessibleBy($actor);
    }

    /**
     * FR-016/FR-017 (research R3): el Gestor de una solicitud de CADENA ve en
     * solo lectura el recorrido del Subgestor que la incluye. Solo con
     * `flow_type = CHAIN` (fijado al enviar); una delegada nunca entra.
     * Tampoco ve un Borrador: es trabajo en curso de quien programa (mismo
     * criterio que el resto de documentos del proyecto).
     */
    public function viewAsChainGestor(User $actor, TransportRoute $route): bool
    {
        $tenantId = $actor->tenant_organization_id;

        return $tenantId !== null
            && ! $actor->isPlatformStaff()
            && $actor->hasPermission('transport_schedules.read')
            && $route->isTrip()
            && $route->organization_id !== $tenantId
            && self::chainGestorRoutes($tenantId)->whereKey($route->id)->exists();
    }

    /**
     * Recorridos (no Borrador) que incluyen al menos una recolección de una
     * solicitud de cadena cuyo Gestor es `$gestorOrganizationId`.
     */
    public static function chainGestorRoutes(int $gestorOrganizationId): Builder
    {
        return TransportRoute::query()
            ->trips()
            ->where('organization_id', '!=', $gestorOrganizationId)
            ->whereHas('transportStatus', fn ($query) => $query->where('code', '!=', 'BOR'))
            ->whereHas('stops.transportSchedule.wasteServiceRequest', fn ($query) => $query
                ->where('flow_type', WasteServiceRequest::FLOW_CHAIN)
                ->where('gestor_organization_id', $gestorOrganizationId));
    }
}
