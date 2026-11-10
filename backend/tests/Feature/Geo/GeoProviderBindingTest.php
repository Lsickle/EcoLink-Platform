<?php

use App\Services\Geo\CachedGeocoder;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\FakeGeocoder;
use App\Services\Geo\FakeRouteOptimizer;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\NominatimGeocoder;
use App\Services\Geo\NullRouteOptimizer;
use App\Services\Geo\NullRoutingService;
use App\Services\Geo\OpenRouteServiceOptimizer;
use App\Services\Geo\OpenRouteServiceRouting;

// Spec 012b (R1.1, R10, SC-007, T017): el proveedor se elige por
// configuración; en tests siempre los fakes.

test('SC-007: en tests resuelven los proveedores falsos (phpunit.xml)', function () {
    expect(app(Geocoder::class))->toBeInstanceOf(CachedGeocoder::class)
        ->and(app(Geocoder::class)->inner())->toBeInstanceOf(FakeGeocoder::class)
        ->and(app(RoutingService::class))->toBeInstanceOf(FakeRoutingService::class)
        ->and(app(RouteOptimizer::class))->toBeInstanceOf(FakeRouteOptimizer::class)
        ->and(app(RoutingService::class))->toBe(app(FakeRoutingService::class));
});

test('R1.1: nominatim y ors con clave resuelven los adaptadores reales', function () {
    config(['services.geo.geocoder' => 'nominatim', 'services.geo.routing' => 'ors', 'services.geo.optimizer' => 'ors', 'services.ors.api_key' => 'clave-de-prueba']);

    expect(app(Geocoder::class)->inner())->toBeInstanceOf(NominatimGeocoder::class)
        ->and(app(RoutingService::class))->toBeInstanceOf(OpenRouteServiceRouting::class)
        ->and(app(RouteOptimizer::class))->toBeInstanceOf(OpenRouteServiceOptimizer::class);
});

test('R10: ors sin ORS_API_KEY resuelve Null (no disponible)', function () {
    config(['services.geo.routing' => 'ors', 'services.geo.optimizer' => 'ors', 'services.ors.api_key' => null]);

    expect(app(RoutingService::class))->toBeInstanceOf(NullRoutingService::class)
        ->and(app(RouteOptimizer::class))->toBeInstanceOf(NullRouteOptimizer::class);
});

test('R1.1: un proveedor desconocido falla con un mensaje claro', function () {
    config(['services.geo.geocoder' => 'google']);

    expect(fn () => app(Geocoder::class))->toThrow(InvalidArgumentException::class, 'GEOCODER_PROVIDER');

    config(['services.geo.routing' => 'mapbox']);
    expect(fn () => app(RoutingService::class))->toThrow(InvalidArgumentException::class, 'ROUTING_PROVIDER');
});
