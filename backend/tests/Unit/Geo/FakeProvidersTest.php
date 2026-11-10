<?php

use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationShipment;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use App\Services\Geo\FakeGeocoder;
use App\Services\Geo\FakeRouteOptimizer;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\GeoMath;
use App\Services\Geo\Polyline5;

// Spec 012b (R1.1, SC-007, T015): proveedores de prueba simulados,
// deterministas y configurables. Ningún test sale a internet.

test('SC-007: FakeGeocoder devuelve candidatos configurables, [] y uno determinista por defecto', function () {
    $fake = new FakeGeocoder;
    $query = new GeocodeQuery('Cl 80 # 70-15', 'Bogotá D.C.', 'Bogotá D.C.');

    $default = $fake->search($query);
    expect($default)->toHaveCount(1)
        ->and($fake->search($query)[0]->latitude)->toBe($default[0]->latitude)
        ->and(GeoMath::isInsideColombia(new GeoPoint($default[0]->latitude, $default[0]->longitude)))->toBeTrue();

    $fake->willReturn([new GeocodeCandidate(4.69, -74.08, 'Calle 80')]);
    expect($fake->search($query)[0]->label)->toBe('Calle 80');

    $fake->willReturn([]);
    expect($fake->search($query))->toBe([])
        ->and($fake->queries)->toHaveCount(4);
});

test('SC-007: FakeRoutingService da n-1 tramos a haversine × 1,3 y 30 km/h, y matriz n×n', function () {
    $fake = new FakeRoutingService;
    $points = [new GeoPoint(4.60, -74.10), new GeoPoint(4.65, -74.10), new GeoPoint(4.70, -74.05)];

    $result = $fake->legs($points);
    $expectedKm = GeoMath::haversineKm($points[0], $points[1]) * 1.3;

    expect($result->legs)->toHaveCount(2)
        ->and(abs($result->legs[0]->distanceMeters / 1000 - $expectedKm))->toBeLessThan(0.01)
        ->and(abs($result->legs[0]->durationSeconds - $expectedKm / 30 * 3600))->toBeLessThan(2)
        ->and(Polyline5::decode($result->legs[0]->geometry))->toHaveCount(2);

    $matrix = $fake->matrix($points);
    expect($matrix->distances)->toHaveCount(3)
        ->and($matrix->distances[0])->toHaveCount(3)
        ->and($matrix->distances[1][1])->toBe(0);
});

test('SC-007: FakeRouteOptimizer da un orden determinista con no asignadas configurables', function () {
    $fake = new FakeRouteOptimizer;
    $base = new GeoPoint(4.60, -74.10);
    $plant = new GeoPoint(4.70, -74.20);
    $problem = new OptimizationProblem($base, $base, null, null, [
        new OptimizationShipment(new GeoPoint(4.68, -74.10), $plant, null, 1200, 1200, []),
        new OptimizationShipment(new GeoPoint(4.61, -74.10), $plant, null, 1200, 1200, []),
        new OptimizationShipment(new GeoPoint(4.64, -74.10), $plant, null, 1200, 1200, []),
    ]);

    $first = $fake->optimize($problem);
    $pickups = collect($first->steps)->where('type', 'pickup')->pluck('shipment')->all();

    expect($pickups)->toBe([1, 2, 0])
        ->and($fake->optimize($problem)->steps)->toEqual($first->steps)
        ->and($first->unassigned)->toBe([]);

    $fake->withUnassigned([2]);
    expect($fake->optimize($problem)->unassigned)->toBe([2]);
});

test('R8: los fakes simulan los modos unavailable, quota, timeout y rejected', function (string $mode, string $exception) {
    $points = [new GeoPoint(4.60, -74.10), new GeoPoint(4.65, -74.10)];

    expect(fn () => (new FakeGeocoder)->failWith($mode)->search(new GeocodeQuery('x', 'y', 'z')))->toThrow($exception);
    expect(fn () => (new FakeRoutingService)->failWith($mode)->legs($points))->toThrow($exception);
})->with([
    ['unavailable', GeoServiceUnavailable::class],
    ['timeout', GeoServiceUnavailable::class],
    ['quota', GeoQuotaExceeded::class],
    ['rejected', GeoRequestRejected::class],
]);

test('quickstart 16: el modo se lee también de FAKE_ROUTING_MODE (services.geo.fake_mode)', function () {
    config(['services.geo.fake_mode' => 'quota']);

    expect(fn () => (new FakeRoutingService)->legs([new GeoPoint(4.60, -74.10), new GeoPoint(4.65, -74.10)]))->toThrow(GeoQuotaExceeded::class);
});
