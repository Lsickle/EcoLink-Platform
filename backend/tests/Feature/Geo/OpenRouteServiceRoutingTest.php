<?php

use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use App\Services\Geo\OpenRouteServiceRouting;
use App\Services\Geo\Polyline5;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

// Spec 012b (R1.2, R8, R10, FR-021, FR-025, T023): adaptador de rutas de
// openrouteservice con `Http::fake()`.

const ORS_TEST_KEY = 'clave-secreta-ors-123';

beforeEach(function () {
    config([
        'services.ors.api_key' => ORS_TEST_KEY,
        'services.ors.base_url' => 'https://api.openrouteservice.org',
        'services.ors.profile' => 'driving-hgv',
        'services.ors.max_waypoints' => 50,
    ]);
});

/** Respuesta de Directions coherente con las coordenadas pedidas. */
function orsDirectionsResponse(Request $request): array
{
    $coordinates = $request->data()['coordinates'];
    $points = array_map(fn (array $pair) => new GeoPoint($pair[1], $pair[0]), $coordinates);

    return ['routes' => [[
        'summary' => ['distance' => 1000 * (count($points) - 1), 'duration' => 100 * (count($points) - 1)],
        'segments' => array_map(fn (int $i) => ['distance' => 1000 + $i, 'duration' => 100 + $i], range(0, count($points) - 2)),
        'geometry' => Polyline5::encode($points),
        'way_points' => range(0, count($points) - 1),
    ]]];
}

function orsPoints(int $count): array
{
    return array_map(fn (int $i) => new GeoPoint(4.60 + $i * 0.001, -74.10 - $i * 0.001), range(0, $count - 1));
}

test('R1.2/FR-021/FR-025: POST directions con [lng, lat], opciones y la clave en Authorization; solo coordenadas', function () {
    Http::fake(['api.openrouteservice.org/v2/directions/*' => fn (Request $request) => Http::response(orsDirectionsResponse($request))]);

    $result = app(OpenRouteServiceRouting::class)->legs([new GeoPoint(4.60, -74.10), new GeoPoint(4.65, -74.12), new GeoPoint(4.70, -74.05)]);

    expect($result->legs)->toHaveCount(2)
        ->and($result->legs[0]->distanceMeters)->toBe(1000)
        ->and($result->legs[1]->durationSeconds)->toBe(101)
        ->and(Polyline5::decode($result->legs[1]->geometry))->toHaveCount(2)
        ->and($result->provider)->toBe('ors')
        ->and($result->profile)->toBe('driving-hgv');

    Http::assertSent(fn (Request $request) => $request->method() === 'POST'
        && $request->url() === 'https://api.openrouteservice.org/v2/directions/driving-hgv/json'
        && $request->header('Authorization')[0] === ORS_TEST_KEY
        && $request->data() === [
            'coordinates' => [[-74.10, 4.60], [-74.12, 4.65], [-74.05, 4.70]],
            'units' => 'm',
            'geometry' => true,
            'instructions' => true,
        ]);
});

test('R1.2: 152 puntos se parten en 4 consultas de hasta 50 solapadas en un punto, tramos continuos', function () {
    Http::fake(['api.openrouteservice.org/v2/directions/*' => fn (Request $request) => Http::response(orsDirectionsResponse($request))]);

    $result = app(OpenRouteServiceRouting::class)->legs(orsPoints(152));

    expect($result->legs)->toHaveCount(151);
    Http::assertSentCount(4);

    $sizes = collect(Http::recorded())->map(fn (array $pair) => count($pair[0]->data()['coordinates']))->all();
    expect($sizes)->toBe([50, 50, 50, 5]);
});

test('P9: matrix con metrics distance y duration; más de 3.500 celdas se rechaza sin llamar', function () {
    Http::fake(['api.openrouteservice.org/v2/matrix/*' => Http::response(['distances' => [[0, 10], [10, 0]], 'durations' => [[0, 5], [5, 0]]])]);

    $matrix = app(OpenRouteServiceRouting::class)->matrix(orsPoints(2));

    expect($matrix->distances[0][1])->toBe(10)->and($matrix->durations[1][0])->toBe(5);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.openrouteservice.org/v2/matrix/driving-hgv'
        && $request->data()['metrics'] === ['distance', 'duration']
        && count($request->data()['locations']) === 2);

    expect(fn () => app(OpenRouteServiceRouting::class)->matrix(orsPoints(60)))->toThrow(GeoRequestRejected::class);
    Http::assertSentCount(1);
});

test('R8: 429 o 403 por cuota abren el breaker de 30 min; con el breaker abierto no se llama', function (int $status) {
    Http::fake(['*' => Http::response(['error' => 'Quota exceeded'], $status, ['Retry-After' => '120'])]);
    $routing = app(OpenRouteServiceRouting::class);

    try {
        $routing->legs(orsPoints(2));
        $this->fail('Debió lanzar GeoQuotaExceeded');
    } catch (GeoQuotaExceeded $exception) {
        expect($exception->retryAfter())->toBe(120);
    }

    expect(Cache::has('geo:ors:quota_exceeded'))->toBeTrue();
    expect(fn () => $routing->legs(orsPoints(2)))->toThrow(GeoQuotaExceeded::class);
    Http::assertSentCount(1);
})->with([429, 403]);

test('R8: 5xx y conexión fallida son servicio no disponible', function () {
    Http::fake(['*' => Http::sequence()->push('boom', 502)->pushFailedConnection()]);
    $routing = app(OpenRouteServiceRouting::class);

    expect(fn () => $routing->legs(orsPoints(2)))->toThrow(GeoServiceUnavailable::class);
    expect(fn () => $routing->legs(orsPoints(2)))->toThrow(GeoServiceUnavailable::class);
});

test('R8: códigos 2009/2010 de ORS son un punto sin vía, con su índice', function () {
    Http::fake(['*' => Http::response(['error' => ['code' => 2010, 'message' => 'Could not find routable point within a radius of 350.0 meters of specified coordinate 1: -74.1000000 4.6000000.']], 404)]);

    try {
        app(OpenRouteServiceRouting::class)->legs(orsPoints(3));
        $this->fail('Debió lanzar GeoRequestRejected');
    } catch (GeoRequestRejected $exception) {
        expect($exception->reason)->toBe('UNROUTABLE_POINT')->and($exception->pointIndex)->toBe(1);
    }
});

test('FR-021: la clave no aparece en ningún mensaje de excepción ni en el log', function () {
    Log::spy();
    Http::fake(['*' => Http::sequence()->push('boom', 500)->push(['error' => 'x'], 429)]);
    $messages = [];

    foreach ([1, 2] as $attempt) {
        try {
            app(OpenRouteServiceRouting::class)->legs(orsPoints(2));
        } catch (Throwable $exception) {
            $messages[] = $exception->getMessage();
        }
    }

    expect($messages)->toHaveCount(2)
        ->and(implode(' ', $messages))->not->toContain(ORS_TEST_KEY);

    Log::shouldNotHaveReceived('error');
    Log::shouldHaveReceived('warning')->withArgs(fn (...$args) => ! str_contains(json_encode($args), ORS_TEST_KEY));
});

test('R1.2 (verificado en vivo 2026-11-10): una respuesta sin segments es servicio no disponible, no km en cero', function () {
    Http::fake(['*' => Http::response(['routes' => [['summary' => ['distance' => 9000], 'geometry' => Polyline5::encode(orsPoints(3)), 'way_points' => [0, 1, 2]]]])]);

    expect(fn () => app(OpenRouteServiceRouting::class)->legs(orsPoints(3)))->toThrow(GeoServiceUnavailable::class);
});
