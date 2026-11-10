<?php

use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Polyline5;

// Spec 012b (R1.1, R5, T013): polyline precisión 5, formato canónico de la
// geometría guardada (SC-007).

test('R1.1: codifica el vector de referencia de Google', function () {
    $encoded = Polyline5::encode([new GeoPoint(38.5, -120.2), new GeoPoint(40.7, -120.95), new GeoPoint(43.252, -126.453)]);

    expect($encoded)->toBe('_p~iF~ps|U_ulLnnqC_mqNvxq`@');
});

test('R1.1: decodifica el vector de referencia de Google', function () {
    $points = Polyline5::decode('_p~iF~ps|U_ulLnnqC_mqNvxq`@');

    expect($points)->toHaveCount(3)
        ->and($points[0]->latitude)->toBe(38.5)
        ->and($points[0]->longitude)->toBe(-120.2)
        ->and($points[2]->latitude)->toBe(43.252)
        ->and($points[2]->longitude)->toBe(-126.453);
});

test('R1.1: ida y vuelta con coordenadas de Bogotá', function () {
    $original = [new GeoPoint(4.6533816, -74.0836333), new GeoPoint(4.71099, -74.07209), new GeoPoint(4.60971, -74.08175)];
    $decoded = Polyline5::decode(Polyline5::encode($original));

    foreach ($original as $index => $point) {
        expect(abs($decoded[$index]->latitude - $point->latitude))->toBeLessThan(0.00001)
            ->and(abs($decoded[$index]->longitude - $point->longitude))->toBeLessThan(0.00001);
    }
});

test('R5: corta una geometría por índices de way_points y vuelve a codificar cada tramo', function () {
    $points = [new GeoPoint(4.60, -74.10), new GeoPoint(4.61, -74.11), new GeoPoint(4.62, -74.12), new GeoPoint(4.63, -74.13), new GeoPoint(4.64, -74.14)];
    $encoded = Polyline5::encode($points);

    $legs = Polyline5::split($encoded, [0, 2, 4]);

    expect($legs)->toHaveCount(2)
        ->and(Polyline5::decode($legs[0]))->toHaveCount(3)
        ->and(Polyline5::decode($legs[1])[0]->latitude)->toBe(4.62)
        ->and(Polyline5::decode($legs[1])[2]->latitude)->toBe(4.64);
});
