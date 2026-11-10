<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\GeoMath;

/**
 * Spec 012b (US2): km esperados con `FakeRoutingService` (haversine × 1,3).
 */
final class RouteKmHelpers
{
    public static function expectedKm(Branch $from, Branch $to): float
    {
        $meters = (int) round(GeoMath::haversineKm($from->fresh()->confirmedPoint(), $to->fresh()->confirmedPoint()) * FakeRoutingService::DETOUR_FACTOR * 1000);

        return round($meters / 1000, 2);
    }

    /** @return list<TransportRouteStop> */
    public static function stops(TransportRoute $route): array
    {
        return TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();
    }

    /** Payload del PUT con las paradas actuales en el orden dado (por índice actual). */
    public static function reorderPayload(CollectionRouteScenario $s, TransportRoute $route, array $stops, array $overrides = []): array
    {
        return $s->routePayload($stops, ['expected_version' => $route->fresh()->version, ...$overrides]);
    }
}
