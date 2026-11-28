<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\StorageArea;
use App\Services\Storage\StorageSpaceUsage;
use Tests\Support\FakeStorageSpaceUsage;
use Tests\Support\StorageLayoutScenario;

// Spec 026 (T015; FR-009, research R4, US4 escenario 1, SC-003): un espacio
// con residuos no se divide, no se une, no se achica, no cambia de unidad, no
// baja su capacidad por debajo de lo almacenado y no se elimina, ni su área ni
// su piso. El inventario es la spec 027: aquí la ocupación es falsa.

beforeEach(function () {
    scrSeedCatalogs();

    $this->gestor = scrOrganization('GESTOR');
    $this->branch = Branch::factory()->create(['organization_id' => $this->gestor->id]);
    $this->admin = scrUser($this->gestor->id);
    $this->usage = new FakeStorageSpaceUsage;
    app()->instance(StorageSpaceUsage::class, $this->usage);

    $this->floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $this->floor);
    $this->west = $area['spaces'][0]['id'];

    // Bodega de 20 × 12 dividida a los 8 m: oeste (con residuos) | este.
    $this->area = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'layout' => ['dir' => 'V', 'at' => 8, 'a' => ['space_id' => $this->west], 'b' => ['key' => 'tmp-1']],
        'spaces' => [
            ['id' => $this->west, 'key' => null] + StorageLayoutScenario::spaceProps(['name' => 'Oeste', 'max_capacity' => 8000]),
            ['id' => null, 'key' => 'tmp-1'] + StorageLayoutScenario::spaceProps(['name' => 'Este', 'max_capacity' => 12000]),
        ],
    ]))->assertOk()->json('data');
    $this->east = collect($this->area['spaces'])->firstWhere('name', 'Este')['id'];

    $this->usage->stored = [$this->west => '150.000'];
});

/** @return list<array<string, mixed>> */
function s26GuardSpaces(int $west, ?int $east, array $westOverrides = [], array $eastOverrides = []): array
{
    $spaces = [['id' => $west, 'key' => null] + StorageLayoutScenario::spaceProps(['name' => 'Oeste', 'max_capacity' => 8000, ...$westOverrides])];

    if ($east !== null) {
        $spaces[] = ['id' => $east, 'key' => null] + StorageLayoutScenario::spaceProps(['name' => 'Este', 'max_capacity' => 12000, ...$eastOverrides]);
    }

    return $spaces;
}

function s26AssertStockRejected($response, array $spaceIds): void
{
    $response->assertUnprocessable()
        ->assertJsonPath('code', 'SPACE_HAS_STOCK')
        ->assertJsonPath('space_ids', $spaceIds)
        ->assertJsonValidationErrors('spaces');
}

test('spec 026 FR-009: el layout informa has_stock y stored_quantity del espacio con residuos', function () {
    $space = collect($this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")->json('data.floors.0.areas.0.spaces'))
        ->keyBy('id');

    expect($space[$this->west]['has_stock'])->toBeTrue()
        ->and($space[$this->west]['stored_quantity'])->toBe('150.000')
        ->and($space[$this->east]['has_stock'])->toBeFalse();
});

test('spec 026 FR-009: un espacio con residuos no se divide', function () {
    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, [
        'layout' => ['dir' => 'V', 'at' => 8, 'a' => ['dir' => 'H', 'at' => 6, 'a' => ['space_id' => $this->west], 'b' => ['key' => 'tmp-2']], 'b' => ['space_id' => $this->east]],
        'spaces' => [...s26GuardSpaces($this->west, $this->east), ['id' => null, 'key' => 'tmp-2'] + StorageLayoutScenario::spaceProps()],
    ]));

    s26AssertStockRejected($response, [$this->west]);
    expect(BranchLocation::query()->storageSpaces()->where('storage_area_id', $this->area['id'])->count())->toBe(2);
});

test('spec 026 FR-009: un espacio con residuos no se une con otro, lo conserve o no', function (bool $keepStocked) {
    $kept = $keepStocked ? $this->west : $this->east;

    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, [
        'layout' => ['space_id' => $kept],
        'spaces' => [['id' => $kept, 'key' => null] + StorageLayoutScenario::spaceProps()],
    ]));

    s26AssertStockRejected($response, [$this->west]);
    expect(BranchLocation::query()->find($this->east))->not->toBeNull();
})->with(['conserva el espacio con residuos' => true, 'conserva el otro' => false]);

test('spec 026 FR-009: un espacio con residuos no se achica (mover la línea hacia él o reducir el área)', function (Closure $overrides) {
    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, $overrides($this)));

    s26AssertStockRejected($response, [$this->west]);
    expect(StorageArea::query()->findOrFail($this->area['id'])->version)->toBe(2);
})->with([
    'línea a los 6 m' => [fn ($test) => ['layout' => ['dir' => 'V', 'at' => 6, 'a' => ['space_id' => $test->west], 'b' => ['space_id' => $test->east]]]],
    'ancho de 12 a 10 m' => [fn ($test) => ['width' => 10]],
]);

test('spec 026 FR-009 R3 (seguridad): un espacio rectangular con residuos tampoco crece ni baja su alto', function (Closure $overrides) {
    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, $overrides($this)));

    s26AssertStockRejected($response, [$this->west]);
})->with([
    'línea a los 10 m (crece)' => [fn ($test) => ['layout' => ['dir' => 'V', 'at' => 10, 'a' => ['space_id' => $test->west], 'b' => ['space_id' => $test->east]]]],
    'alto de 5 a 4 m' => [fn ($test) => ['spaces' => s26GuardSpaces($test->west, $test->east, ['height_m' => 4])]],
]);

test('spec 026 FR-009: un espacio con residuos sí cambia nombre, umbrales y sube su alto, y se mueve con el área', function () {
    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, [
        'x' => 5, 'y' => 3,
        'spaces' => s26GuardSpaces($this->west, $this->east, ['name' => 'Oeste RESPEL', 'height_m' => 6, 'warn_pct' => 60, 'crit_pct' => 80]),
    ]))->assertOk();

    expect(BranchLocation::query()->findOrFail($this->west)->only(['name', 'height_m', 'canvas_width']))->toBe(['name' => 'Oeste RESPEL', 'height_m' => 6, 'canvas_width' => 8]);
});

test('spec 026 FR-009: un espacio con residuos no cambia de unidad ni baja su capacidad por debajo de lo almacenado', function (array $westOverrides, bool $allowed) {
    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, [
        'spaces' => s26GuardSpaces($this->west, $this->east, $westOverrides),
    ]));

    $allowed ? $response->assertOk() : s26AssertStockRejected($response, [$this->west]);
})->with([
    'unidad a litros' => [['capacity_unit' => 'L'], false],
    'capacidad 100 < 150 almacenados' => [['max_capacity' => 100], false],
    'capacidad 150 = almacenado' => [['max_capacity' => 150], true],
]);

test('spec 026 FR-009: el espacio sin residuos sigue editable aunque su vecino tenga', function () {
    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$this->area['id']}", StorageLayoutScenario::areaPut($this->area, [
        'spaces' => s26GuardSpaces($this->west, $this->east, [], ['capacity_unit' => 'L', 'max_capacity' => 5]),
    ]))->assertOk();
});

test('spec 026 FR-009: un área o un piso con residuos no se elimina', function () {
    s26AssertStockRejected($this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$this->area['id']}", ['expected_version' => 2]), [$this->west]);
    s26AssertStockRejected($this->actingAs($this->admin)->deleteJson("/api/admin/storage-floors/{$this->floor->id}", ['expected_version' => 1]), [$this->west]);

    expect(StorageArea::query()->find($this->area['id']))->not->toBeNull();
});

test('spec 026 FR-009 R3 (seguridad): una elipse o una forma libre con residuos no cambia de forma; solo se traslada', function () {
    $ellipse = StorageLayoutScenario::area($this, $this->floor, ['shape' => 'ELLIPSE', 'x' => 7, 'y' => 5, 'length' => null, 'width' => null, 'radius_x' => 6, 'radius_y' => 4]);
    $polygon = StorageLayoutScenario::area($this, $this->floor, ['shape' => 'POLYGON', 'x' => 1, 'y' => 20, 'length' => null, 'width' => null, 'points' => [[0, 0], [10, 0], [10, 6], [0, 6]]]);
    $ellipseSpace = $ellipse['spaces'][0]['id'];
    $polygonSpace = $polygon['spaces'][0]['id'];
    $this->usage->stored = [$ellipseSpace => '10', $polygonSpace => '10'];

    foreach ([['radius_x' => 5], ['radius_x' => 7], ['radius_y' => 5]] as $radii) {
        s26AssertStockRejected($this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$ellipse['id']}", StorageLayoutScenario::areaPut($ellipse, $radii)), [$ellipseSpace]);
    }

    foreach ([[[0, 0], [10, 0], [8, 6], [0, 6]], [[0, 0], [12, 0], [12, 6], [0, 6]], [[0, 0], [5, 0], [10, 0], [10, 6], [0, 6]]] as $points) {
        s26AssertStockRejected($this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$polygon['id']}", StorageLayoutScenario::areaPut($polygon, ['points' => $points])), [$polygonSpace]);
    }

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$ellipse['id']}", StorageLayoutScenario::areaPut($ellipse, ['x' => 9, 'y' => 6]))->assertOk();
    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$polygon['id']}", StorageLayoutScenario::areaPut($polygon, ['x' => 3, 'y' => 22]))->assertOk();
});

test('spec 026 FR-009 R3 (seguridad, escenario del revisor): un polígono válido que envuelve al viejo sin contenerlo no reemplaza al espacio con residuos', function () {
    $polygon = StorageLayoutScenario::area($this, $this->floor, ['shape' => 'POLYGON', 'x' => 5, 'y' => 30, 'length' => null, 'width' => null,
        'points' => [[0, 0], [1, 0], [10, 0], [10, 9], [10, 10], [0, 10]]]);
    $this->usage->stored = [$polygon['spaces'][0]['id'] => '10'];

    $response = $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$polygon['id']}", StorageLayoutScenario::areaPut($polygon, [
        'points' => [[-1, -1], [11, 11], [12, 11], [0, -1], [0, -3], [20, -3], [20, 20], [-3, 20], [-3, -1]],
    ]));

    s26AssertStockRejected($response, [$polygon['spaces'][0]['id']]);
});
