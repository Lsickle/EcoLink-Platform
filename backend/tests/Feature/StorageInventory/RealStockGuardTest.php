<?php

use App\Models\StorageArea;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T003; research R4; FR-020): el rediseño de la spec 026 ve la
// ocupación real del inventario. Un espacio con residuos no se elimina ni baja
// su capacidad por debajo de lo almacenado; vacío, sí.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->admin = $this->s->c->gestorAdmin;
    $this->s->stock($this->s->lot, $this->s->spaceA, '400.000');
});

test('spec 027 R4: el layout muestra la ocupación real del espacio', function () {
    $spaces = collect($this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-layout")->assertOk()->json('data.floors'))
        ->flatMap(fn (array $floor) => collect($floor['areas'])->flatMap(fn (array $area) => $area['spaces']))->keyBy('id');

    expect($spaces[$this->s->spaceA->id])->toMatchArray(['has_stock' => true, 'stored_quantity' => '400.000'])
        ->and($spaces[$this->s->spaceB->id]['has_stock'])->toBeFalse();
});

test('spec 027 R4 FR-020: el área de un espacio con residuos no se elimina; vacía, sí', function () {
    $areaA = StorageArea::query()->findOrFail($this->s->spaceA->storage_area_id);
    $areaB = StorageArea::query()->findOrFail($this->s->spaceB->storage_area_id);

    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$areaA->id}", ['expected_version' => $areaA->version])
        ->assertUnprocessable()->assertJsonPath('code', 'SPACE_HAS_STOCK');
    $this->actingAs($this->admin)->deleteJson("/api/admin/storage-areas/{$areaB->id}", ['expected_version' => $areaB->version])->assertNoContent();
});
