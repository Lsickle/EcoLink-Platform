<?php

use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use Illuminate\Support\Carbon;
use Tests\Support\TreatmentScenario;

// Spec 025 (T017; contracts §2 y §12; FR-015, FR-016; US4): lista de
// tratamientos del gestor con filtros, y estado de tratamiento por residuo en
// la solicitud para el generador y el Subgestor, sin evidencias ni
// observaciones.

beforeEach(function () {
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    // Spec 028 (research R3): los tratamientos son sobre lotes recibidos.
    $this->l = $this->t->lots;
    $this->day = fn (int $days) => Carbon::now('America/Bogota')->subDays($days)->toDateString();
});

function trt25List($test, $actor, array $query = [])
{
    return $test->actingAs($actor)->getJson('/api/admin/treatment-executions'.($query === [] ? '' : '?'.http_build_query($query)));
}

test('spec 025 FR-015 US4-1: lista con estado, sede, tratamiento, fechas y cantidad total, con filtros', function () {
    $finalized = $this->t->treat('A', [$this->l['w1Partial']->id => '60.000', $this->l['w1Remainder']->id => '40.000'], ($this->day)(3), ($this->day)(1));
    $inProgress = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['B'], $this->c->gestorOperations)->create(['started_on' => ($this->day)(0)]);
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $inProgress->id, 'received_lot_id' => $this->l['w2']->id, 'quantity_kg' => '12.000']);
    $this->t->treat('gestor2A', [$this->l['gestor2']->id => '15.000'], ($this->day)(1), ($this->day)(0));

    $response = trt25List($this, $this->c->gestorOperations)->assertOk();

    expect($response->json('meta.total'))->toBe(2)
        ->and($response->json('meta.permissions'))->toBe(['manage' => true, 'close_balance' => true])
        ->and($response->json('meta.filters'))->toHaveKeys(['branches', 'treatments', 'generators']);

    $row = collect($response->json('data'))->firstWhere('uuid', $finalized->uuid);
    expect($row)->toMatchArray([
        'code' => $finalized->code,
        'status' => ['code' => 'FINALIZED', 'name' => 'Finalizado'],
        'branch' => ['id' => $this->c->plant->id, 'name' => $this->c->plant->name],
        'treatment' => ['id' => $this->c->treatmentA->id, 'name' => $this->c->treatmentA->name],
        'started_on' => ($this->day)(3),
        'finished_on' => ($this->day)(1),
        'total_kg' => '100.000',
        'inputs_count' => 2,
    ]);

    $uuids = fn (array $query) => collect(trt25List($this, $this->c->gestorOperations, $query)->assertOk()->json('data'))->pluck('uuid')->all();

    expect($uuids(['status' => 'IN_PROGRESS']))->toBe([$inProgress->uuid])
        ->and($uuids(['treatment_id' => $this->c->treatmentA->id]))->toBe([$finalized->uuid])
        ->and($uuids(['branch_id' => $this->c->plant2->id]))->toBe([])
        ->and($uuids(['to' => ($this->day)(2)]))->toBe([$finalized->uuid])
        ->and($uuids(['from' => ($this->day)(0)]))->toBe([$inProgress->uuid]);

    trt25List($this, $this->c->gestorOperations, ['status' => 'OTRO'])->assertUnprocessable()->assertJsonValidationErrors('status');
});

// Decisión 1 (2026-11-27): el staff ve la lista en solo lectura (TreatmentDecisionsTest).
test('spec 025 FR-017: la lista responde 404 a quien no es gestor y 403 sin permiso', function () {
    foreach (['generatorAdmin', 'subgestorAdmin', 'strangerAdmin'] as $actor) {
        trt25List($this, $this->c->{$actor})->assertNotFound();
    }

    trt25List($this, $this->c->gestorLogistics)->assertForbidden();
});

test('spec 025 FR-016 US4-3: el generador ve por residuo pendiente, en proceso o tratado, con fechas, sin observaciones ni evidencias', function () {
    $finalized = $this->t->treat('A', [$this->l['w1Partial']->id => '60.000', $this->l['w1Remainder']->id => '40.000'], ($this->day)(3), ($this->day)(1));
    $inProgress = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['B'], $this->c->gestorOperations)->create([
        'started_on' => ($this->day)(0), 'observations' => 'Nota interna del gestor',
    ]);
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $inProgress->id, 'received_lot_id' => $this->l['w2']->id, 'quantity_kg' => '12.000']);

    $response = $this->actingAs($this->c->generatorAdmin)->getJson("/api/admin/service-requests/{$this->c->direct['request']->id}")->assertOk();
    $items = collect($response->json('service_request.items'))->keyBy('id');

    expect($items[$this->c->direct['items'][1]->id])->toMatchArray(['treatment_status' => 'TREATED', 'treated_from' => ($this->day)(3), 'treated_until' => ($this->day)(1)])
        ->and($items[$this->c->direct['items'][2]->id])->toMatchArray(['treatment_status' => 'IN_PROGRESS', 'treated_from' => null, 'treated_until' => null])
        ->and($items[$this->c->direct['withdrawn']->id]['treatment_status'])->toBeNull()
        ->and($response->getContent())->not->toContain('Nota interna del gestor')
        ->and($response->getContent())->not->toContain('evidences')
        ->and($response->getContent())->not->toContain($finalized->code);
});

test('spec 025 FR-016: el Subgestor ve el estado en la solicitud de su cadena; sin tratar, PENDING', function () {
    $response = $this->actingAs($this->c->subgestorAdmin)->getJson("/api/admin/service-requests/{$this->c->chain['request']->id}")->assertOk();

    expect(collect($response->json('service_request.items'))->firstWhere('id', $this->c->chain['items'][1]->id))
        ->toMatchArray(['treatment_status' => 'PENDING', 'treated_from' => null, 'treated_until' => null]);
});
