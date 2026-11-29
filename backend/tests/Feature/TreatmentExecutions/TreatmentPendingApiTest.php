<?php

use App\Models\ReceivedLot;
use App\Models\WasteTreatmentBalanceClosure;
use Illuminate\Support\Carbon;
use Tests\Support\TreatmentScenario;

// Spec 025 (T008; contracts §1; FR-001, FR-002, FR-017; US1): residuos de
// recepciones PLATFORM del gestor con saldo; lo EXTERNAL no aparece; filtros;
// 404 a los demás. Spec 028 (contracts §2, FR-004): una fila por lote
// recibido (`lot_uuid`), sin exigir la distribución confirmada.

beforeEach(function () {
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
});

function trt25Pending($test, $actor, array $query = [])
{
    return $test->actingAs($actor)->getJson('/api/admin/treatment-executions/pending'.($query === [] ? '' : '?'.http_build_query($query)));
}

test('spec 025 FR-001 US1-1: el gestor ve sus residuos distribuidos con su saldo completo', function () {
    $response = trt25Pending($this, $this->c->gestorOperations)->assertOk();

    $ids = collect($response->json('data'))->pluck('lot_uuid')->sort()->values()->all();
    $expected = collect(['w1Partial', 'w2', 'w1Remainder', 'chain', 'twoGestorsA'])->map(fn ($key) => $this->t->lots[$key]->uuid)->sort()->values()->all();

    expect($ids)->toBe($expected);

    $row = collect($response->json('data'))->firstWhere('lot_uuid', $this->t->lots['w1Partial']->uuid);

    expect($row['generator'])->toBe(['id' => $this->c->generator->id, 'name' => $this->c->generator->legal_name])
        ->and($row['service_request']['id'])->toBe($this->c->direct['request']->id)
        ->and($row['service_request']['code'])->toBe($this->c->direct['request']->request_code)
        ->and($row['waste']['id'])->toBe($this->c->direct['wastes'][1]->id)
        ->and($row['treatment'])->toBe(['id' => $this->c->treatmentA->id, 'name' => $this->c->treatmentA->name])
        ->and($row['branch'])->toBe(['id' => $this->c->plant->id, 'name' => $this->c->plant->name])
        ->and($row['received_at'])->toBe($this->c->direct['partial']->weighed_at->toIso8601ZuluString())
        ->and($row['kind'])->toBe('PER_WASTE')
        ->and($row['distribution'])->toBe('CONFIRMED')
        ->and($row['distributed_kg'])->toBe('60.000')
        ->and($row['cap_kg'])->toBe('60.000')
        ->and($row['treated_kg'])->toBe('0.000')
        ->and($row['in_progress_kg'])->toBe('0.000')
        ->and($row['closed_kg'])->toBe('0.000')
        ->and($row['balance_kg'])->toBe('60.000');

    expect($response->json('meta.total'))->toBe(5)
        ->and($response->json('meta.current_page'))->toBe(1)
        ->and($response->json('meta.permissions'))->toBe(['manage' => true, 'close_balance' => true])
        ->and(collect($response->json('meta.filters.branches'))->pluck('id')->all())->toContain($this->c->plant->id)
        ->and(collect($response->json('meta.filters.treatments'))->pluck('id')->sort()->values()->all())->toBe(collect([$this->c->treatmentA->id, $this->c->treatmentB->id])->sort()->values()->all())
        ->and(collect($response->json('meta.filters.generators'))->pluck('id')->sort()->values()->all())->toBe(collect([$this->c->generator->id, $this->c->generator2->id])->sort()->values()->all());
});

test('spec 025 FR-001 US1-2: con saldo cero o cerrado ya no aparece; en proceso se ve comprometido', function () {
    $this->t->treat('B', [$this->t->lots['w2']->id => '30.000'], now()->subDay()->toDateString(), now()->toDateString());
    // Decisión 3 (2026-11-27): el cierre exige antes un tratamiento finalizado.
    $this->t->treat('A', [$this->t->lots['chain']->id => '10.000'], now()->subDay()->toDateString(), now()->toDateString());
    WasteTreatmentBalanceClosure::factory()->create([
        'received_lot_id' => $this->t->lots['chain']->id, 'organization_id' => $this->c->gestor->id,
        'quantity_kg' => '40.000', 'closed_by' => $this->c->gestorOperations->id,
    ]);
    $this->t->treat('A', [$this->t->lots['w1Partial']->id => '20.000'], now()->subDay()->toDateString(), now()->toDateString());

    $rows = collect(trt25Pending($this, $this->c->gestorAdmin)->assertOk()->json('data'))->keyBy('lot_uuid');

    expect($rows->has($this->t->lots['w2']->uuid))->toBeFalse()
        ->and($rows->has($this->t->lots['chain']->uuid))->toBeFalse()
        ->and($rows[$this->t->lots['w1Partial']->uuid]['treated_kg'])->toBe('20.000')
        ->and($rows[$this->t->lots['w1Partial']->uuid]['balance_kg'])->toBe('40.000');
});

test('spec 025 FR-002: filtros por sede, tratamiento, generador y fechas de recepción', function () {
    $lots = $this->t->lots;
    $ids = fn (array $query) => collect(trt25Pending($this, $this->c->gestorTechnician, $query)->assertOk()->json('data'))->pluck('lot_uuid')->sort()->values()->all();
    $sorted = fn (array $keys) => collect($keys)->map(fn ($key) => $lots[$key]->uuid)->sort()->values()->all();

    expect($ids(['treatment_id' => $this->c->treatmentB->id]))->toBe($sorted(['w2']))
        ->and($ids(['generator_organization_id' => $this->c->generator2->id]))->toBe($sorted(['chain']))
        ->and($ids(['branch_id' => $this->c->plant->id]))->toHaveCount(5)
        ->and($ids(['branch_id' => $this->c->plant2->id]))->toBe([]);

    $threeDaysAgo = Carbon::now('America/Bogota')->subDays(3)->toDateString();
    expect($ids(['received_from' => $threeDaysAgo, 'received_to' => $threeDaysAgo]))->toBe($sorted(['w1Partial', 'w2']));

    trt25Pending($this, $this->c->gestorTechnician, ['received_from' => 'ayer'])->assertUnprocessable()->assertJsonValidationErrors('received_from');
});

test('spec 025 US1-4: los residuos de una recepción EXTERNAL no aparecen (ni al gestor externo)', function () {
    $external = $this->c->externalCase();
    $externalAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->c->externalGestor->id);

    // Spec 028 (R1): una recepción EXTERNAL no tiene lotes.
    expect(ReceivedLot::query()->whereIn('unload_reception_group_id', $external['reception']->groups()->pluck('id'))->exists())->toBeFalse()
        ->and(trt25Pending($this, $this->c->gestorAdmin)->json('meta.total'))->toBe(5);
    trt25Pending($this, $externalAdmin)->assertOk()->assertJsonPath('meta.total', 0);
});

// Spec 028 (FR-004, reemplaza el FR-001 de la 025): sin distribución confirmada, el residuo ya aparece.
test('spec 028 FR-004: con la distribución en borrador el residuo aparece, sin distribución confirmada', function () {
    $draft = $this->c->directCase(confirm: false);
    $lot = ReceivedLot::query()->where('unload_reception_group_item_id', $draft['partial']->groups()->firstOrFail()->items()->value('id'))->sole();

    $row = collect(trt25Pending($this, $this->c->gestorAdmin)->json('data'))->firstWhere('lot_uuid', $lot->uuid);

    expect($row['distribution'])->toBe('PENDING')
        ->and($row['distributed_kg'])->toBeNull();
});

// Decisión 1 (2026-11-27): el staff ya no recibe 404; consulta en solo lectura (TreatmentDecisionsTest).
test('spec 025 FR-017 US1-3: otros gestores ven solo lo suyo; generador, Subgestor y ajena reciben 404', function () {
    expect(collect(trt25Pending($this, $this->c->gestor2Admin)->assertOk()->json('data'))->pluck('lot_uuid')->all())
        ->toBe([$this->t->lots['gestor2']->uuid]);

    foreach (['generatorAdmin', 'generatorOperations', 'subgestorAdmin', 'strangerAdmin'] as $actor) {
        trt25Pending($this, $this->c->{$actor})->assertNotFound();
    }
});

test('spec 025 FR-017: sin treatments.executions.read, 403', function () {
    trt25Pending($this, $this->c->gestorLogistics)->assertForbidden();
});
