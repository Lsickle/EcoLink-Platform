<?php

use App\Models\Branch;
use App\Models\StorageMovement;
use App\Models\WasteTreatmentExecution;
use App\Services\Storage\StorageInventoryService;
use App\Services\Storage\UnplacedQuantity;
use Illuminate\Support\Str;
use Tests\Support\GroupedLotScenario;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (Clarification 21): en una sede inactiva solo hay salidas. No se
// ubica ni se traslada (422 BRANCH_INACTIVE); tratar, entregar y mermar sí,
// para poder vaciarla; los regresos de un tratamiento anulado van a Por ubicar.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->bt = $this->s->c->branchTreatments['A'];
    $this->inA = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '300.000', null);
    // Tratamiento en proceso abierto antes de inactivar la sede (no se registran tratamientos nuevos en una sede inactiva, spec 025).
    $this->execution = WasteTreatmentExecution::query()->where('uuid', $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/treat", [
        'quantity_kg' => '100', 'new' => ['treatment_id' => $this->bt->treatment_id, 'started_on' => GroupedLotScenario::daysAgo(1)],
    ])->assertOk()->json('data.execution_uuid'))->sole();
    $this->s->c->plant->forceFill(['is_active' => false])->save();
});

test('spec 027 Clarification 21: en una sede inactiva no se ubica ni se traslada', function () {
    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceB, '10')
        ->assertUnprocessable()->assertJsonPath('code', 'BRANCH_INACTIVE');
    $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/transfer", ['to_space_id' => $this->s->spaceB->id, 'quantity_kg' => '10'])
        ->assertUnprocessable()->assertJsonPath('code', 'BRANCH_INACTIVE');

    expect(StorageMovement::query()->whereIn('type', ['PLACE', 'TRANSFER'])->count())->toBe(1);
});

test('spec 027 Clarification 21: en una sede inactiva sí se entrega, se merma y se trata (mapa y Tratamientos con fuentes)', function () {
    $withdraw = fn (array $body) => $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/withdraw", $body);

    $withdraw(['type' => 'SHRINKAGE', 'quantity_kg' => '5', 'reason' => 'Humedad'])->assertOk()->assertJsonPath('data.quantity_kg', '195.000');
    $withdraw(['type' => 'DELIVERY', 'quantity_kg' => '15', 'destination' => 'Gestor Externo', 'reference' => 'REM-9'])->assertOk()->assertJsonPath('data.quantity_kg', '180.000');

    $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/treat", ['quantity_kg' => '30', 'execution_uuid' => $this->execution->uuid])->assertOk();
    $this->execution->refresh();
    $this->actingAs($this->ops)->putJson("/api/admin/treatment-executions/{$this->execution->uuid}", [
        'expected_version' => $this->execution->version,
        'inputs' => [['lot_uuid' => $this->s->lot->uuid, 'quantity_kg' => '180']],
        'storage_sources' => [['placement_uuid' => $this->inA->uuid, 'quantity_kg' => '50']],
    ])->assertOk();

    expect($this->inA->fresh()->quantity_kg)->toBe('100.000');
});

test('spec 027 Clarification 21: al anular, lo que salió de una sede inactiva regresa a Por ubicar', function () {
    $response = $this->actingAs($this->ops)->postJson("/api/admin/treatment-executions/{$this->execution->uuid}/cancel", [
        'expected_version' => $this->execution->version, 'reason' => 'Error de registro',
    ])->assertOk();

    expect($response->json('storage_returns'))->toHaveCount(1)
        ->and($response->json('storage_returns.0'))->toMatchArray(['quantity_kg' => '100.000', 'to_unplaced' => true])
        ->and($this->inA->fresh()->quantity_kg)->toBe('200.000')
        ->and(UnplacedQuantity::forLots([$this->s->lot->id])[$this->s->lot->id])->toBe('1300.000');
});

test('spec 027 Clarification 23: con la sede del espacio inactiva, el tratamiento nuevo es de otra sede activa elegida', function () {
    $other = Branch::factory()->create(['organization_id' => $this->s->c->gestor->id]);
    $bt2 = $this->bt->replicate();
    $bt2->forceFill(['branch_id' => $other->id, 'uuid' => (string) Str::uuid()])->save();
    $treat = fn (array $body) => $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$this->inA->uuid}/treat", ['quantity_kg' => '20', ...$body]);

    $treat(['new' => ['treatment_id' => $this->bt->treatment_id]])->assertUnprocessable()->assertJsonValidationErrors(['new.branch_id']);
    $uuid = $treat(['new' => ['treatment_id' => $this->bt->treatment_id, 'branch_id' => $other->id, 'started_on' => GroupedLotScenario::daysAgo(1)]])->assertOk()->json('data.execution_uuid');

    expect(WasteTreatmentExecution::query()->where('uuid', $uuid)->value('branch_id'))->toBe($other->id);
    // Agregar a uno existente de la sede elegida.
    $treat(['execution_uuid' => $uuid])->assertOk();
    expect($this->inA->fresh()->quantity_kg)->toBe('160.000');
});

test('spec 027 Clarification 23 (web): el contenido y la búsqueda traen las sedes activas donde se puede tratar el residuo', function () {
    $other = Branch::factory()->create(['organization_id' => $this->s->c->gestor->id, 'name' => 'Planta Alterna']);
    $bt2 = $this->bt->replicate();
    $bt2->forceFill(['branch_id' => $other->id, 'uuid' => (string) Str::uuid()])->save();
    $expected = [['id' => $other->id, 'name' => 'Planta Alterna']];

    $item = $this->actingAs($this->ops)->getJson("/api/admin/storage-spaces/{$this->s->spaceA->id}/contents")->assertOk()->json('data.items.0');
    $found = collect($this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory/search?q=generador tres")->assertOk()->json('data'))
        ->firstWhere('lot.lot_uuid', $this->s->lot->uuid);

    // La planta del espacio está inactiva: no es elegible.
    expect($item['eligible_branches'])->toBe($expected)
        ->and($found['eligible_branches'])->toBe($expected);
});
