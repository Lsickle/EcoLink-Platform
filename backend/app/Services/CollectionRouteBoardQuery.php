<?php

namespace App\Services;

use App\Models\TransportRoute;
use App\Models\WasteServiceRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 017 (T009, research R2): alcances del tablero del planificador de
 * recorridos (spec 012, `CollectionRouteController@board`) extraídos sin
 * cambiar su comportamiento, para que la tarjeta de Inicio y el tablero
 * cuenten con el mismo código (SC-002).
 */
final class CollectionRouteBoardQuery
{
    /**
     * Recorridos (trip) del día de la organización que aparecen en el
     * tablero: sin cancelados, y solo los de un vehículo de la organización
     * (el tablero los agrupa bajo sus vehículos; uno de otro vehículo nunca
     * se mostraría).
     */
    public static function routesOn(int $organizationId, string $date): Builder
    {
        return TransportRoute::query()
            ->trips()
            ->where('organization_id', $organizationId)
            ->whereDate('route_date', $date)
            ->whereHas('transportStatus', fn ($query) => $query->where('code', '!=', 'CANC'))
            ->whereHas('vehicle', fn ($query) => $query->where('organization_id', $organizationId));
    }

    /**
     * `pending_count` del tablero (spec 012 FR-008): solicitudes APROBADAS
     * con residuos aceptados sin programar que le toca programar a la
     * organización.
     */
    public static function pending(int $organizationId): Builder
    {
        return WasteServiceRequest::query()
            ->whereHas('serviceStatus', fn ($query) => $query->where('code', 'APPROVED'))
            ->schedulableBy($organizationId)
            ->withUnscheduledItems();
    }
}
