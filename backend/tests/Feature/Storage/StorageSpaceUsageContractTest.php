<?php

use App\Services\Storage\EmptyStorageSpaceUsage;
use App\Services\Storage\StorageSpaceUsage;
use Tests\Support\FakeStorageSpaceUsage;

// Spec 026 (T007; research R4, FR-009): contrato de la ocupación de los
// espacios. En esta spec no hay inventario y la implementación registrada
// reporta todo vacío; la spec 027 la reemplaza leyendo
// `waste_storage_placements` y debe cumplir este mismo contrato.

dataset('s26 usages', [
    'registrada (spec 026, vacía)' => [fn () => app(StorageSpaceUsage::class), []],
    'falsa con stock' => [fn () => new FakeStorageSpaceUsage([7 => '150.5', 9 => '0']), [7]],
]);

test('spec 026 FR-009: la implementación registrada es la vacía', function () {
    expect(app(StorageSpaceUsage::class))->toBeInstanceOf(EmptyStorageSpaceUsage::class);
});

test('spec 026 FR-009 contrato: hasStock() devuelve, de los ids pedidos, solo los que tienen residuos', function (Closure $usage, array $expected) {
    expect($usage()->hasStock([7, 8, 9]))->toBe($expected)
        ->and($usage()->hasStock([]))->toBe([]);
})->with('s26 usages');

test('spec 026 FR-009 contrato: storedQuantity() es un decimal con 3 cifras, 0.000 sin residuos', function (Closure $usage, array $expected) {
    $usage = $usage();

    foreach ([7, 8, 9] as $id) {
        $quantity = $usage->storedQuantity($id);

        expect($quantity)->toMatch('/^\d+\.\d{3}$/')
            ->and(bccomp($quantity, '0', 3) > 0)->toBe(in_array($id, $expected, true));
    }
})->with('s26 usages');
