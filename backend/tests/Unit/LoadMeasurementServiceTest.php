<?php

use App\Models\Vehicle;
use App\Services\LoadMeasurementService;

// Spec 012 (FR-011, research R4, supuestos S1/S2, T017): conversión de la
// carga a kg y m3, sin densidades.

test('FR-011: KG, TON y LB suman a kg; M3 y LT a m3', function (string $unit, float $quantity, ?float $kg, ?float $m3) {
    $load = LoadMeasurementService::estimate($unit, $quantity);

    expect($load['kg'])->toEqualWithDelta($kg, 0.0001)
        ->and($load['m3'])->toEqualWithDelta($m3, 0.0001);
})->with([
    'KG' => ['KG', 120, 120.0, null],
    'TON' => ['TON', 1.5, 1500.0, null],
    'LB' => ['LB', 10, 4.536, null],
    'M3' => ['M3', 2, null, 2.0],
    'LT' => ['LT', 500, null, 0.5],
]);

test('FR-011: sin densidades -- una unidad de peso no da volumen ni al revés', function () {
    expect(LoadMeasurementService::estimate('KG', 10))->toBe(['kg' => 10.0, 'm3' => null])
        ->and(LoadMeasurementService::estimate('LT', 1000))->toBe(['kg' => null, 'm3' => 1.0]);
});

test('S1: el peso estimado del residuo (en kg) completa la dimensión que falta', function () {
    expect(LoadMeasurementService::estimate('LT', 1000, estimatedWeightKg: 900))->toBe(['kg' => 900.0, 'm3' => 1.0]);
});

test('S1: las medidas del residuo en cm completan el volumen, por la cantidad de contenedores si existe', function () {
    $load = LoadMeasurementService::estimate('KG', 50, heightCm: 100, widthCm: 100, lengthCm: 50, containerQuantity: 4);

    expect($load['kg'])->toBe(50.0)
        ->and($load['m3'])->toEqualWithDelta(2.0, 0.0001);

    expect(LoadMeasurementService::estimate('KG', 50, heightCm: 100, widthCm: 100, lengthCm: 50)['m3'])->toEqualWithDelta(0.5, 0.0001);
});

test('S1: el volumen de la cabecera solo se usa si la solicitud tiene un único residuo', function () {
    expect(LoadMeasurementService::estimate('KG', 50, headerVolumeM3: 3.2, isSingleItem: true)['m3'])->toEqualWithDelta(3.2, 0.0001)
        ->and(LoadMeasurementService::estimate('KG', 50, headerVolumeM3: 3.2, isSingleItem: false)['m3'])->toBeNull();
});

test('FR-011: unidad desconocida o sin dato -> NULL (sin dato en esa dimensión)', function () {
    expect(LoadMeasurementService::estimate('UND', 5))->toBe(['kg' => null, 'm3' => null])
        ->and(LoadMeasurementService::estimate(null, 5))->toBe(['kg' => null, 'm3' => null]);
});

test('S2: la capacidad en kg del vehículo solo cuenta con KG o TON; 0 o NULL es sin capacidad', function () {
    $vehicle = fn (array $attributes) => new Vehicle($attributes);

    expect(LoadMeasurementService::vehicleCapacityKg($vehicle(['max_load_capacity' => 1000, 'capacity_unit' => 'KG'])))->toBe(1000.0)
        ->and(LoadMeasurementService::vehicleCapacityKg($vehicle(['max_load_capacity' => 2, 'capacity_unit' => 'TON'])))->toBe(2000.0)
        ->and(LoadMeasurementService::vehicleCapacityKg($vehicle(['max_load_capacity' => 5, 'capacity_unit' => 'M3'])))->toBeNull()
        ->and(LoadMeasurementService::vehicleCapacityKg($vehicle(['max_load_capacity' => 0, 'capacity_unit' => 'KG'])))->toBeNull()
        ->and(LoadMeasurementService::vehicleCapacityKg($vehicle(['max_load_capacity' => null, 'capacity_unit' => 'KG'])))->toBeNull();

    expect(LoadMeasurementService::vehicleCapacityM3($vehicle(['max_volume_m3' => 10])))->toBe(10.0)
        ->and(LoadMeasurementService::vehicleCapacityM3($vehicle(['max_volume_m3' => null])))->toBeNull();
});
