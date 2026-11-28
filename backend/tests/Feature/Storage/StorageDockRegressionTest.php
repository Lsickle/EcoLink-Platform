<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\StorageArea;
use App\Models\StorageFloor;

// Spec 026 (T004; research R1, data-model "Usos existentes"): los espacios de
// almacenamiento son filas STORAGE de `branch_locations`; los muelles (DOCK)
// conservan su comportamiento y nunca muestran un espacio.

beforeEach(function () {
    scrSeedCatalogs();

    $this->organization = Organization::factory()->create();
    $this->branch = Branch::factory()->create(['organization_id' => $this->organization->id]);
    $this->dock = BranchLocation::factory()->create(['branch_id' => $this->branch->id, 'code' => 'M1', 'name' => 'Muelle 1']);
    $this->space = BranchLocation::factory()->storageSpace(StorageArea::factory()->for(StorageFloor::factory()->for($this->branch), 'floor'))->create();
    $this->admin = scrUser($this->organization->id);
});

test('spec 026 R1: los modelos distinguen muelles y espacios con los scopes docks() y storageSpaces()', function () {
    expect($this->dock->fresh()->location_type)->toBe(BranchLocation::TYPE_DOCK)
        ->and($this->space->location_type)->toBe(BranchLocation::TYPE_STORAGE)
        ->and($this->space->branch_id)->toBe($this->branch->id)
        ->and(BranchLocation::query()->docks()->pluck('id')->all())->toBe([$this->dock->id])
        ->and(BranchLocation::query()->storageSpaces()->pluck('id')->all())->toBe([$this->space->id])
        ->and($this->space->storageArea->floor->branch_id)->toBe($this->branch->id)
        ->and($this->space->storageArea->spaces->pluck('id')->all())->toBe([$this->space->id]);
});

test('spec 026 R1: el listado de muelles no muestra espacios de almacenamiento', function () {
    $this->actingAs($this->admin)->getJson('/api/admin/branch-locations?branch_id='.$this->branch->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->dock->id);
});

test('spec 026 R1: ver o editar un espacio por la API de muelles responde 404', function () {
    $this->actingAs($this->admin)->getJson("/api/admin/branch-locations/{$this->space->id}")->assertNotFound();
    $this->actingAs($this->admin)->putJson("/api/admin/branch-locations/{$this->space->id}", ['name' => 'Otro'])->assertNotFound();

    expect($this->space->fresh()->name)->not->toBe('Otro');
});

test('spec 026 R1: un muelle creado por la API queda DOCK y se sigue viendo y editando', function () {
    $id = $this->actingAs($this->admin)->postJson('/api/admin/branch-locations', ['branch_id' => $this->branch->id, 'code' => 'M2', 'name' => 'Muelle 2'])
        ->assertCreated()->json('branch_location.id');

    expect(BranchLocation::query()->findOrFail($id)->location_type)->toBe(BranchLocation::TYPE_DOCK);

    $this->actingAs($this->admin)->getJson("/api/admin/branch-locations/{$id}")->assertOk();
    $this->actingAs($this->admin)->putJson("/api/admin/branch-locations/{$id}", ['name' => 'Muelle dos'])->assertOk()
        ->assertJsonPath('branch_location.name', 'Muelle dos');
});

test('spec 026 R1: la cita de recepción solo resuelve muelles como dock_location', function () {
    $schedule = PlantReceptionSchedule::factory()->create(['dock_location_id' => $this->dock->id]);
    expect($schedule->dockLocation?->id)->toBe($this->dock->id);

    $schedule->forceFill(['dock_location_id' => $this->space->id])->save();
    expect($schedule->fresh()->dockLocation)->toBeNull();
});
