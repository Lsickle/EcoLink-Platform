<?php

use App\Models\Branch;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Services\Storage\StorageInventoryService;
use App\Services\Storage\UnplacedQuantity;
use Tests\Support\GroupedLotScenario;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T012; contracts §2 "treat" y §3; US5; FR-010, FR-012a,
// Clarifications 10, 15 y 19): tratar desde el mapa y regresos automáticos.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->bt = $this->s->c->branchTreatments['A'];
    $this->bt->forceFill(['allows_mixed_waste' => false])->save();
    $this->inA = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '300.000', null);
    $this->treat = fn (StoragePlacement $placement, array $body) => $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$placement->uuid}/treat", $body);
    $this->newBody = fn (string $kg) => ['quantity_kg' => $kg, 'new' => ['treatment_id' => $this->bt->treatment_id, 'started_on' => GroupedLotScenario::daysAgo(1)]];
    $this->input = fn (string $uuid) => WasteTreatmentExecutionInput::query()
        ->where('waste_treatment_execution_id', WasteTreatmentExecution::query()->where('uuid', $uuid)->value('id'))->where('received_lot_id', $this->s->lot->id)->value('quantity_kg');
});

test('spec 027 FR-010 US5-1: arrastrar a Tratar crea el tratamiento con el residuo y la cantidad, sin distribución, y el espacio baja', function () {
    $uuid = ($this->treat)($this->inA, ($this->newBody)('200'))->assertOk()->json('data.execution_uuid');

    $execution = WasteTreatmentExecution::query()->where('uuid', $uuid)->sole();
    expect(($this->input)($uuid))->toBe('200.000')
        ->and($execution->branch_id)->toBe($this->s->c->plant->id)
        ->and($this->inA->fresh()->quantity_kg)->toBe('100.000')
        ->and(StorageMovement::query()->where('type', 'TREATMENT')->sole()->waste_treatment_execution_id)->toBe($execution->id)
        // Lo que sale del espacio no es tratado directo.
        ->and(UnplacedQuantity::forLots([$this->s->lot->id])[$this->s->lot->id])->toBe('1200.000');
});

test('spec 027 FR-010 US5-2: agregar a uno sin finalizar de la misma sede suma lo que salió del espacio', function () {
    $uuid = ($this->treat)($this->inA, ($this->newBody)('100'))->assertOk()->json('data.execution_uuid');

    ($this->treat)($this->inA, ['quantity_kg' => '50', 'execution_uuid' => $uuid])->assertOk()->assertJsonPath('data.execution_uuid', $uuid);

    expect(($this->input)($uuid))->toBe('150.000')
        ->and($this->inA->fresh()->quantity_kg)->toBe('150.000');
});

test('spec 027 US5-3: más que lo almacenado o que lo que el grupo admite se rechaza indicando el máximo', function () {
    ($this->treat)($this->inA, ($this->newBody)('300.001'))->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_STORED')->assertJsonPath('stored_kg', '300.000');

    $inB = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '1000.000', null);
    $this->s->g->conciliate('1200.000');
    $uuid = ($this->treat)($inB, ($this->newBody)('1000'))->assertOk()->json('data.execution_uuid');

    ($this->treat)($this->inA, ['quantity_kg' => '250', 'execution_uuid' => $uuid])->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE')->assertJsonPath('available_kg', '1200.000');
    expect($this->inA->fresh()->quantity_kg)->toBe('300.000');
});

test('spec 027 US5-4: la mezcla sigue la regla de Tratamientos (un agrupado cuenta como un residuo)', function () {
    $inB = StorageInventoryService::place($this->ops, $this->s->perWaste['w1Partial'], $this->s->spaceB, '10.000', null);
    $uuid = ($this->treat)($this->inA, ($this->newBody)('100'))->assertOk()->json('data.execution_uuid');

    ($this->treat)($inB, ['quantity_kg' => '10', 'execution_uuid' => $uuid])->assertUnprocessable()->assertJsonPath('code', 'MIXING_NOT_ALLOWED');
    expect($inB->fresh()->quantity_kg)->toBe('10.000');
});

test('spec 027 Clarification 19: el tratamiento es de la sede del espacio; finalizado no admite más; sin permiso de tratamientos, 403', function () {
    $other = Branch::factory()->create(['organization_id' => $this->s->c->gestor->id]);
    ($this->treat)($this->inA, [...($this->newBody)('10'), 'new' => ['treatment_id' => $this->bt->treatment_id, 'branch_id' => $other->id]])
        ->assertUnprocessable()->assertJsonPath('code', 'WRONG_BRANCH');

    $finalized = $this->s->g->treat('50.000', GroupedLotScenario::daysAgo(2), GroupedLotScenario::daysAgo(1));
    ($this->treat)($this->inA, ['quantity_kg' => '10', 'execution_uuid' => $finalized->uuid])->assertUnprocessable()->assertJsonPath('code', 'NOT_EDITABLE');
    ($this->treat)($this->inA, ['quantity_kg' => '10', 'execution_uuid' => '00000000-0000-4000-8000-000000000000'])->assertNotFound();

    $this->actingAs($this->s->c->gestorTechnician)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/treat", ($this->newBody)('10'))->assertForbidden();
    expect($this->inA->fresh()->quantity_kg)->toBe('300.000');
});

test('spec 027 FR-012a US5 Clarification 15: al anular, regresa a cada espacio de donde salió; lo que no cabe, a Por ubicar', function () {
    $inB = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '300.000', null);
    $uuid = ($this->treat)($this->inA, ($this->newBody)('200'))->assertOk()->json('data.execution_uuid');
    ($this->treat)($inB, ['quantity_kg' => '100', 'execution_uuid' => $uuid])->assertOk();
    // B se llena mientras tanto: los 100 ya no caben.
    StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '750.000', null);
    $execution = WasteTreatmentExecution::query()->where('uuid', $uuid)->sole();

    $response = $this->actingAs($this->ops)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => $execution->version, 'reason' => 'Error de registro'])->assertOk();

    expect(collect($response->json('storage_returns'))->map(fn ($row) => [$row['space']['id'], $row['quantity_kg'], $row['to_unplaced']])->all())
        ->toEqualCanonicalizing([[$this->s->spaceA->id, '200.000', false], [$this->s->spaceB->id, '100.000', true]])
        ->and($this->inA->fresh()->quantity_kg)->toBe('300.000')
        ->and($inB->fresh()->quantity_kg)->toBe('950.000')
        // 1.500 − 1.350 ubicados + 100 que regresaron a Por ubicar.
        ->and(UnplacedQuantity::forLots([$this->s->lot->id])[$this->s->lot->id])->toBe('250.000')
        ->and(StorageMovement::query()->where('type', 'RETURN')->whereNull('to_location_id')->sole()->from_location_id)->toBe($this->s->spaceB->id);
});

test('spec 027 FR-012a R5: bajar la cantidad regresa al espacio; quitar el residuo regresa todo lo que salió', function () {
    $uuid = ($this->treat)($this->inA, ($this->newBody)('200'))->assertOk()->json('data.execution_uuid');
    $execution = WasteTreatmentExecution::query()->where('uuid', $uuid)->sole();

    $response = $this->actingAs($this->ops)->putJson("/api/admin/treatment-executions/{$uuid}", [
        'expected_version' => $execution->version, 'inputs' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '150']],
    ])->assertOk();
    expect($response->json('storage_returns'))->toHaveCount(1)
        ->and($response->json('storage_returns.0'))->toMatchArray(['quantity_kg' => '50.000', 'to_unplaced' => false])
        ->and($this->inA->fresh()->quantity_kg)->toBe('150.000');

    $this->bt->forceFill(['allows_mixed_waste' => true])->save();
    $execution->refresh();
    $this->actingAs($this->ops)->putJson("/api/admin/treatment-executions/{$uuid}", [
        'expected_version' => $execution->version, 'add_lot_uuids' => [$this->s->perWaste['w1Partial']->uuid],
    ])->assertOk();
    $execution->refresh();
    $this->actingAs($this->ops)->putJson("/api/admin/treatment-executions/{$uuid}", [
        'expected_version' => $execution->version, 'remove_lot_uuids' => [$this->s->lot->uuid],
    ])->assertOk()->assertJsonPath('storage_returns.0.quantity_kg', '150.000');

    expect($this->inA->fresh()->quantity_kg)->toBe('300.000')
        ->and(UnplacedQuantity::forLots([$this->s->lot->id])[$this->s->lot->id])->toBe('1200.000');
});
