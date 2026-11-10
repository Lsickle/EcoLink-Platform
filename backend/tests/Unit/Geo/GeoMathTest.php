<?php

use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\GeoMath;

// Spec 012b (FR-007, R4, R6.3, T013): distancias, recuadro de Colombia y
// redondeo de firmas.

test('R6.4: haversine en km entre Bogotá y Tunja (≈ 120 km)', function () {
    $km = GeoMath::haversineKm(new GeoPoint(4.7110, -74.0721), new GeoPoint(5.5353, -73.3678));

    expect($km)->toBeGreaterThan(115)->toBeLessThan(125);
});

// Hallazgo 2026-11-09: T013 pedía "Caracas fuera", pero Caracas (-66.90) cae
// dentro del recuadro de R6.3 (lng hasta -66.80): un recuadro no puede
// excluirla. Se conserva el recuadro de research (es solo una advertencia) y
// se prueba con Lima.
test('R6.3: recuadro de Colombia con San Andrés dentro y Lima y Madrid fuera', function () {
    expect(GeoMath::isInsideColombia(new GeoPoint(4.7110, -74.0721)))->toBeTrue()
        ->and(GeoMath::isInsideColombia(new GeoPoint(12.5847, -81.7006)))->toBeTrue()
        ->and(GeoMath::isInsideColombia(new GeoPoint(-12.0464, -77.0428)))->toBeFalse()
        ->and(GeoMath::isInsideColombia(new GeoPoint(40.4168, -3.7038)))->toBeFalse();
});

test('R4: las firmas redondean a 6 decimales', function () {
    expect(GeoMath::signatureCoordinate(4.65338169))->toBe('4.653382')
        ->and(GeoMath::signatureCoordinate(-74.0))->toBe('-74.000000');
});
