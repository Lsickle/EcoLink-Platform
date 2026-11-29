<?php

use App\Services\Storage\PlacementStorageSpaceUsage;
use App\Services\Storage\StorageSpaceUsage;
use Tests\Support\FakeStorageSpaceUsage;

// Spec 026 (T007; research R4, FR-009): contrato de la ocupación de los
// espacios. Desde la spec 027 (research R4) la implementación registrada lee
// `storage_placements` y cumple este mismo contrato.

dataset('s26 usages', [
    'registrada (spec 027, sin estancias)' => [fn () => app(StorageSpaceUsage::class), []],
    'falsa con stock' => [fn () => new FakeStorageSpaceUsage([7 => '150.5', 9 => '0']), [7]],
]);

// Spec 027 (T003, research R4): desde el inventario, la registrada lee `storage_placements`.
test('spec 027 R4: la implementación registrada es la del inventario real', function () {
    expect(app(StorageSpaceUsage::class))->toBeInstanceOf(PlacementStorageSpaceUsage::class);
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
