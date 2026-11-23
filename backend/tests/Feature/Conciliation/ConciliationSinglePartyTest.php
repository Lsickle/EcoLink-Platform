<?php

use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\File;
use App\Models\SecurityLog;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WorkflowLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ConciliationScenario;

// Spec 019 (US3, T026; contracts §3, research R2, R3, R7, R8 y R12): registro
// de la conciliación de una sola parte (FR-003, FR-011). Gestor externo
// (recepción EXTERNAL) o transportadora = receptora: la transportadora
// registra en un paso, con evidencia obligatoria, y la conciliación nace
// AGREED por el motor (OPEN → AGREED en la misma transacción).

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    $this->c = ConciliationScenario::make($this);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function cspRegister($test, User $actor, UnloadReceptionGroup $group, array $overrides = []): TestResponse
{
    return $test->actingAs($actor)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $group->id,
        'quantity_kg' => '95.5',
        'reason' => 'Acta del gestor externo con el peso de su báscula.',
        'evidence' => [UploadedFile::fake()->create('acta.pdf', 50, 'application/pdf')],
        ...$overrides,
    ], ['Accept' => 'application/json']);
}

dataset('single party groups', [
    'gestor externo (EXTERNAL)' => fn () => $this->c->externalGroup(),
    'misma organización' => fn () => $this->c->sameOrganizationGroup(),
]);

test('spec 019 FR-011 R2: la transportadora registra y la conciliación nace AGREED en la misma petición', function (UnloadReceptionGroup $group) {
    $actor = $this->c->carrierLogistics;

    $response = cspRegister($this, $actor, $group)->assertCreated()
        ->assertJsonPath('data.status', 'AGREED')
        ->assertJsonPath('data.mode', Conciliation::MODE_SINGLE_PARTY)
        ->assertJsonPath('data.awaiting_organization', null)
        ->assertJsonPath('data.agreed_quantity_kg', '95.500')
        ->assertJsonPath('data.agreed_by.organization.id', $this->c->carrier->id)
        ->assertJsonPath('data.carrier_organization.id', $this->c->carrier->id)
        ->assertJsonCount(1, 'data.proposals')
        ->assertJsonPath('data.proposals.0.status', ConciliationProposal::STATUS_ACCEPTED)
        ->assertJsonPath('data.proposals.0.responded_by.organization.id', $this->c->carrier->id)
        ->assertJsonCount(1, 'data.proposals.0.evidence')
        ->assertJsonPath('data.permissions', ['can_accept' => false, 'can_counter' => false])
        ->assertJsonPath('warnings', []);

    // FR-018: una sola entrada, marcada como de una sola parte.
    $response->assertJsonCount(1, 'data.timeline')
        ->assertJsonPath('data.timeline.0.type', 'SINGLE_PARTY_AGREED')
        ->assertJsonPath('data.timeline.0.quantity_kg', '95.500');

    $conciliation = Conciliation::query()->where('uuid', $response->json('data.uuid'))->sole();
    $proposal = $conciliation->proposals()->sole();

    expect($conciliation->isAgreed())->toBeTrue()
        ->and($conciliation->mode)->toBe(Conciliation::MODE_SINGLE_PARTY)
        ->and($conciliation->awaiting_organization_id)->toBeNull()
        ->and($conciliation->agreed_quantity_kg)->toBe('95.500')
        ->and($conciliation->agreed_at)->not->toBeNull()
        ->and($conciliation->agreed_by_user_id)->toBe($actor->id)
        ->and($conciliation->agreed_by_organization_id)->toBe($this->c->carrier->id)
        ->and($conciliation->opened_by_user_id)->toBe($actor->id)
        ->and($conciliation->tenant_organization_id)->toBe($this->c->carrier->id)
        ->and($proposal->sequence)->toBe(1)
        ->and($proposal->status)->toBe(ConciliationProposal::STATUS_ACCEPTED)
        ->and($proposal->proposed_by_user_id)->toBe($actor->id)
        ->and($proposal->responded_by_user_id)->toBe($actor->id)
        ->and($proposal->responded_by_organization_id)->toBe($this->c->carrier->id)
        ->and($proposal->responded_at)->not->toBeNull();

    // R2: el historial del motor tiene la misma transición OPEN → AGREED que el bilateral.
    $log = WorkflowLog::query()->where('process_type', 'CONCILIATION')->where('process_id', $conciliation->id)->sole();
    expect($log->previous_status)->toBe('OPEN')
        ->and($log->new_status)->toBe('AGREED')
        ->and($log->tenant_organization_id)->toBe($this->c->carrier->id)
        ->and($log->user_id)->toBe($actor->id);
})->with('single party groups');

test('spec 019 FR-014 R6: la de una sola parte también recibe su número CNC', function () {
    $year = now()->setTimezone($this->c->carrier->timezone ?: 'America/Bogota')->format('Y');

    cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup())->assertCreated()
        ->assertJsonPath('data.reference_number', "CNC-{$year}-000001");
    cspRegister($this, $this->c->carrierAdmin, $this->c->sameOrganizationGroup())->assertCreated()
        ->assertJsonPath('data.reference_number', "CNC-{$year}-000002");
});

test('spec 019 FR-011 R7: 422 EVIDENCE_REQUIRED sin archivo; no se guarda nada', function (UnloadReceptionGroup $group) {
    cspRegister($this, $this->c->carrierLogistics, $group, ['evidence' => []])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'EVIDENCE_REQUIRED')
        ->assertJsonValidationErrors('evidence');

    expect(Conciliation::query()->count())->toBe(0)
        ->and(ConciliationProposal::query()->count())->toBe(0)
        ->and(File::query()->count())->toBe(0)
        ->and(WorkflowLog::query()->where('process_type', 'CONCILIATION')->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.default'))->allFiles())->toBe([]);
})->with('single party groups');

test('spec 019 FR-011 R7: sin el campo evidence también es 422 EVIDENCE_REQUIRED', function () {
    $this->actingAs($this->c->carrierLogistics)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $this->c->externalGroup()->id,
        'quantity_kg' => '95.5',
        'reason' => 'Sin evidencia.',
    ], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('code', 'EVIDENCE_REQUIRED');

    expect(Conciliation::query()->count())->toBe(0);
});

test('spec 019 FR-017: en una sola parte, hasta 5 evidencias (6 → 422)', function () {
    $six = array_map(fn ($i) => UploadedFile::fake()->create("a{$i}.pdf", 10, 'application/pdf'), range(1, 6));

    cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup(), ['evidence' => $six])
        ->assertUnprocessable()->assertJsonValidationErrors('evidence');

    $five = array_map(fn ($i) => UploadedFile::fake()->create("b{$i}.pdf", 10, 'application/pdf'), range(1, 5));
    cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup(), ['evidence' => $five])
        ->assertCreated()->assertJsonCount(5, 'data.proposals.0.evidence');
});

test('spec 019 R3/R4 (H2): el gestor de referencia de un EXTERNAL no ve el grupo: 404 al registrar', function () {
    $external = $this->c->externalGroup();
    $referenceUser = actorWithSeededRoles(['LOGÍSTICA'], $external->reception->receiving_organization_id);

    cspRegister($this, $referenceUser, $external)->assertNotFound()->assertJsonPath('message', 'No se encontró el grupo.');

    expect(Conciliation::query()->count())->toBe(0)->and(File::query()->count())->toBe(0);
});

test('spec 019 FR-015: 403 para el staff y para CONDUCTOR_AUXILIAR en una sola parte', function (UnloadReceptionGroup $group) {
    cspRegister($this, $this->c->staff, $group)->assertForbidden();
    cspRegister($this, $this->c->carrierDriver, $group)->assertForbidden();

    expect(Conciliation::query()->count())->toBe(0)->and(File::query()->count())->toBe(0);
})->with('single party groups');

test('spec 019 FR-015: el 403 del staff va antes que el 422 EVIDENCE_REQUIRED', function () {
    cspRegister($this, $this->c->staff, $this->c->externalGroup(), ['evidence' => []])->assertForbidden();
});

test('spec 019 FR-016: una organización ajena recibe el 404 idéntico', function () {
    cspRegister($this, $this->c->strangerLogistics, $this->c->externalGroup())->assertNotFound();
});

test('spec 019 R8: la conciliación de una sola parte no envía correo', function (UnloadReceptionGroup $group) {
    cspRegister($this, $this->c->carrierLogistics, $group)->assertCreated();

    Notification::assertNothingSent();
})->with('single party groups');

test('spec 019 R12: evento CONCILIATION_SINGLE_PARTY_AGREED sin el motivo en metadata', function () {
    $reason = 'Acta firmada por Juan, cédula 987654';
    cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup(), ['reason' => $reason])->assertCreated();

    $conciliation = Conciliation::query()->sole();
    $proposal = ConciliationProposal::query()->sole();
    $log = SecurityLog::query()->where('event_type', 'CONCILIATION_SINGLE_PARTY_AGREED')->sole();

    expect($log->user_id)->toBe($this->c->carrierLogistics->id)
        ->and($log->result)->toBe('SUCCESS')
        ->and($log->metadata)->toMatchArray([
            'conciliation_id' => $conciliation->id,
            'reference_number' => $conciliation->reference_number,
            'unload_reception_group_id' => $conciliation->unload_reception_group_id,
            'proposal_id' => $proposal->id,
            'quantity_kg' => '95.500',
            'acting_organization_id' => $this->c->carrier->id,
            'evidence_file_ids' => File::query()->pluck('id')->all(),
        ])
        ->and(json_encode($log->metadata))->not->toContain('987654')
        ->and($log->description)->not->toContain('987654')
        ->and(SecurityLog::query()->whereIn('event_type', ['CONCILIATION_OPENED', 'CONCILIATION_AGREED'])->count())->toBe(0);
});

test('spec 019 R5: warning ABOVE_LOADED también en una sola parte', function () {
    cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup(), ['quantity_kg' => '100.001'])
        ->assertCreated()->assertJsonPath('warnings', ['ABOVE_LOADED'])
        ->assertJsonPath('data.status', 'AGREED');
});

test('spec 019 FR-001 R5: un grupo de una sola parte ya conciliado → 409 CONCILIATION_EXISTS', function () {
    $group = $this->c->externalGroup();
    $first = cspRegister($this, $this->c->carrierLogistics, $group)->assertCreated();

    cspRegister($this, $this->c->carrierAdmin, $group)->assertConflict()
        ->assertJsonPath('code', 'CONCILIATION_EXISTS')
        ->assertJsonPath('conciliation_uuid', $first->json('data.uuid'));

    expect(Conciliation::query()->count())->toBe(1)->and(File::query()->count())->toBe(1);
});

test('spec 019 R7: si la transacción se revierte después de guardar la evidencia, no quedan binarios huérfanos', function () {
    SecurityLog::creating(function (SecurityLog $log) {
        if ($log->event_type === 'CONCILIATION_SINGLE_PARTY_AGREED') {
            throw new RuntimeException('fallo simulado de auditoría');
        }
    });

    cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup())->assertServerError();

    expect(Conciliation::query()->count())->toBe(0)
        ->and(File::query()->count())->toBe(0)
        ->and(WorkflowLog::query()->where('process_type', 'CONCILIATION')->count())->toBe(0)
        ->and(Storage::disk(config('filesystems.default'))->allFiles())->toBe([]);
});

test('spec 019 FR-010: la de una sola parte no admite aceptar ni contraproponer', function () {
    $response = cspRegister($this, $this->c->carrierLogistics, $this->c->externalGroup())->assertCreated();
    $uuid = $response->json('data.uuid');
    $proposalUuid = $response->json('data.proposals.0.uuid');

    $this->actingAs($this->c->carrierLogistics)->postJson("/api/admin/conciliations/{$uuid}/accept", ['proposal_uuid' => $proposalUuid])
        ->assertForbidden();
});
