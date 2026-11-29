<?php

use App\Services\Storage\StorageInventoryService;
use App\Services\Storage\UnplacedQuantity;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (Clarification 25): si una conciliación acordada baja el tope por
// debajo de lo ya ubicado, lo almacenado se respeta, Por ubicar queda en 0 y
// la diferencia (`over_placed_kg`) se expone para ajustarla con una merma.

test('spec 027 Clarification 25: con el tope por debajo de lo ubicado, Por ubicar en 0 y la diferencia en el residuo', function () {
    $s = StorageInventoryScenario::make($this);
    $ops = $s->c->gestorOperations;
    $inA = StorageInventoryService::place($ops, $s->lot, $s->spaceA, '1000.000', null);
    StorageInventoryService::place($ops, $s->lot, $s->spaceB, '400.000', null);
    $s->g->conciliate('1200.000');
    $branch = $s->c->plant->id;

    expect(UnplacedQuantity::forLots([$s->lot->id])[$s->lot->id])->toBe('0.000')
        ->and(UnplacedQuantity::overPlacedForLots([$s->lot->id])[$s->lot->id])->toBe('200.000');

    $content = $this->actingAs($ops)->getJson("/api/admin/storage-spaces/{$s->spaceA->id}/contents")->assertOk()->json('data.items.0.lot');
    $unplaced = collect($this->actingAs($ops)->getJson("/api/admin/branches/{$branch}/storage-inventory/unplaced")->assertOk()->json('data'))->firstWhere('lot.lot_uuid', $s->lot->uuid);
    $search = collect($this->actingAs($ops)->getJson("/api/admin/branches/{$branch}/storage-inventory/search?q=generador tres")->assertOk()->json('data'))->firstWhere('lot.lot_uuid', $s->lot->uuid);

    expect($content['over_placed_kg'])->toBe('200.000')
        ->and($unplaced)->toMatchArray(['unplaced_kg' => '0.000'])
        ->and($unplaced['lot']['over_placed_kg'])->toBe('200.000')
        ->and($search['lot']['over_placed_kg'])->toBe('200.000');

    // No se ubica más; la merma de la diferencia la ajusta.
    $s->place($this, $ops, $s->lot, $s->spaceL, '1', '1')->assertUnprocessable()->assertJsonPath('code', 'UNPLACED_EXCEEDED');
    $this->actingAs($ops)->postJson("/api/admin/storage-placements/{$inA->uuid}/withdraw", ['type' => 'SHRINKAGE', 'quantity_kg' => '200', 'reason' => 'Ajuste por conciliación'])
        ->assertOk()->assertJsonPath('data.lot.over_placed_kg', '0.000');
    expect(UnplacedQuantity::forLots([$s->lot->id])[$s->lot->id])->toBe('0.000');
});
