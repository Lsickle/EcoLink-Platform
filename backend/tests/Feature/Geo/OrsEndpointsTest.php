<?php

use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationShipment;
use App\Services\Geo\OpenRouteServiceOptimizer;
use App\Services\Geo\OpenRouteServiceRouting;
use App\Services\Geo\Polyline5;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Spec 012b, M2 (a) (revisión de seguridad 2026-11-10): el host
// `api.openrouteservice.org` está deprecado para Directions/Matrix; el
// nuevo es `api.heigit.org/openrouteservice`. La optimización (VROOM) NO
// responde bajo ese prefijo (verificado 2026-11-10: 404), así que tiene su
// propia URL base: `api.heigit.org/vroom/v0` (verificado 2026-11-10: 200).

test('M2a: por defecto Directions y Matrix van a api.heigit.org/openrouteservice', function () {
    config(['services.ors.api_key' => 'clave']);

    expect(config('services.ors.base_url'))->toBe('https://api.heigit.org/openrouteservice')
        ->and(config('services.ors.optimization_base_url'))->toBe('https://api.heigit.org/vroom/v0');

    Http::fake(['api.heigit.org/openrouteservice/v2/directions/*' => function (Request $request) {
        $points = array_map(fn (array $pair) => new GeoPoint($pair[1], $pair[0]), $request->data()['coordinates']);

        return Http::response(['routes' => [[
            'segments' => [['distance' => 1000, 'duration' => 100]],
            'geometry' => Polyline5::encode($points),
            'way_points' => [0, 1],
        ]]]);
    }]);

    app(OpenRouteServiceRouting::class)->legs([new GeoPoint(4.60, -74.10), new GeoPoint(4.65, -74.12)]);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.heigit.org/openrouteservice/v2/directions/driving-hgv/json');
});

test('M2a: la optimización usa su propia URL base + /optimization', function () {
    config(['services.ors.api_key' => 'clave', 'services.ors.optimization_base_url' => 'https://vroom.example.test/']);
    Http::fake(['vroom.example.test/optimization' => Http::response(['code' => 0, 'unassigned' => [], 'routes' => [['distance' => 1, 'duration' => 1, 'steps' => [
        ['type' => 'start'], ['type' => 'pickup', 'id' => 1], ['type' => 'pickup', 'id' => 2], ['type' => 'delivery', 'id' => 1], ['type' => 'delivery', 'id' => 2], ['type' => 'end'],
    ]]]])]);

    $base = new GeoPoint(4.678, -74.147);
    $plant = new GeoPoint(4.711, -74.230);
    $problem = new OptimizationProblem($base, $base, [1_800_000_000, 1_800_036_000], null, array_map(
        fn (int $i) => new OptimizationShipment(new GeoPoint(4.69 + $i / 100, -74.08), $plant, null, 1200, 900, []),
        [0, 1],
    ));

    app(OpenRouteServiceOptimizer::class)->optimize($problem);

    Http::assertSent(fn (Request $request) => $request->url() === 'https://vroom.example.test/optimization');
});
