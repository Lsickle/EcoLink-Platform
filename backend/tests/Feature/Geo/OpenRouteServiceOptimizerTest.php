<?php

use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationShipment;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\OpenRouteServiceOptimizer;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Spec 012b (R1.4, R9, FR-025, T025): optimización (VROOM vía ORS) con
// `shipments`; ids locales 1..n y sin `description`.

beforeEach(function () {
    config(['services.ors.api_key' => 'clave-opt', 'services.ors.base_url' => 'https://api.openrouteservice.org', 'services.ors.max_optimization_stops' => 50]);
});

function orsOptimizationProblem(?array $capacity, int $count = 2): OptimizationProblem
{
    $base = new GeoPoint(4.678, -74.147);
    $plant = new GeoPoint(4.711, -74.230);

    return new OptimizationProblem($base, $base, [1_800_000_000, 1_800_036_000], $capacity, array_map(
        fn (int $i) => new OptimizationShipment(new GeoPoint(4.69 + $i / 100, -74.08), $plant, $capacity === null ? null : array_slice([120, 2000], 0, count($capacity)), 1200, 900, $i === 0 ? [[1_800_003_600, 1_800_007_200]] : []),
        range(0, $count - 1),
    ));
}

test('R1.4/FR-025: cuerpo VROOM con vehículo driving-hgv, shipments, capacidad y options.g', function () {
    Http::fake(['api.heigit.org/vroom/v0/optimization' => Http::response([
        'code' => 0,
        'unassigned' => [],
        'routes' => [['vehicle' => 1, 'distance' => 30000, 'duration' => 4000, 'steps' => [
            ['type' => 'start', 'arrival' => 1_800_000_000],
            ['type' => 'pickup', 'id' => 2, 'arrival' => 1_800_000_900],
            ['type' => 'pickup', 'id' => 1, 'arrival' => 1_800_003_600],
            ['type' => 'delivery', 'id' => 2, 'arrival' => 1_800_006_000],
            ['type' => 'delivery', 'id' => 1, 'arrival' => 1_800_006_000],
            ['type' => 'end', 'arrival' => 1_800_009_000],
        ]]],
    ])]);

    $result = app(OpenRouteServiceOptimizer::class)->optimize(orsOptimizationProblem([1000, 10000]));

    expect(collect($result->steps)->pluck('shipment')->all())->toBe([null, 1, 0, 1, 0, null])
        ->and($result->distanceMeters)->toBe(30000)
        ->and($result->unassigned)->toBe([]);

    Http::assertSent(function (Request $request) {
        $body = $request->data();

        return $request->url() === 'https://api.heigit.org/vroom/v0/optimization'
            && $request->header('Authorization')[0] === 'clave-opt'
            && $body['vehicles'][0] === ['id' => 1, 'profile' => 'driving-hgv', 'start' => [-74.147, 4.678], 'end' => [-74.147, 4.678], 'time_window' => [1_800_000_000, 1_800_036_000], 'capacity' => [1000, 10000]]
            && $body['shipments'][0] === [
                'id' => 1,
                'amount' => [120, 2000],
                'pickup' => ['id' => 1, 'location' => [-74.08, 4.69], 'service' => 1200, 'time_windows' => [[1_800_003_600, 1_800_007_200]]],
                'delivery' => ['id' => 1, 'location' => [-74.23, 4.711], 'setup' => 900, 'service' => 0],
            ]
            && ! array_key_exists('time_windows', $body['shipments'][1]['pickup'])
            && $body['options'] === ['g' => true]
            && ! str_contains(json_encode($body), 'description');
    });
});

test('R1.4: sin capacidad no se envían capacity ni amount', function () {
    Http::fake(['*' => Http::response(['code' => 0, 'unassigned' => [['id' => 2, 'type' => 'pickup']], 'routes' => [['steps' => [['type' => 'start'], ['type' => 'pickup', 'id' => 1], ['type' => 'delivery', 'id' => 1], ['type' => 'end']]]]])]);

    $result = app(OpenRouteServiceOptimizer::class)->optimize(orsOptimizationProblem(null));

    expect($result->unassigned)->toBe([1]);
    Http::assertSent(fn (Request $request) => ! array_key_exists('capacity', $request->data()['vehicles'][0]) && ! array_key_exists('amount', $request->data()['shipments'][0]));
});

test('FR-018/P8: maxTasks sale de ORS_MAX_OPTIMIZATION_STOPS; más recolecciones se rechazan sin llamar', function () {
    config(['services.ors.max_optimization_stops' => 25]);
    Http::fake();

    expect(app(OpenRouteServiceOptimizer::class)->maxTasks())->toBe(25);

    try {
        app(OpenRouteServiceOptimizer::class)->optimize(orsOptimizationProblem(null, 26));
        $this->fail('Debió rechazar');
    } catch (GeoRequestRejected $exception) {
        expect($exception->reason)->toBe('TOO_MANY_STOPS');
    }

    Http::assertNothingSent();
});

test('FR-018: el rechazo de tamaño del proveedor se traduce a TOO_MANY_STOPS', function () {
    Http::fake(['*' => Http::response(['error' => 'Request parameters exceed the server configuration limits. The maximum number of routes is 50.'], 400)]);

    try {
        app(OpenRouteServiceOptimizer::class)->optimize(orsOptimizationProblem(null));
        $this->fail('Debió rechazar');
    } catch (GeoRequestRejected $exception) {
        expect($exception->reason)->toBe('TOO_MANY_STOPS');
    }
});
