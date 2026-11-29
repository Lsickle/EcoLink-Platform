<?php

use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (/code-review 3; backend/CLAUDE.md): factories de estancias y
// movimientos, válidas para los triggers de la migración.

test('spec 027 /code-review 3: las factories crean una estancia y un movimiento válidos', function () {
    $s = StorageInventoryScenario::make($this);

    $placement = StoragePlacement::factory()->in($s->lot, $s->spaceL)->create(['quantity_kg' => '20.000']);
    $movement = StorageMovement::factory()->placed($s->lot, $s->spaceL)->create();

    expect($placement->only(['received_lot_id', 'branch_location_id', 'storage_area_id', 'organization_id']))->toBe([
        'received_lot_id' => $s->lot->id, 'branch_location_id' => $s->spaceL->id, 'storage_area_id' => $s->spaceL->storage_area_id, 'organization_id' => $s->c->gestor->id,
    ])->and($placement->quantity_l)->not->toBeNull()
        ->and($movement->only(['type', 'to_location_id', 'organization_id']))->toBe(['type' => 'PLACE', 'to_location_id' => $s->spaceL->id, 'organization_id' => $s->c->gestor->id]);
});
