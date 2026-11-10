<?php

use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Exceptions\GeoNotConfigured;
use App\Services\Geo\GeoCapabilities;
use App\Services\Geo\GeoCircuitBreaker;
use App\Services\Geo\NullRouteOptimizer;
use App\Services\Geo\NullRoutingService;

// Spec 012b (R10, T027): capacidades que arma el backend; el front no adivina.

test('R10: sin clave routing y optimization son false con NOT_CONFIGURED, y los Null lanzan GeoNotConfigured', function () {
    config(['services.geo.routing' => 'ors', 'services.geo.optimizer' => 'ors', 'services.ors.api_key' => null]);

    expect(app(GeoCapabilities::class)->forRequest())->toBe([
        'routing' => false, 'routing_reason' => 'NOT_CONFIGURED',
        'optimization' => false, 'optimization_reason' => 'NOT_CONFIGURED',
    ]);

    expect(fn () => (new NullRoutingService)->legs([new GeoPoint(4.6, -74.1), new GeoPoint(4.7, -74.1)]))->toThrow(GeoNotConfigured::class);
    expect(fn () => (new NullRouteOptimizer)->maxTasks())->not->toThrow(Exception::class);
});

test('R8/R10: con el breaker de cuota abierto quedan false con QUOTA_EXCEEDED', function () {
    config(['services.geo.routing' => 'ors', 'services.geo.optimizer' => 'ors', 'services.ors.api_key' => 'k']);
    GeoCircuitBreaker::open('ors', GeoCircuitBreaker::QUOTA, 30);

    expect(app(GeoCapabilities::class)->forRequest())->toMatchArray(['routing' => false, 'routing_reason' => 'QUOTA_EXCEEDED', 'optimization' => false]);
});

test('R10: con fakes y sin breaker todo disponible; el buscador no depende de la clave', function () {
    expect(app(GeoCapabilities::class)->forRequest())->toMatchArray(['routing' => true, 'optimization' => true, 'routing_reason' => null]);

    config(['services.geo.routing' => 'ors', 'services.ors.api_key' => null]);
    expect(app(Geocoder::class)->search(new GeocodeQuery('Cl 80', 'Bogotá D.C.', 'Bogotá D.C.')))->toHaveCount(1);
});
