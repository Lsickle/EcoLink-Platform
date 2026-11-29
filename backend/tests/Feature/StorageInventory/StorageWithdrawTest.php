<?php

use App\Models\SecurityLog;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\WasteQuantityEvent;
use App\Services\Storage\StorageInventoryService;
use App\Services\Storage\UnplacedQuantity;
use App\Services\Treatments\TreatmentBalance;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T010, T011; contracts §2; US7, US9; FR-012, FR-013, FR-019,
// Clarification 16): merma o ajuste y entrega a otro gestor; historial.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->inA = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '300.000', null);
    $this->withdraw = fn (StoragePlacement $placement, array $body) => $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$placement->uuid}/withdraw", $body);
});

test('spec 027 FR-012 US7-1 US7-2: la merma exige justificación y saca la cantidad del espacio', function () {
    ($this->withdraw)($this->inA, ['type' => 'SHRINKAGE', 'quantity_kg' => '5'])->assertUnprocessable()->assertJsonPath('code', 'REASON_REQUIRED');
    ($this->withdraw)($this->inA, ['type' => 'SHRINKAGE', 'quantity_kg' => '5', 'reason' => '   '])->assertUnprocessable()->assertJsonPath('code', 'REASON_REQUIRED');

    ($this->withdraw)($this->inA, ['type' => 'SHRINKAGE', 'quantity_kg' => '5', 'reason' => 'Pérdida de humedad'])->assertOk()->assertJsonPath('data.quantity_kg', '295.000');

    $movement = StorageMovement::query()->where('type', 'SHRINKAGE')->sole();
    expect($movement->reason)->toBe('Pérdida de humedad')
        ->and($movement->to_location_id)->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'STORAGE_SHRINKAGE')->count())->toBe(1);
});

test('spec 027 FR-012 US7-3 Clarification 16: la entrega exige destino y referencia y llena la entregada a otro gestor del lote, sin tocar el saldo ni Por ubicar', function () {
    $balanceBefore = TreatmentBalance::forLots([$this->s->lot->id])[$this->s->lot->id]['balance_kg'];

    ($this->withdraw)($this->inA, ['type' => 'DELIVERY', 'quantity_kg' => '20', 'reference' => 'REM-1'])->assertUnprocessable()->assertJsonPath('code', 'DESTINATION_REQUIRED');
    ($this->withdraw)($this->inA, ['type' => 'DELIVERY', 'quantity_kg' => '20', 'destination' => 'Gestor Externo'])->assertUnprocessable()->assertJsonPath('code', 'DESTINATION_REQUIRED');

    ($this->withdraw)($this->inA, ['type' => 'DELIVERY', 'quantity_kg' => '20', 'destination' => 'Gestor Externo', 'reference' => 'REM-1'])->assertOk()->assertJsonPath('data.quantity_kg', '280.000');
    ($this->withdraw)($this->inA, ['type' => 'DELIVERY', 'quantity_kg' => '10.5', 'destination' => 'Gestor Externo', 'reference' => 'REM-2'])->assertOk();

    $event = WasteQuantityEvent::query()->where('subject_type', 'RECEIVED_LOT')->where('stage', 'DELIVERED')->orderByDesc('id')->first();
    expect($this->s->lot->fresh()->delivered_kg)->toBe('30.500')
        ->and($event->source)->toBe('STORAGE')
        ->and($event->old_kg)->toBe('20.000')
        ->and($event->new_kg)->toBe('30.500')
        ->and(TreatmentBalance::forLots([$this->s->lot->id])[$this->s->lot->id]['balance_kg'])->toBe($balanceBefore)
        ->and(UnplacedQuantity::forLots([$this->s->lot->id])[$this->s->lot->id])->toBe('1200.000')
        ->and(StorageMovement::query()->where('type', 'DELIVERY')->pluck('reference')->all())->toBe(['REM-1', 'REM-2']);
});

test('spec 027 FR-013: no sale más de lo almacenado; de un espacio en litros pide los litros, salvo si salen todos los kg', function () {
    ($this->withdraw)($this->inA, ['type' => 'SHRINKAGE', 'quantity_kg' => '300.001', 'reason' => 'x'])->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_STORED');

    $inL = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceL, '100.000', '120.000');
    ($this->withdraw)($inL, ['type' => 'SHRINKAGE', 'quantity_kg' => '10', 'reason' => 'Evaporación'])->assertUnprocessable()->assertJsonPath('code', 'LITERS_REQUIRED');
    ($this->withdraw)($inL, ['type' => 'SHRINKAGE', 'quantity_kg' => '10', 'quantity_l' => '12', 'reason' => 'Evaporación'])->assertOk()->assertJsonPath('data.quantity_l', '108.000');
    ($this->withdraw)($inL, ['type' => 'SHRINKAGE', 'quantity_kg' => '90', 'reason' => 'Ajuste de inventario'])->assertOk()
        ->assertJsonPath('data.quantity_kg', '0.000')->assertJsonPath('data.quantity_l', '0.000');
});

test('spec 027 FR-022 contracts §2: Técnico 403, staff 403, otra organización 404; tipo inválido 422', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->c->platform->id);
    $body = ['type' => 'SHRINKAGE', 'quantity_kg' => '1', 'reason' => 'x'];

    $this->actingAs($this->s->c->gestorTechnician)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/withdraw", $body)->assertForbidden();
    $this->actingAs($staff)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/withdraw", $body)->assertForbidden();
    $this->actingAs($this->s->c->gestor2Admin)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/withdraw", $body)->assertNotFound();
    $this->actingAs($this->ops)->postJson('/api/admin/storage-placements/no-es-uuid/withdraw', $body)->assertNotFound();
    ($this->withdraw)($this->inA, [...$body, 'type' => 'RETURN'])->assertUnprocessable()->assertJsonValidationErrors(['type']);
});

test('spec 027 FR-019 US9: historial por residuo, por espacio y por estancia, más reciente primero, con quién, cantidades y motivo', function () {
    StorageInventoryService::transfer($this->ops, $this->inA, $this->s->spaceB, '100.000', null, null);
    StorageInventoryService::withdraw($this->ops, $this->inA->fresh(), ['type' => 'SHRINKAGE', 'quantity_kg' => '5.000', 'reason' => 'Humedad']);

    $lot = $this->actingAs($this->s->c->gestorTechnician)->getJson("/api/admin/received-lots/{$this->s->lot->uuid}/storage-movements")->assertOk();
    expect(collect($lot->json('data'))->pluck('type')->all())->toBe(['SHRINKAGE', 'TRANSFER', 'PLACE'])
        ->and($lot->json('data.0'))->toMatchArray(['reason' => 'Humedad', 'quantity_kg' => '5.000', 'to' => null])
        ->and($lot->json('data.0.from'))->toBe(['id' => $this->s->spaceA->id, 'name' => 'A1'])
        ->and($lot->json('data.0.user.name'))->not->toBeEmpty()
        ->and($lot->json('meta.total'))->toBe(3);

    $spaceB = $this->actingAs($this->ops)->getJson("/api/admin/storage-spaces/{$this->s->spaceB->id}/movements")->assertOk();
    expect(collect($spaceB->json('data'))->pluck('type')->all())->toBe(['TRANSFER'])
        ->and($spaceB->json('data.0.lot.lot_uuid'))->toBe($this->s->lot->uuid);

    $placement = $this->actingAs($this->ops)->getJson("/api/admin/storage-placements/{$this->inA->uuid}/movements")->assertOk();
    expect(collect($placement->json('data'))->pluck('type')->all())->toBe(['SHRINKAGE', 'TRANSFER', 'PLACE']);

    $this->actingAs($this->s->c->gestor2Admin)->getJson("/api/admin/received-lots/{$this->s->lot->uuid}/storage-movements")->assertNotFound();
    $this->actingAs($this->s->c->gestor2Admin)->getJson("/api/admin/storage-spaces/{$this->s->spaceB->id}/movements")->assertNotFound();
});
