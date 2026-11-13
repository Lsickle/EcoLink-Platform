<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\TransportPersonnel;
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

    /**
     * Vista completa: la organización que programa o EcoLink. Spec 014 (US3,
     * FR-021, research R7): o el Conductor/Auxiliar
     * (`transport_routes.read_assigned`) asignado al recorrido.
     */
    public function view(User $actor, TransportRoute $route): bool
    {
        if (! $route->isTrip()) {
            return false;
        }

        if ($actor->hasPermission('transport_schedules.read') && $route->isAccessibleBy($actor)) {
            return true;
        }

        return $actor->hasPermission('transport_routes.read_assigned') && self::isAssignedTo($actor, $route);
    }

    /**
     * Spec 014 (US3, FR-021, R7): el actor ve solo lo asignado -- tiene
     * `transport_routes.read_assigned` y NO `transport_schedules.read`
     * (Conductor/Auxiliar). Un usuario con ambos roles ve como Logística.
     */
    public static function seesOnlyAssigned(User $actor): bool
    {
        return ! $actor->hasPermission('transport_schedules.read') && $actor->hasPermission('transport_routes.read_assigned');
    }

    /**
     * Spec 014 (US3, FR-020, FR-023, R6): ficha ligada al actor que da
     * alcance -- activa, no borrada y de la organización del actor (la
     * misma regla que `link()` exige; se revalida por si cambió después).
     */
    public static function assignablePersonnel(User $actor): ?TransportPersonnel
    {
        if ($actor->tenant_organization_id === null) {
            return null;
        }

        // Consulta fresca (sin la relación en caché): el vínculo y la ficha
        // pueden cambiar entre peticiones con el mismo modelo en memoria.
        return $actor->transportPersonnel()
            ->where('is_active', true)
            ->where('organization_id', $actor->tenant_organization_id)
            ->first();
    }

    /**
     * Spec 014 (US3, T035, FR-021, FR-023): el actor está asignado al
     * recorrido -- su ficha (ver `assignablePersonnel()`) es el conductor o
     * el auxiliar, y el recorrido es de su organización. No mira permisos.
     */
    public static function isAssignedTo(User $actor, TransportRoute $route): bool
    {
        $personnel = self::assignablePersonnel($actor);

        return $personnel !== null
            && $route->isTrip()
            && (int) $route->organization_id === (int) $actor->tenant_organization_id
            && in_array((int) $personnel->id, array_map('intval', array_filter([$route->transport_personnel_id, $route->assistant_personnel_id])), true);
    }

    /**
     * Spec 014 (US3, FR-021): recorridos de la organización de la ficha donde
     * es conductor o auxiliar.
     */
    public static function assignedRoutes(TransportPersonnel $personnel): Builder
    {
        return TransportRoute::query()
            ->trips()
            ->where('organization_id', $personnel->organization_id)
            ->where(fn (Builder $query) => $query
                ->where('transport_personnel_id', $personnel->id)
                ->orWhere('assistant_personnel_id', $personnel->id));
    }

    /** Editar, confirmar, ejecutar y finalizar (`update`) o cancelar (`cancel`). */
    public function manage(User $actor, TransportRoute $route, string $permission = 'transport_schedules.update'): bool
    {
        return $actor->hasPermission($permission) && $route->isTrip() && $route->isAccessibleBy($actor);
    }

    /**
     * Spec 014 (research R7, contracts §1): ejecutar el recorrido -- salida
     * del inicio (start), llegada/salida por parada, Recogido, No recogido y
     * Descargado.
     *   - Logística (`transport_schedules.update`): cualquier recorrido
     *     accesible de su organización, igual que `manage()` (LOGÍSTICA y
     *     ADMINISTRADOR también tienen `transport_routes.execute`).
     *   - Conductor/Auxiliar (`transport_routes.execute` sin `.update`): solo
     *     si su ficha ligada es el conductor o el auxiliar del recorrido
     *     (US3, T035, FR-022; `isAssignedTo()`).
     */
    public function execute(User $actor, TransportRoute $route): bool
    {
        if ($this->manage($actor, $route)) {
            return true;
        }

        return $actor->hasPermission('transport_routes.execute') && self::isAssignedTo($actor, $route);
    }

    /**
     * Spec 014 (US4, FR-014, research R5/R7): anular una marca de paso. Solo
     * con `transport_routes.void_checkpoint` (ADMINISTRADOR y LOGÍSTICA) y
     * sobre un recorrido accesible por la organización del actor. Las reglas
     * de orden, manifiesto y resultado las aplica el servicio (422).
     */
    public function voidCheckpoint(User $actor, TransportRoute $route): bool
    {
        return $actor->hasPermission('transport_routes.void_checkpoint') && $route->isTrip() && $route->isAccessibleBy($actor);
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
