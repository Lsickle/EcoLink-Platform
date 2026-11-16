<?php

namespace App\Policies;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\Organization;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Carbon\CarbonInterface;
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
    /**
     * Spec 014 (T038a, aclaración 22): estados en que el Conductor/Auxiliar ve
     * y ejecuta sus recorridos -- Confirmado, En ruta, Finalizado. No ve los
     * Borradores ni los Cancelados.
     */
    public const ASSIGNED_VISIBLE_STATUSES = ['CONF', 'EJEC', 'FIN'];

    /**
     * Spec 014 (T049b, aclaración 27, revisión de seguridad H6): días que el
     * Conductor/Auxiliar sigue viendo un recorrido Finalizado -- y sus
     * manifiestos -- contados desde `finished_at`. Un FIN sin `finished_at`
     * no se le muestra (no hay desde cuándo contar).
     */
    public const ASSIGNED_FINISHED_VISIBLE_DAYS = 30;

    /** Inicio de la ventana de aclaración 27: `finished_at` >= este instante. */
    public static function assignedFinishedCutoff(): CarbonInterface
    {
        return now()->subDays(self::ASSIGNED_FINISHED_VISIBLE_DAYS);
    }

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
     *
     * Spec 016 (T020, revisión de seguridad M1, aclaración 20): quien SALIÓ
     * del recorrido no entra por aquí -- de esta vista heredan las
     * recepciones, sus comprobantes, el MDE y los km --; su solo lectura es
     * `viewAsPastCrew()`, que solo aceptan el detalle y el listado.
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
     * Spec 016 (aclaraciones 7 y 20, FR-012, R7; T020, M1): solo lectura de
     * quien salió del recorrido (`isPastCrewOf()`). La aceptan explícitamente
     * el detalle (`show`, con sus paradas) y "Mis recorridos" (`index`); el
     * MDE que firmó (`ManifestUnloadPolicy`) y la recepción que cerró
     * (`UnloadReceptionPolicy`) la combinan con su propia condición. Nada
     * más: ni km ni recepciones o comprobantes ajenos.
     */
    public function viewAsPastCrew(User $actor, TransportRoute $route): bool
    {
        return $route->isTrip()
            && $actor->hasPermission('transport_routes.read_assigned')
            && self::isPastCrewOf($actor, $route);
    }

    /**
     * Spec 016 (aclaración 7, FR-012, research R7): el actor salió del
     * recorrido -- no es la tripulación vigente -- y tiene algo propio en él
     * (aclaración 27, ver `wherePastCrew()`); aparecer solo en un tramo no basta.
     * Mismos estados y ventana de 30 días que `isAssignedTo()`. Solo da
     * lectura: `execute()` y la firma siguen exigiendo `isAssignedTo()`.
     */
    public static function isPastCrewOf(User $actor, TransportRoute $route): bool
    {
        $personnel = self::assignablePersonnel($actor);

        return $personnel !== null
            && $route->isTrip()
            && (int) $route->organization_id === (int) $personnel->organization_id
            && ! in_array((int) $personnel->id, array_map('intval', array_filter([$route->transport_personnel_id, $route->assistant_personnel_id])), true)
            && self::crewWindowRoutes((int) $personnel->organization_id)
                ->whereKey($route->id)
                ->where(fn (Builder $query) => self::wherePastCrew($query, $personnel, $actor))
                ->exists();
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
     *
     * Revisión de seguridad US6, M1 (aclaración 29): además, la ficha debe
     * ser de la MISMA persona que la cuenta (`users.person_id =
     * transport_personnel.person_id`); un vínculo heredado de otra persona,
     * o una cuenta sin persona, no da alcance ni firma.
     */
    public static function assignablePersonnel(User $actor): ?TransportPersonnel
    {
        if ($actor->tenant_organization_id === null || $actor->person_id === null) {
            return null;
        }

        // Consulta fresca (sin la relación en caché): el vínculo y la ficha
        // pueden cambiar entre peticiones con el mismo modelo en memoria.
        return $actor->transportPersonnel()
            ->where('is_active', true)
            ->where('organization_id', $actor->tenant_organization_id)
            ->where('person_id', $actor->person_id)
            ->first();
    }

    /**
     * Spec 014 (US3, T035, FR-021, FR-023): el actor está asignado al
     * recorrido -- su ficha (ver `assignablePersonnel()`) es el conductor o
     * el auxiliar, el recorrido es de su organización y está en CONF, EJEC o
     * FIN (T038a, aclaración 22); si está en FIN, finalizado dentro de los
     * últimos 30 días (T049b, aclaración 27). No mira permisos.
     */
    public static function isAssignedTo(User $actor, TransportRoute $route): bool
    {
        $personnel = self::assignablePersonnel($actor);
        $status = $route->statusCode();

        return $personnel !== null
            && $route->isTrip()
            && (int) $route->organization_id === (int) $actor->tenant_organization_id
            && in_array($status, self::ASSIGNED_VISIBLE_STATUSES, true)
            && ($status !== 'FIN' || ($route->finished_at !== null && $route->finished_at->greaterThanOrEqualTo(self::assignedFinishedCutoff())))
            && in_array((int) $personnel->id, array_map('intval', array_filter([$route->transport_personnel_id, $route->assistant_personnel_id])), true);
    }

    /**
     * Spec 014 (US3, FR-021): recorridos de la organización de la ficha donde
     * es conductor o auxiliar, en CONF, EJEC o FIN (T038a, aclaración 22);
     * los FIN, solo los finalizados en los últimos 30 días (T049b,
     * aclaración 27). La usan el listado y el scope
     * `ManifestLoad::withinAssignment`.
     */
    public static function assignedRoutes(TransportPersonnel $personnel): Builder
    {
        return self::crewWindowRoutes((int) $personnel->organization_id)
            ->where(fn (Builder $query) => $query
                ->where('transport_personnel_id', $personnel->id)
                ->orWhere('assistant_personnel_id', $personnel->id));
    }

    /**
     * Spec 016 (aclaración 7, R7): "Mis recorridos" -- los asignados
     * (`assignedRoutes()`) más aquellos de los que la ficha salió
     * (`isPastCrewOf()`), estos en solo lectura. Una sola consulta.
     */
    public static function crewVisibleRoutes(TransportPersonnel $personnel, User $actor): Builder
    {
        return self::crewWindowRoutes((int) $personnel->organization_id)
            ->where(fn (Builder $query) => $query
                ->where('transport_personnel_id', $personnel->id)
                ->orWhere('assistant_personnel_id', $personnel->id)
                ->orWhere(fn (Builder $query) => self::wherePastCrew($query, $personnel, $actor)));
    }

    /**
     * Recorridos (TRIP) de la organización en CONF, EJEC o FIN (aclaración
     * 22 de la 014); los FIN, finalizados en los últimos 30 días (aclaración
     * 27). La ventana que comparten la tripulación vigente y la que salió.
     */
    public static function crewWindowRoutes(int $organizationId): Builder
    {
        $notFinished = array_values(array_diff(self::ASSIGNED_VISIBLE_STATUSES, ['FIN']));

        return TransportRoute::query()
            ->trips()
            ->where('organization_id', $organizationId)
            ->whereHas('transportStatus', fn (Builder $query) => $query->whereIn('code', self::ASSIGNED_VISIBLE_STATUSES))
            ->where(fn (Builder $query) => $query
                ->whereHas('transportStatus', fn (Builder $query) => $query->whereIn('code', $notFinished))
                ->orWhere('finished_at', '>=', self::assignedFinishedCutoff()));
    }

    /**
     * Spec 016 (R7; aclaración 27): el actor tiene algo propio en el
     * recorrido -- aparecer en un tramo (`transport_route_segments`) ya no
     * basta --:
     *   - una parada ejecutada por él: marca vigente (`recorded_by`) o
     *     `transport_route_stops.executed_by` (incluye el de la parada de
     *     descargue, que cubre la recepción que cerró);
     *   - su firma en un manifiesto de cargue de una parada del recorrido
     *     (DRIVER en sitio, mismo criterio que `ManifestLoadPolicy::signedAsPastCrew()`)
     *     o en un MDE (CARRIER, como `ManifestUnloadPolicy`), por la persona
     *     de su ficha;
     *   - una recepción que declaró (`unload_receptions.declared_by`).
     * Subconsultas correlacionadas: una sola consulta, sin N+1 en el listado.
     */
    private static function wherePastCrew(Builder $query, TransportPersonnel $personnel, User $actor): Builder
    {
        return $query
            ->whereHas('checkpoints', fn (Builder $query) => $query->active()->where('recorded_by', $actor->id))
            ->orWhereHas('stops', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('executed_by', $actor->id)
                ->orWhereIn('transport_route_stops.id', ManifestLoad::query()
                    ->select('manifest_loads.transport_route_stop_id')
                    ->whereNotNull('manifest_loads.transport_route_stop_id')
                    ->whereHas('signatures', fn (Builder $query) => $query
                        ->where('signer_role', ManifestLoadSignature::ROLE_DRIVER)
                        ->whereNotNull('signer_capacity')
                        ->where('person_id', $personnel->person_id)))
                ->orWhereIn('transport_route_stops.id', ManifestUnload::query()
                    ->select('manifest_unloads.transport_route_stop_id')
                    ->whereNotNull('manifest_unloads.transport_route_stop_id')
                    ->whereHas('signatures', fn (Builder $query) => $query
                        ->where('signer_role', ManifestUnloadSignature::ROLE_CARRIER)
                        ->where('person_id', $personnel->person_id)))))
            ->orWhereIn('transport_routes.id', UnloadReception::query()
                ->select('unload_receptions.transport_route_id')
                ->where('declared_by', $actor->id));
    }

    /**
     * Spec 014 (US6, T070, aclaración 34): programaciones SUELTAS (flujo de
     * la 013, sin recorrido) de la organización de la ficha donde es
     * conductor o auxiliar, en CONF, EJEC o FIN -- mismo criterio de estados
     * que el recorrido (aclaración 22): no ve Borradores, pendientes ni
     * Canceladas. La ventana de 30 días (aclaración 27) se aplica sobre el
     * manifiesto (`ManifestLoadPolicy::withinAssignment`), porque la
     * programación suelta no registra cuándo terminó.
     *
     * Revisión de código (hallazgo 9): "suelta" = sin parada en ningún
     * recorrido (`transport_route_stops.transport_schedule_id`). La que
     * pertenece a un recorrido solo da alcance por `assignedRoutes()`.
     */
    public static function assignedLooseSchedules(TransportPersonnel $personnel): Builder
    {
        return TransportSchedule::query()
            ->where('organization_id', $personnel->organization_id)
            ->whereDoesntHave('routeStop')
            ->whereHas('transportStatus', fn (Builder $query) => $query->whereIn('code', self::ASSIGNED_VISIBLE_STATUSES))
            ->where(fn (Builder $query) => $query
                ->where('transport_personnel_id', $personnel->id)
                ->orWhere('assistant_personnel_id', $personnel->id));
    }

    /**
     * T070: `assignedLooseSchedules()` para una programación en memoria
     * (hallazgo 9: tampoco si tiene parada en un recorrido). No mira permisos.
     */
    public static function isAssignedToSchedule(User $actor, TransportSchedule $schedule): bool
    {
        $personnel = self::assignablePersonnel($actor);

        return $personnel !== null
            && (int) $schedule->organization_id === (int) $actor->tenant_organization_id
            && in_array((int) $personnel->id, array_map('intval', array_filter([$schedule->transport_personnel_id, $schedule->assistant_personnel_id])), true)
            && in_array($schedule->transportStatus()->value('code'), self::ASSIGNED_VISIBLE_STATUSES, true)
            && ! $schedule->routeStop()->exists();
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
