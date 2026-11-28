<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use App\Policies\StorageLayoutPolicy;
use App\Services\Storage\StorageLayoutService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\StorageLayoutScenario;

// Spec 026, revisión de seguridad (R4, R5, R7): entradas acotadas antes de
// expandir reglas, topes por sede y piso, limitador de escrituras, 404
// uniforme en carreras, `expected_version` obligatorio al borrar y rollback
// protegido.

beforeEach(function () {
    scrSeedCatalogs();

    $this->gestor = scrOrganization('GESTOR');
    $this->branch = Branch::factory()->create(['organization_id' => $this->gestor->id]);
    $this->admin = scrUser($this->gestor->id);
});

test('spec 026 R4 (seguridad): más de 100 espacios, o layout/points/spaces de otro tipo, se rechazan antes de validar cada espacio', function (Closure $overrides, string $field) {
    $area = StorageLayoutScenario::area($this, StorageLayoutScenario::floor($this));

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, $overrides($area)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field)
        ->assertJsonMissingValidationErrors('spaces.0.name');
})->with([
    '101 espacios' => [fn () => ['spaces' => array_fill(0, 101, ['id' => null])], 'spaces'],
    'spaces texto' => [fn () => ['spaces' => 'x'], 'spaces'],
    'layout texto' => [fn () => ['layout' => 'x'], 'layout'],
    'layout lista' => [fn () => ['layout' => [1, 2]], 'layout'],
    'points texto' => [fn () => ['points' => 'x'], 'points'],
]);

test('spec 026 R5 (seguridad): una sede admite hasta 50 pisos (422 FLOOR_LIMIT)', function () {
    StorageFloor::factory()->count(StorageLayoutService::MAX_FLOORS_PER_BRANCH)->for($this->branch)->create();

    $this->actingAs($this->admin)->postJson("/api/admin/branches/{$this->branch->id}/storage-floors", ['name' => 'Uno más'])
        ->assertUnprocessable()->assertJsonPath('code', 'FLOOR_LIMIT')->assertJsonValidationErrors('storage_floor');
});

test('spec 026 R5 (seguridad): un piso admite hasta 200 áreas (422 AREA_LIMIT)', function () {
    $floor = StorageFloor::factory()->for($this->branch)->create();
    StorageArea::factory()->count(StorageLayoutService::MAX_AREAS_PER_FLOOR)->for($floor, 'floor')->create();

    $this->actingAs($this->admin)->postJson("/api/admin/storage-floors/{$floor->id}/areas", StorageLayoutScenario::rectPayload())
        ->assertUnprocessable()->assertJsonPath('code', 'AREA_LIMIT')->assertJsonValidationErrors('storage_area');
});

test('spec 026 R5 (seguridad): las escrituras tienen un límite de 60 por minuto por usuario', function () {
    for ($i = 0; $i < 60; $i++) {
        $this->actingAs($this->admin)->deleteJson('/api/admin/storage-areas/999999')->assertNotFound();
    }

    $this->actingAs($this->admin)->deleteJson('/api/admin/storage-areas/999999')->assertStatus(429);
    $this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->branch->id}/storage-layout")->assertOk();
});

test('spec 026 R7(a) (seguridad): si el área o el piso desaparecen en medio de la operación, el servicio responde el mismo 404', function (Closure $call) {
    $floor = StorageFloor::factory()->for($this->branch)->create();
    $area = StorageArea::factory()->for($floor, 'floor')->create();
    $service = app(StorageLayoutService::class);
    $floor->delete();
    $area->delete();

    try {
        $call($service, $floor, $area, $this->admin);
        $this->fail('Se esperaba un 404.');
    } catch (HttpException $exception) {
        expect($exception->getStatusCode())->toBe(404)->and($exception->getMessage())->toBe(StorageLayoutPolicy::NOT_FOUND_MESSAGE);
    }
})->with([
    'renombrar piso' => [fn ($service, $floor, $area, $actor) => $service->updateFloor($floor, ['name' => 'X', 'sort_order' => 1, 'expected_version' => 1], $actor)],
    'borrar piso' => [fn ($service, $floor, $area, $actor) => $service->deleteFloor($floor, 1, $actor)],
    'crear área' => [fn ($service, $floor, $area, $actor) => $service->createArea($floor, StorageLayoutScenario::rectPayload(), $actor)],
    'guardar área' => [fn ($service, $floor, $area, $actor) => $service->updateArea($area, ['expected_version' => 1], $actor)],
    'borrar área' => [fn ($service, $floor, $area, $actor) => $service->deleteArea($area, 1, $actor)],
]);

test('spec 026 R7(b) (seguridad): los DELETE exigen expected_version', function () {
    $floor = StorageLayoutScenario::floor($this);
    $area = StorageLayoutScenario::area($this, $floor);

    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$area['id']}")->assertUnprocessable()->assertJsonValidationErrors('expected_version');
    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-floors/{$floor->id}")->assertUnprocessable()->assertJsonValidationErrors('expected_version');

    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$area['id']}", ['expected_version' => 2])
        ->assertStatus(409)->assertJsonPath('code', 'AREA_CHANGED');
    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$area['id']}", ['expected_version' => 1])->assertNoContent();
});

test('spec 026 R7(d) y /code-review 3: el rollback de la migración 000003 se niega si waste_storage_placements tiene estancias de sus espacios', function () {
    $space = BranchLocation::factory()->storageSpace()->create();
    // Tabla mínima de la spec 027 (esquema-bd), solo para este test: el rollback la consulta directo, sin el binding.
    Schema::create('waste_storage_placements', function (Blueprint $table) {
        $table->id();
        $table->foreignId('branch_location_id');
        $table->string('placement_status', 30)->default('STORED');
        $table->timestampTz('deleted_at')->nullable();
    });
    DB::table('waste_storage_placements')->insert(['branch_location_id' => $space->id]);
    $migration = require database_path('migrations/2026_11_30_000003_add_storage_space_columns_to_branch_locations_table.php');

    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'residuos');
    expect(BranchLocation::query()->find($space->id))->not->toBeNull();
});

test('spec 026 /code-review 4: deleteArea devuelve los espacios que borró bajo el bloqueo', function () {
    $floor = StorageFloor::factory()->for($this->branch)->create();
    $space = BranchLocation::factory()->storageSpace(StorageArea::factory()->for($floor, 'floor'))->create();

    $deleted = app(StorageLayoutService::class)->deleteArea($space->storageArea, 1, $this->admin);

    expect($deleted)->toBe([$space->id]);
});
