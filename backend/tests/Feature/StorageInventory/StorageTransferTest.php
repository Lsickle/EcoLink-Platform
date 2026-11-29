<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\SecurityLog;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Services\Storage\StorageInventoryService;
use Illuminate\Support\Facades\DB;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T009; contracts §2; US4; FR-009, FR-013, FR-015, FR-019): traslado
// entre espacios.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->inA = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '300.000', null);
    $this->transfer = fn (StoragePlacement $from, BranchLocation $to, string $kg, array $extra = []) => $this->actingAs($this->ops)
        ->postJson("/api/admin/storage-placements/{$from->uuid}/transfer", ['to_space_id' => $to->id, 'quantity_kg' => $kg, ...$extra]);
});

test('spec 027 FR-009 US4-1: traslada 100 de 300 kg; origen y destino cambian, el libro y la auditoría lo registran', function () {
    $response = ($this->transfer)($this->inA, $this->s->spaceB, '100')->assertOk();

    expect($response->json('data.from'))->toMatchArray(['quantity_kg' => '200.000', 'unplaced_kg' => '1200.000'])
        ->and($response->json('data.to'))->toMatchArray(['quantity_kg' => '100.000'])
        ->and($response->json('data.to.space.id'))->toBe($this->s->spaceB->id);

    $movement = StorageMovement::query()->where('type', 'TRANSFER')->sole();
    expect($movement->only(['from_location_id', 'to_location_id', 'user_id']))->toBe(['from_location_id' => $this->s->spaceA->id, 'to_location_id' => $this->s->spaceB->id, 'user_id' => $this->ops->id])
        ->and($movement->balances['from'])->toMatchArray(['before' => '300.000', 'after' => '200.000'])
        ->and($movement->balances['to'])->toMatchArray(['before' => '0.000', 'after' => '100.000'])
        ->and(SecurityLog::query()->where('event_type', 'STORAGE_TRANSFERRED')->count())->toBe(1);
});

test('spec 027 FR-005 FR-013 US4-2: sin cupo en el destino o más de lo almacenado se rechaza; el mismo espacio no es un traslado', function () {
    $other = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '950.000', null);

    ($this->transfer)($this->inA, $this->s->spaceB, '100')->assertUnprocessable()->assertJsonPath('code', 'CAPACITY_EXCEEDED')->assertJsonPath('free', '50.000');
    ($this->transfer)($this->inA, $this->s->spaceB, '300.001')->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_STORED')->assertJsonPath('stored_kg', '300.000');
    ($this->transfer)($other, $this->s->spaceB, '1')->assertUnprocessable()->assertJsonPath('code', 'SAME_SPACE');

    expect(StorageMovement::query()->where('type', 'TRANSFER')->count())->toBe(0);
});

test('spec 027 FR-013 US4-3 US4-4: de kg a litros pide los litros que entran; de litros, los que salen; al sacar todos los kg salen todos los litros', function () {
    ($this->transfer)($this->inA, $this->s->spaceL, '100')->assertUnprocessable()->assertJsonPath('code', 'LITERS_REQUIRED');
    $inL = ($this->transfer)($this->inA, $this->s->spaceL, '100', ['quantity_l_in' => '120'])->assertOk()->json('data.to');
    expect($inL)->toMatchArray(['quantity_kg' => '100.000', 'quantity_l' => '120.000']);

    $placementL = StoragePlacement::query()->where('uuid', $inL['placement_uuid'])->sole();
    ($this->transfer)($placementL, $this->s->spaceB, '40')->assertUnprocessable()->assertJsonPath('code', 'LITERS_REQUIRED');
    ($this->transfer)($placementL, $this->s->spaceB, '40', ['quantity_l_out' => '121'])->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_STORED');
    ($this->transfer)($placementL, $this->s->spaceB, '40', ['quantity_l_out' => '50'])->assertOk()->assertJsonPath('data.from.quantity_l', '70.000');
    ($this->transfer)($placementL, $this->s->spaceB, '60')->assertOk()->assertJsonPath('data.from.quantity_kg', '0.000')->assertJsonPath('data.from.quantity_l', '0.000');

    expect(StorageMovement::query()->where('type', 'TRANSFER')->orderByDesc('id')->first()->quantity_l_out)->toBe('70.000');
});

test('spec 027 FR-001 FR-022: destino de otra sede de la organización → WRONG_BRANCH; de otra organización → 404; staff 403', function () {
    $floor = StorageFloor::factory()->create(['branch_id' => Branch::factory()->create(['organization_id' => $this->s->c->gestor->id])->id]);
    $elsewhere = StorageInventoryScenario::space($floor, 'Otra', 'O1', '1000.000', BranchLocation::UNIT_KG);
    $foreignFloor = StorageFloor::factory()->create(['branch_id' => $this->s->c->plant2->id]);
    $foreign = StorageInventoryScenario::space($foreignFloor, 'Ajena', 'X1', '1000.000', BranchLocation::UNIT_KG);
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->c->platform->id);

    ($this->transfer)($this->inA, $elsewhere, '10')->assertUnprocessable()->assertJsonPath('code', 'WRONG_BRANCH');
    ($this->transfer)($this->inA, $foreign, '10')->assertNotFound();
    $this->actingAs($staff)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/transfer", ['to_space_id' => $this->s->spaceB->id, 'quantity_kg' => '1'])->assertForbidden();
    $this->actingAs($this->s->c->gestor2Admin)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/transfer", ['to_space_id' => $this->s->spaceB->id, 'quantity_kg' => '1'])->assertNotFound();
});

test('spec 027 FR-015 R3 US4-6: toma el manejo y luego las dos áreas en orden de id; el rediseño de la 026 ve el traslado', function () {
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update') && preg_match('/from "([a-z_]+)"/', $query->sql, $m)) {
            $locks[] = [$m[1], $query->sql, $query->bindings];
        }
    });

    StorageInventoryService::transfer($this->ops, $this->inA, $this->s->spaceB, '300.000', null, null);

    $tables = array_column($locks, 0);
    $areaLock = $locks[array_search('storage_areas', $tables, true)];
    expect(array_search('reception_group_handlings', $tables, true))->toBeLessThan(array_search('storage_areas', $tables, true))
        ->and($areaLock[1])->toContain('order by "id" asc')
        ->and($areaLock[2])->toEqualCanonicalizing([$this->s->spaceA->storage_area_id, $this->s->spaceB->storage_area_id]);

    $areaA = StorageArea::query()->findOrFail($this->s->spaceA->storage_area_id);
    $areaB = StorageArea::query()->findOrFail($this->s->spaceB->storage_area_id);
    $this->actingAs($this->s->c->gestorAdmin)->deleteJson("/api/admin/storage-areas/{$areaB->id}", ['expected_version' => $areaB->version])
        ->assertUnprocessable()->assertJsonPath('code', 'SPACE_HAS_STOCK');
    $this->actingAs($this->s->c->gestorAdmin)->deleteJson("/api/admin/storage-areas/{$areaA->id}", ['expected_version' => $areaA->version])->assertNoContent();
});
