<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\TreatmentScenario;

// Spec 025, decisiones del usuario del 2026-11-27 sobre las dudas del
// backend: (1) el staff de EcoLink consulta en solo lectura; (2) el
// tratamiento se registra en cualquier sede del gestor con el tratamiento
// habilitado y vigente (FR-003 ajustado); (3) cerrar saldo exige al menos un
// tratamiento finalizado con cantidad (FR-010, NO_TREATMENT_YET).

beforeEach(function () {
    Storage::fake(config('filesystems.default'));
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    // Spec 028 (research R3): tratamientos sobre lotes recibidos (`lot_uuid`).
    $this->l = $this->t->lots;
    $this->yesterday = Carbon::now('America/Bogota')->subDay()->toDateString();
    $this->today = Carbon::now('America/Bogota')->toDateString();
});

// --- (1) Staff en solo lectura ----------------------------------------------

test('spec 025 FR-017 decisión 1: el staff ve pendientes y lista de todos los gestores y filtra por gestor', function () {
    $this->t->treat('gestor2A', [$this->l['gestor2']->id => '15.000'], $this->yesterday, $this->today);
    $this->t->treat('A', [$this->l['twoGestorsA']->id => '25.000'], $this->yesterday, $this->today);

    $pending = $this->actingAs($this->c->staff)->getJson('/api/admin/treatment-executions/pending')->assertOk();
    expect(collect($pending->json('data'))->pluck('lot_uuid'))->toContain($this->l['w1Partial']->uuid)
        ->and($pending->json('meta.permissions'))->toBe(['manage' => false, 'close_balance' => false])
        ->and(collect($pending->json('meta.filters.gestors'))->pluck('id')->all())->toContain($this->c->gestor->id, $this->c->gestor2->id);

    $onlyGestor2 = $this->actingAs($this->c->staff)->getJson('/api/admin/treatment-executions?gestor_organization_id='.$this->c->gestor2->id)->assertOk();
    expect(collect($onlyGestor2->json('data'))->pluck('code')->all())->toHaveCount(1)
        ->and($this->actingAs($this->c->staff)->getJson('/api/admin/treatment-executions')->json('meta.total'))->toBe(2);

    expect(collect($this->actingAs($this->c->staff)->getJson('/api/admin/treatment-executions/pending?gestor_organization_id='.$this->c->gestor2->id)->json('data'))->pluck('lot_uuid')->all())->toBe([]);
});

test('spec 025 FR-017 decisión 1: el staff ve el detalle y descarga evidencias, pero no registra, edita, finaliza, anula ni cierra saldo', function () {
    $uuid = $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentB->id, 'lot_uuids' => [$this->l['w2']->uuid], 'started_on' => $this->yesterday,
    ])->assertCreated()->json('data.uuid');
    $evidence = $this->actingAs($this->c->gestorOperations)->post("/api/admin/treatment-executions/{$uuid}/evidences", [
        'file' => UploadedFile::fake()->create('acta.pdf', 20, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.evidences.0.uuid');

    $this->actingAs($this->c->staff)->getJson("/api/admin/treatment-executions/{$uuid}")->assertOk()
        ->assertJsonPath('data.permissions', ['manage' => false, 'finalize' => false, 'cancel' => false]);
    $this->actingAs($this->c->staff)->get("/api/admin/treatment-executions/{$uuid}/evidences/{$evidence}")->assertOk();

    $this->actingAs($this->c->staff)->putJson("/api/admin/treatment-executions/{$uuid}", ['expected_version' => 1, 'observations' => 'x'])->assertForbidden();
    $this->actingAs($this->c->staff)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", ['expected_version' => 1, 'finished_on' => $this->today])->assertForbidden();
    $this->actingAs($this->c->staff)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => 1, 'reason' => 'x'])->assertForbidden();
    $this->actingAs($this->c->staff)->deleteJson("/api/admin/treatment-executions/{$uuid}/evidences/{$evidence}")->assertForbidden();
    $this->actingAs($this->c->staff)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant->id, 'treatment_id' => $this->c->treatmentA->id, 'lot_uuids' => [$this->l['w1Partial']->uuid],
    ])->assertNotFound();
    $this->actingAs($this->c->staff)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $this->l['w1Partial']->uuid, 'justification' => 'x'])->assertNotFound();

    expect(WasteTreatmentExecution::query()->where('uuid', $uuid)->value('version'))->toBe(1);
});

test('spec 025 contracts §10 decisión 1: el staff ve los tratamientos en treatment_summary del certificado', function () {
    Notification::fake();
    $certificate = app(CertificateReadiness::class)->evaluate($this->c->chain['request']->id, $this->c->gestor->id)['certificate'];
    $this->t->treat('A', [$this->l['chain']->id => '50.000'], $this->yesterday, $this->today);

    $item = $this->actingAs($this->c->staff)->getJson("/api/admin/certificates/{$certificate->uuid}")->assertOk()->json('data.items.0');

    expect($item['treatment_summary']['executions'])->toHaveCount(1);
});

// --- (2) Sede elegible --------------------------------------------------------

test('spec 025 FR-003 decisión 2: se trata en otra sede del gestor con el tratamiento vigente; pendientes ofrece las sedes elegibles', function () {
    $plant3 = Branch::factory()->create(['organization_id' => $this->c->gestor->id, 'name' => 'Planta Tres']);
    BranchTreatment::factory()->create(['organization_id' => $this->c->gestor->id, 'branch_id' => $plant3->id, 'treatment_id' => $this->c->treatmentA->id]);
    $expired = Branch::factory()->create(['organization_id' => $this->c->gestor->id, 'name' => 'Planta vencida']);
    BranchTreatment::factory()->create(['organization_id' => $this->c->gestor->id, 'branch_id' => $expired->id, 'treatment_id' => $this->c->treatmentA->id, 'valid_until' => Carbon::now('America/Bogota')->subDay()->toDateString()]);

    $row = collect($this->actingAs($this->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending')->json('data'))->firstWhere('lot_uuid', $this->l['w1Partial']->uuid);

    expect($row['receiving_branch'])->toBe(['id' => $this->c->plant->id, 'name' => $this->c->plant->name])
        ->and(collect($row['eligible_branches'])->pluck('id')->sort()->values()->all())->toBe(collect([$this->c->plant->id, $plant3->id])->sort()->values()->all());

    $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $plant3->id, 'treatment_id' => $this->c->treatmentA->id, 'lot_uuids' => [$this->l['w1Partial']->uuid, $this->l['w1Remainder']->uuid], 'started_on' => $this->yesterday,
    ])->assertCreated()->assertJsonPath('data.branch.id', $plant3->id);

    $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $expired->id, 'treatment_id' => $this->c->treatmentA->id, 'lot_uuids' => [$this->l['chain']->uuid],
    ])->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_ENABLED');

    $this->actingAs($this->c->gestorOperations)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $this->c->plant2->id, 'treatment_id' => $this->c->treatmentA->id, 'lot_uuids' => [$this->l['chain']->uuid],
    ])->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_NOT_ENABLED');
});

// --- (3) Cierre de saldo con tratamiento previo ------------------------------

test('spec 025 FR-010 decisión 3: sin un tratamiento finalizado con cantidad, cerrar saldo → 422 NO_TREATMENT_YET', function () {
    $closeLot = $this->l['chain']->uuid;

    $this->actingAs($this->c->gestorAdmin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $closeLot, 'justification' => 'Merma.'])
        ->assertUnprocessable()->assertJsonPath('code', 'NO_TREATMENT_YET')
        ->assertJsonPath('message', 'Para cerrar el saldo, el residuo debe tener al menos un tratamiento finalizado.');

    // Un tratamiento anulado no cuenta.
    $cancelled = WasteTreatmentExecution::factory()->forBranchTreatment($this->c->branchTreatments['A'], $this->c->gestorOperations)->create();
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $cancelled->id, 'received_lot_id' => $this->l['chain']->id, 'quantity_kg' => '5.000']);
    $this->actingAs($this->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$cancelled->uuid}/cancel", ['expected_version' => 1, 'reason' => 'Error.'])->assertOk();

    $this->actingAs($this->c->gestorAdmin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $closeLot, 'justification' => 'Merma.'])->assertJsonPath('code', 'NO_TREATMENT_YET');

    $this->t->treat('A', [$this->l['chain']->id => '45.000'], $this->yesterday, $this->today);

    $this->actingAs($this->c->gestorAdmin)->postJson('/api/admin/treatment-executions/balance-closures', ['lot_uuid' => $closeLot, 'justification' => 'Merma.'])->assertOk()->assertJsonPath('data.closed_kg', '5.000');
});

test('spec 025 FR-010 decisión 3: la base también exige el tratamiento finalizado antes del cierre', function () {
    expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_balance_closures')->insert([
        'uuid' => (string) Str::uuid(), 'received_lot_id' => $this->l['chain']->id, 'organization_id' => $this->c->gestor->id,
        'quantity_kg' => '1.000', 'justification' => 'x', 'closed_by' => $this->c->gestorAdmin->id, 'created_at' => now(),
    ])))->toThrow(QueryException::class, 'tratamiento finalizado');
});
