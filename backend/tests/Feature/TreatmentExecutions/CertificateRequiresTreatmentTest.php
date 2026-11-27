<?php

use App\Models\Certificate;
use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 025 (T014; contracts §10 y §11; FR-011 a FR-014; US3; RN-128,
// RN-TRT-039): emitir exige todos los residuos tratados; fechas y método
// salen de los tratamientos finalizados; los emitidos no cambian; las fechas
// y el método ya no se editan a mano; una distribución con tratamientos no se
// anula.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    $this->l = $this->t->lines;
    $this->certificate = app(CertificateReadiness::class)->evaluate($this->c->direct['request']->id, $this->c->gestor->id)['certificate'];
    $this->bogota = fn (int $days) => Carbon::now('America/Bogota')->subDays($days)->toDateString();
});

function trt25Issue($test, $actor, Certificate $certificate)
{
    return $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/issue", [
        'expected_version' => $certificate->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

test('spec 025 FR-011 US3-1: con residuos sin tratar, emitir → 422 TREATMENT_PENDING con la lista y el saldo', function () {
    $this->t->treat('A', [$this->l['w1Partial']->id => '60.000'], ($this->bogota)(3), ($this->bogota)(1));

    $response = trt25Issue($this, $this->c->gestorTechnician, $this->certificate)->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_PENDING');

    // /code-review 3: cada pendiente trae además `item_id`.
    $itemIds = $this->certificate->items()->pluck('id', 'waste_id');
    expect(collect($response->json('pending'))->pluck('item_id', 'waste.id')->all())->toEqual($itemIds->all());
    expect(collect($response->json('pending'))->map(fn ($row) => collect($row)->except('item_id')->all())->sortBy('waste.id')->values()->all())->toBe(collect([
        ['waste' => ['id' => $this->c->direct['wastes'][1]->id, 'name' => $this->c->direct['wastes'][1]->name], 'generator' => ['id' => $this->c->generator->id, 'name' => $this->c->generator->legal_name], 'balance_kg' => '40.000'],
        ['waste' => ['id' => $this->c->direct['wastes'][2]->id, 'name' => $this->c->direct['wastes'][2]->name], 'generator' => ['id' => $this->c->generator->id, 'name' => $this->c->generator->legal_name], 'balance_kg' => '30.000'],
    ])->sortBy('waste.id')->values()->all());

    expect($this->certificate->fresh()->isDraft())->toBeTrue();
});

test('spec 025 FR-011: un tratamiento en proceso no cuenta como tratado', function () {
    $chain = app(CertificateReadiness::class)->evaluate($this->c->chain['request']->id, $this->c->gestor->id)['certificate'];
    $inProgress = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['A'], $this->c->gestorOperations)->create();
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $inProgress->id, 'weight_distribution_line_id' => $this->l['chain']->id, 'quantity_kg' => '50.000']);

    trt25Issue($this, $this->c->gestorAdmin, $chain)->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_PENDING')->assertJsonPath('pending.0.balance_kg', '50.000');
});

test('spec 025 FR-012 US3-2 US3-4: emite con fechas mín/máx y métodos unidos sin repetir', function () {
    // W1: 60 + 40 en dos tratamientos con métodos distintos; W2: dos tratamientos con el mismo método.
    $this->t->treat('A', [$this->l['w1Partial']->id => '60.000'], ($this->bogota)(3), ($this->bogota)(2), 'Incineración');
    $this->t->treat('A', [$this->l['w1Remainder']->id => '40.000'], ($this->bogota)(2), ($this->bogota)(0), 'Coprocesamiento');
    $this->t->treat('B', [$this->l['w2']->id => '10.000'], ($this->bogota)(3), ($this->bogota)(1), 'Celda de seguridad');
    $this->t->treat('B', [$this->l['w2']->id => '20.000'], ($this->bogota)(2), ($this->bogota)(1), 'Celda de seguridad');

    $detail = $this->actingAs($this->c->gestorAdmin)->getJson("/api/admin/certificates/{$this->certificate->uuid}")->assertOk();
    $summary = collect($detail->json('data.items'))->keyBy('waste.id')->map(fn ($item) => $item['treatment_summary']);
    $w1 = $this->c->direct['wastes'][1]->id;
    $w2 = $this->c->direct['wastes'][2]->id;

    expect($summary[$w1]['treated_from'])->toBe(($this->bogota)(3))
        ->and($summary[$w1]['treated_until'])->toBe(($this->bogota)(0))
        ->and($summary[$w1]['methods'])->toBe(['Incineración', 'Coprocesamiento'])
        ->and($summary[$w1]['executions'])->toHaveCount(2)
        ->and($summary[$w1]['executions'][0])->toHaveKeys(['uuid', 'code'])
        ->and($summary[$w2]['methods'])->toBe(['Celda de seguridad']);

    $response = trt25Issue($this, $this->c->gestorTechnician, $this->certificate)->assertOk();
    $items = collect($response->json('data.items'))->keyBy('waste.id');

    expect($items[$w1]['treated_from'])->toBe(($this->bogota)(3))
        ->and($items[$w1]['treated_until'])->toBe(($this->bogota)(0))
        ->and($items[$w1]['disposal_method'])->toBe('Incineración · Coprocesamiento')
        ->and($items[$w2]['treated_from'])->toBe(($this->bogota)(3))
        ->and($items[$w2]['treated_until'])->toBe(($this->bogota)(1))
        ->and($items[$w2]['disposal_method'])->toBe('Celda de seguridad');
});

test('spec 025 FR-010 FR-011: el saldo cerrado cuenta como tratado', function () {
    $this->t->treat('A', [$this->l['w1Partial']->id => '55.000', $this->l['w1Remainder']->id => '40.000'], ($this->bogota)(2), ($this->bogota)(1));
    WasteTreatmentBalanceClosure::factory()->create([
        'weight_distribution_line_id' => $this->l['w1Partial']->id, 'organization_id' => $this->c->gestor->id, 'quantity_kg' => '5.000', 'closed_by' => $this->c->gestorOperations->id,
    ]);
    $this->t->treat('B', [$this->l['w2']->id => '30.000'], ($this->bogota)(2), ($this->bogota)(1));

    trt25Issue($this, $this->c->gestorTechnician, $this->certificate)->assertOk()->assertJsonPath('data.status.code', 'ISSUED');
});

test('spec 025 FR-016 contracts §10: el generador ve el resumen sin los tratamientos (executions vacío)', function () {
    TreatmentScenario::treatCertificate($this->certificate, 'Incineración');
    trt25Issue($this, $this->c->gestorTechnician, $this->certificate)->assertOk();

    $item = $this->actingAs($this->c->generatorAdmin)->getJson("/api/admin/certificates/{$this->certificate->uuid}")->assertOk()->json('data.items.0');

    expect($item['treatment_summary']['executions'])->toBe([])
        ->and($item['treatment_summary']['methods'])->toBe(['Incineración'])
        ->and($item['treatment_summary']['treated_from'])->not->toBeNull();
});

test('spec 025 FR-012: en el borrador ya no se editan fechas ni método a mano', function () {
    $item = $this->certificate->items()->first();

    $this->actingAs($this->c->gestorAdmin)->putJson("/api/admin/certificates/{$this->certificate->uuid}", [
        'expected_version' => $this->certificate->version,
        'items' => [['id' => $item->id, 'treated_from' => ($this->bogota)(1), 'treated_until' => ($this->bogota)(0)]],
    ])->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_DATA_DERIVED');

    $this->actingAs($this->c->gestorAdmin)->putJson("/api/admin/certificates/{$this->certificate->uuid}", [
        'expected_version' => $this->certificate->version,
        'items' => [['id' => $item->id, 'disposal_method' => 'Otro']],
    ])->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_DATA_DERIVED');

    expect($item->fresh()->treated_from)->toBeNull();
});

test('spec 025 FR-014 US3-3: un certificado emitido no cambia con los tratamientos posteriores', function () {
    $issued = $this->c->certificate($this->c->chain, ['issued', 'available']);
    $before = $issued->items()->get()->toArray();

    $this->t->treat('A', [$this->l['chain']->id => '50.000'], ($this->bogota)(1), ($this->bogota)(0), 'Nuevo método');

    expect($issued->items()->get()->toArray())->toBe($before);
});

test('spec 025 FR-013 contracts §11: no se anula una distribución con tratamientos (en proceso, finalizado o saldo cerrado)', function () {
    Queue::fake();
    $distribution = $this->c->chain['distribution'];
    $annul = fn () => $this->actingAs($this->c->subgestorOperations)->postJson("/api/admin/weight-distributions/{$distribution->uuid}/annul", [
        'expected_version' => $distribution->fresh()->version,
        'reason' => 'Error de reparto.',
    ]);

    $this->actingAs($this->c->subgestorOperations)->getJson("/api/admin/weight-distributions/{$distribution->uuid}")->assertJsonPath('data.permissions.annul', true);

    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['A'], $this->c->gestorOperations)->create();
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $execution->id, 'weight_distribution_line_id' => $this->l['chain']->id, 'quantity_kg' => '10.000']);

    $annul()->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_EXISTS');
    $this->actingAs($this->c->subgestorOperations)->getJson("/api/admin/weight-distributions/{$distribution->uuid}")->assertJsonPath('data.permissions.annul', false);

    expect($distribution->fresh()->annulled_at)->toBeNull();
});
