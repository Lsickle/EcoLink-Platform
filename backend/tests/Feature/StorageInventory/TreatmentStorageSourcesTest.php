<?php

use App\Models\StorageMovement;
use App\Models\WasteTreatmentExecution;
use App\Services\Storage\StorageInventoryService;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T013; contracts §3; US6; FR-011, Clarifications 11 y 18): crear o
// cambiar un tratamiento desde Tratamientos con un residuo almacenado pide de
// qué espacio(s) sale.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->bt = $this->s->c->branchTreatments['A'];
    $this->inA = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '150.000', null);
    $this->create = fn (array $extra = []) => $this->actingAs($this->ops)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->bt->branch_id, 'treatment_id' => $this->bt->treatment_id, 'lot_uuids' => [$this->s->lot->uuid], ...$extra,
    ]);
});

test('spec 027 FR-011 US6-1 contracts §3: sin fuentes, 422 STORAGE_SOURCES_REQUIRED con las ubicaciones del residuo', function () {
    $response = ($this->create)()->assertUnprocessable()->assertJsonPath('code', 'STORAGE_SOURCES_REQUIRED')->assertJsonPath('lot_uuid', $this->s->lot->uuid);

    expect($response->json('placements'))->toHaveCount(1)
        ->and($response->json('placements.0'))->toMatchArray(['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150.000', 'space' => ['id' => $this->s->spaceA->id, 'name' => 'A1']])
        ->and(WasteTreatmentExecution::query()->count())->toBe(0);
});

test('spec 027 FR-011 US6-1: con las fuentes, el espacio se vacía y lo demás sale de Por ubicar', function () {
    $response = ($this->create)(['storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150']]])->assertCreated();

    expect($this->inA->fresh()->quantity_kg)->toBe('0.000')
        ->and(StorageMovement::query()->where('type', 'TREATMENT')->sole()->waste_treatment_execution_id)->toBe(WasteTreatmentExecution::query()->where('uuid', $response->json('data.uuid'))->value('id'))
        ->and($response->json('storage_returns'))->toBe([]);
});

test('spec 027 Clarification 18: lo que no sale de un espacio debe estar por ubicar', function () {
    // El residuo entra con todo su saldo (1.500); solo 1.350 están fuera del almacenamiento.
    // Con fuentes de otro residuo o ninguna: el residuo almacenado sin fuentes propias sigue pidiéndolas (pedido de la web).
    ($this->create)(['storage_sources' => []])->assertUnprocessable()->assertJsonPath('code', 'STORAGE_SOURCES_REQUIRED')->assertJsonPath('lots.0.lot_uuid', $this->s->lot->uuid);
});

test('spec 027 FR-011 US6-3: la suma de las fuentes no supera lo que crece el residuo; una ubicación ajena se rechaza', function () {
    // 100 de 150 almacenados: los 1.400 restantes no caben en lo que está por ubicar (1.350).
    ($this->create)(['storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '100']]])->assertUnprocessable()->assertJsonPath('code', 'UNPLACED_EXCEEDED');

    $inB = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '100.000', null);
    $created = ($this->create)(['storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150'], ['placement_uuid' => $inB->uuid, 'quantity_kg' => '100']]])->assertCreated();
    $execution = WasteTreatmentExecution::query()->where('uuid', $created->json('data.uuid'))->sole();
    $inputKg = $created->json('data.inputs.0.quantity_kg');

    $this->actingAs($this->ops)->putJson("/api/admin/treatment-executions/{$execution->uuid}", [
        'expected_version' => $execution->version,
        'inputs' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => $inputKg]],
        'storage_sources' => [['placement_uuid' => $inB->uuid, 'quantity_kg' => '1']],
    ])->assertUnprocessable()->assertJsonPath('code', 'STORAGE_SOURCES_EXCEEDED');

    $this->actingAs($this->ops)->putJson("/api/admin/treatment-executions/{$execution->uuid}", [
        'expected_version' => $execution->version,
        'storage_sources' => [['placement_uuid' => '00000000-0000-4000-8000-000000000027', 'quantity_kg' => '1']],
    ])->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_PLACEMENT');
});

test('spec 027 US6-2: un residuo sin cantidad almacenada no cambia el flujo de Tratamientos', function () {
    $lot = $this->s->perWaste['w1Partial'];

    $this->actingAs($this->ops)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->bt->branch_id, 'treatment_id' => $this->bt->treatment_id, 'lot_uuids' => [$lot->uuid],
    ])->assertCreated();
});

test('spec 027 contracts §3: Pendientes trae lo almacenado y en cuántos espacios', function () {
    StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '50.000', null);

    $rows = collect($this->actingAs($this->ops)->getJson('/api/admin/treatment-executions/pending?per_page=100')->assertOk()->json('data'));

    expect($rows->firstWhere('lot_uuid', $this->s->lot->uuid))->toMatchArray(['stored_kg' => '200.000', 'placements_count' => 2])
        ->and($rows->firstWhere('lot_uuid', $this->s->perWaste['w1Partial']->uuid))->toMatchArray(['stored_kg' => '0.000', 'placements_count' => 0]);
});

test('spec 027 Clarification 22: al crear desde Pendientes se elige la cantidad de cada residuo', function () {
    $created = ($this->create)([
        'quantities' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '200']],
        'storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150']],
    ])->assertCreated();

    expect($created->json('data.inputs.0.quantity_kg'))->toBe('200.000')
        ->and($this->inA->fresh()->quantity_kg)->toBe('0.000');

    // Sin `quantities`, todo el saldo (comportamiento de la 028).
    $this->bt->forceFill(['allows_mixed_waste' => true])->save();
    $lot = $this->s->perWaste['w1Partial'];
    $default = $this->actingAs($this->ops)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->bt->branch_id, 'treatment_id' => $this->bt->treatment_id, 'lot_uuids' => [$lot->uuid],
    ])->assertCreated();
    expect($default->json('data.inputs.0.quantity_kg'))->toBe($default->json('data.inputs.0.available_kg'));
});

test('spec 027 Clarification 22: cantidades de un residuo que no se agrega, repetidas, en cero o sobre el saldo se rechazan', function () {
    $sources = ['storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150']]];

    ($this->create)([...$sources, 'quantities' => [['lot_uuid' => $this->s->perWaste['w2']->uuid, 'quantity_kg' => '10']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['quantities.0.lot_uuid']);
    ($this->create)([...$sources, 'quantities' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '10'], ['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '20']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['quantities.0.lot_uuid']);
    ($this->create)([...$sources, 'quantities' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '0']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['quantities.0.quantity_kg']);
    ($this->create)([...$sources, 'quantities' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '1500.001']]])
        ->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE');

    expect(WasteTreatmentExecution::query()->count())->toBe(0);
});

test('spec 027 Clarification 24 (M2): el Técnico ambiental usa storage_sources al registrar el tratamiento', function () {
    $this->actingAs($this->s->c->gestorTechnician)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->bt->branch_id, 'treatment_id' => $this->bt->treatment_id, 'lot_uuids' => [$this->s->lot->uuid],
        'storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150']],
    ])->assertCreated();

    expect($this->inA->fresh()->quantity_kg)->toBe('0.000');
});

test('spec 027 contracts §3 (web): STORAGE_SOURCES_REQUIRED lista todos los residuos almacenados que crecen sin fuentes propias', function () {
    $this->bt->forceFill(['allows_mixed_waste' => true])->save();
    $other = $this->s->perWaste['w1Partial'];
    $inB = StorageInventoryService::place($this->ops, $other, $this->s->spaceB, '10.000', null);
    $create = fn (array $extra) => $this->actingAs($this->ops)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->bt->branch_id, 'treatment_id' => $this->bt->treatment_id, 'lot_uuids' => [$this->s->lot->uuid, $other->uuid], ...$extra,
    ]);

    $all = $create([])->assertUnprocessable()->assertJsonPath('code', 'STORAGE_SOURCES_REQUIRED');
    expect(collect($all->json('lots'))->pluck('lot_uuid')->all())->toEqualCanonicalizing([$this->s->lot->uuid, $other->uuid])
        ->and(collect($all->json('lots'))->firstWhere('lot_uuid', $other->uuid)['placements'][0]['placement_uuid'])->toBe($inB->uuid);

    $one = $create(['storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150']]])->assertUnprocessable()->assertJsonPath('code', 'STORAGE_SOURCES_REQUIRED');
    expect(collect($one->json('lots'))->pluck('lot_uuid')->all())->toBe([$other->uuid]);
});

test('spec 027 (web): GET received-lots/{uuid}/storage-placements trae las estancias con cantidad del residuo', function () {
    StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceL, '20.000', '25.000');

    $rows = $this->actingAs($this->s->c->gestorTechnician)->getJson("/api/admin/received-lots/{$this->s->lot->uuid}/storage-placements")->assertOk()->json('data');

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['placement_uuid' => $this->inA->uuid, 'space' => ['id' => $this->s->spaceA->id, 'name' => 'A1'], 'quantity_kg' => '150.000', 'quantity_l' => null])
        ->and($rows[0]['floor']['name'])->toBe('Piso 1')
        ->and($rows[1])->toMatchArray(['quantity_l' => '25.000'])
        ->and($rows[1]['area']['name'])->toBe('Tanques');

    $this->actingAs($this->s->c->gestor2Admin)->getJson("/api/admin/received-lots/{$this->s->lot->uuid}/storage-placements")->assertNotFound();
});

test('spec 027 (web): el residuo en los recursos de Tratamientos trae su tratamiento', function () {
    $created = ($this->create)(['storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '150']]])->assertCreated();

    expect($created->json('data.inputs.0.treatment'))->toBe(['id' => $this->bt->treatment_id, 'name' => $this->bt->treatment->name]);
});

test('spec 027 /code-review 2: lot_uuids con arrays anidados responde 422, no 500', function () {
    $this->actingAs($this->ops)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->bt->branch_id, 'treatment_id' => $this->bt->treatment_id,
        'lot_uuids' => [['x' => 'y'], $this->s->lot->uuid],
        'quantities' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '10']],
    ])->assertUnprocessable()->assertJsonValidationErrors(['lot_uuids.0']);
});
