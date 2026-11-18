<?php

namespace App\Services;

use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 017 (T012/T013, research R2): alcances de "Descargues por resolver"
 * (spec 015 US4, vista del transportador) extraídos de
 * `UnloadReceptionController` sin cambiar su comportamiento, para que la
 * tarjeta de Inicio y los listados cuenten con el mismo código (SC-002).
 */
final class CarrierUnloadFollowUpQuery
{
    /**
     * Aclaraciones 3 y 8 de la spec 017: ventana de la conciliación. La marca
     * `requires_conciliation` no tiene estado "resuelto"; se cuenta por la
     * fecha en que se registró el peso recibido (`weighed_at`, que se fija
     * junto con la marca, en la planta o en el cierre externo).
     */
    public const CONCILIATION_WINDOW_DAYS = 30;

    /** Valor aceptado del parámetro `since` (contracts/api.md). */
    public const SINCE_CONCILIATION_WINDOW = '30d';

    /** Recepciones de los recorridos (trip) de la organización del transportador. */
    public static function receptions(User $actor): Builder
    {
        return UnloadReception::query()
            ->tap(fn (Builder $query) => self::guardTenant($query, $actor))
            ->where('tenant_organization_id', $actor->tenant_organization_id)
            ->whereHas('route', fn (Builder $query) => self::scopeVisibleCarrierRoutes($query, $actor));
    }

    /** Recepciones fuera de tolerancia pesadas en la ventana de conciliación. */
    public static function conciliationInWindow(User $actor): Builder
    {
        return self::withinConciliationWindow(self::receptions($actor)->where('requires_conciliation', true));
    }

    public static function withinConciliationWindow(Builder $query): Builder
    {
        return $query->where('weighed_at', '>=', now()->subDays(self::CONCILIATION_WINDOW_DAYS));
    }

    /** Grupos con remanente sin descargar (`pending_unload`) de los recorridos visibles. */
    public static function pendingUnloadGroups(User $actor): Builder
    {
        return UnloadReceptionGroup::query()
            ->tap(fn (Builder $query) => self::guardTenant($query, $actor))
            ->where('pending_unload', true)
            ->whereHas('reception', fn (Builder $query) => $query
                ->where('tenant_organization_id', $actor->tenant_organization_id)
                ->whereHas('route', fn (Builder $query) => self::scopeVisibleCarrierRoutes($query, $actor)));
    }

    /** Hallazgo #4 (T033): un actor sin organización no ve nada (nunca `= NULL`). */
    private static function guardTenant(Builder $query, User $actor): void
    {
        if ($actor->tenant_organization_id === null) {
            $query->whereRaw('1 = 0');
        }
    }

    /**
     * Spec 015 (revisión de código, hallazgo 4): `CollectionRoutePolicy::view()`
     * en SQL para Logística del transportador -- recorridos (trip) de su
     * organización.
     */
    public static function scopeVisibleCarrierRoutes(Builder $query, User $actor): void
    {
        self::guardTenant($query, $actor);
        $query->where('route_kind', TransportRoute::KIND_TRIP)
            ->where('organization_id', $actor->tenant_organization_id);
    }
}
