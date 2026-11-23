<?php

use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\SecurityLog;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WorkflowLog;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ConciliationScenario;

// Spec 019 (US1, T011; contracts §4 a §6, research R5 y R12): aceptar y
// contraproponer (FR-006 a FR-010, FR-012, FR-018, FR-019).

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('filesystems.default'));
    $this->c = ConciliationScenario::make($this);
});

/** Abre por la API (propuesta #1 real) y devuelve la conciliación. */
function crtOpen($test, User $actor, UnloadReceptionGroup $group, string $quantity = '95.5'): Conciliation
{
    $response = $test->actingAs($actor)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $group->id,
        'quantity_kg' => $quantity,
        'reason' => 'Propuesta inicial',
    ], ['Accept' => 'application/json'])->assertCreated();

    return Conciliation::query()->where('uuid', $response->json('data.uuid'))->sole();
}

function crtPendingUuid(Conciliation $conciliation): string
{
    return $conciliation->fresh()->pendingProposal()->sole()->uuid;
}

function crtAccept($test, User $actor, Conciliation $conciliation, ?string $proposalUuid = null): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/conciliations/{$conciliation->uuid}/accept", [
        'proposal_uuid' => $proposalUuid ?? crtPendingUuid($conciliation),
    ]);
}

/** @param  array<string, mixed>  $overrides */
function crtCounter($test, User $actor, Conciliation $conciliation, array $overrides = []): TestResponse
{
    return $test->actingAs($actor)->post("/api/admin/conciliations/{$conciliation->uuid}/counter", [
        'proposal_uuid' => crtPendingUuid($conciliation),
        'quantity_kg' => '92',
        'reason' => 'Nuestra báscula marca otra cosa',
        ...$overrides,
    ], ['Accept' => 'application/json']);
}

test('spec 019 FR-008: aceptar deja AGREED con agreed_* y escribe el WorkflowLog OPEN → AGREED', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);
    $proposal = $conciliation->pendingProposal()->sole();

    crtAccept($this, $this->c->receiverOperations, $conciliation)->assertOk()
        ->assertJsonPath('data.status', 'AGREED')
        ->assertJsonPath('data.status_name', 'Acordada')
        ->assertJsonPath('data.agreed_quantity_kg', '95.500')
        ->assertJsonPath('data.agreed_by.organization.id', $this->c->receiver->id)
        ->assertJsonPath('data.awaiting_organization', null)
        ->assertJsonPath('data.proposals.0.status', ConciliationProposal::STATUS_ACCEPTED)
        ->assertJsonPath('data.proposals.0.responded_by.organization.id', $this->c->receiver->id)
        ->assertJsonPath('data.timeline.0.type', 'OPENED')
        ->assertJsonPath('data.timeline.1.type', 'AGREED')
        ->assertJsonPath('data.timeline.1.quantity_kg', '95.500')
        ->assertJsonPath('data.permissions', ['can_accept' => false, 'can_counter' => false]);

    $conciliation->refresh();
    expect($conciliation->isAgreed())->toBeTrue()
        ->and($conciliation->statusCode())->toBe('AGREED')
        ->and($conciliation->agreed_by_user_id)->toBe($this->c->receiverOperations->id)
        ->and($conciliation->agreed_by_organization_id)->toBe($this->c->receiver->id)
        ->and($conciliation->awaiting_organization_id)->toBeNull()
        ->and($proposal->fresh()->status)->toBe(ConciliationProposal::STATUS_ACCEPTED)
        ->and($proposal->fresh()->responded_by_user_id)->toBe($this->c->receiverOperations->id);

    $log = WorkflowLog::query()->where('process_type', 'CONCILIATION')->where('process_id', $conciliation->id)->sole();
    expect($log->previous_status)->toBe('OPEN')->and($log->new_status)->toBe('AGREED')
        ->and($log->tenant_organization_id)->toBe($this->c->carrier->id);
});

test('spec 019 FR-007: contraproponer rechaza la anterior, crea una nueva PENDING y pasa el turno', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);

    $response = crtCounter($this, $this->c->receiverLogistics, $conciliation, [
        'quantity_kg' => '92.25',
        'evidence' => [UploadedFile::fake()->image('ticket.png')],
    ])->assertOk();

    // Contrato con el frontend: OPEN ⇒ exactamente una PENDING y turno no nulo.
    $pending = array_values(array_filter($response->json('data.proposals'), fn (array $proposal) => $proposal['status'] === 'PENDING'));
    expect($pending)->toHaveCount(1)->and($pending[0]['sequence'])->toBe(2);

    $response
        ->assertJsonPath('data.status', 'OPEN')
        ->assertJsonPath('data.awaiting_organization.id', $this->c->carrier->id)
        ->assertJsonPath('data.proposals.0.status', ConciliationProposal::STATUS_REJECTED)
        ->assertJsonPath('data.proposals.0.responded_by.organization.id', $this->c->receiver->id)
        ->assertJsonPath('data.proposals.1.sequence', 2)
        ->assertJsonPath('data.proposals.1.status', ConciliationProposal::STATUS_PENDING)
        ->assertJsonPath('data.proposals.1.quantity_kg', '92.250')
        ->assertJsonCount(1, 'data.proposals.1.evidence')
        ->assertJsonPath('data.timeline.1.type', 'COUNTERED')
        ->assertJsonPath('data.permissions', ['can_accept' => false, 'can_counter' => false])
        ->assertJsonPath('warnings', []);

    // El turno es de la transportadora: ella ve sus acciones.
    $this->actingAs($this->c->carrierAdmin)->getJson("/api/admin/conciliations/{$conciliation->uuid}")->assertOk()
        ->assertJsonPath('data.permissions', ['can_accept' => true, 'can_counter' => true]);
});

test('spec 019 US1: A propone 480, B contrapropone 470, A acepta → AGREED en 470 con 2 propuestas', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup, '480');
    crtCounter($this, $this->c->receiverLogistics, $conciliation, ['quantity_kg' => '470'])->assertOk();
    crtAccept($this, $this->c->carrierOperations, $conciliation)->assertOk()
        ->assertJsonPath('data.agreed_quantity_kg', '470.000')
        ->assertJsonPath('data.agreed_by.organization.id', $this->c->carrier->id)
        ->assertJsonCount(2, 'data.proposals')
        ->assertJsonCount(3, 'data.timeline');
});

test('spec 019 FR-007: 422 SAME_AS_REJECTED si la contrapropuesta es igual a la rechazada', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup, '95.5');

    crtCounter($this, $this->c->receiverLogistics, $conciliation, ['quantity_kg' => '95.500'])
        ->assertUnprocessable()->assertJsonPath('code', 'SAME_AS_REJECTED');

    expect($conciliation->proposals()->count())->toBe(1);
});

test('spec 019 FR-006: 403 si no es el turno de la organización del actor', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);

    crtAccept($this, $this->c->carrierAdmin, $conciliation)->assertForbidden();
    crtCounter($this, $this->c->carrierAdmin, $conciliation)->assertForbidden();

    expect($conciliation->fresh()->isAgreed())->toBeFalse()->and($conciliation->proposals()->count())->toBe(1);
});

test('spec 019 FR-019: 409 CONCILIATION_CHANGED si el proposal_uuid ya no es el pendiente', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);
    $first = crtPendingUuid($conciliation);
    crtCounter($this, $this->c->receiverLogistics, $conciliation)->assertOk();

    // Quien está en turno, con una propuesta vieja: 409.
    crtAccept($this, $this->c->carrierLogistics, $conciliation, $first)
        ->assertConflict()->assertJsonPath('code', 'CONCILIATION_CHANGED');
    // Quien perdió la carrera (ya no está en turno) también recibe 409, no 403.
    crtAccept($this, $this->c->receiverAdmin, $conciliation, $first)
        ->assertConflict()->assertJsonPath('code', 'CONCILIATION_CHANGED');
    crtCounter($this, $this->c->carrierLogistics, $conciliation, ['proposal_uuid' => $first])
        ->assertConflict()->assertJsonPath('code', 'CONCILIATION_CHANGED');
    // Un uuid que no es de ninguna propuesta.
    crtAccept($this, $this->c->carrierLogistics, $conciliation, (string) str()->uuid())
        ->assertConflict()->assertJsonPath('code', 'CONCILIATION_CHANGED');

    expect($conciliation->fresh()->isAgreed())->toBeFalse()->and($conciliation->proposals()->count())->toBe(2);
});

test('spec 019 FR-010 FR-019: acordada no admite más acciones (409 CONCILIATION_CHANGED)', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);
    $uuid = crtPendingUuid($conciliation);
    crtAccept($this, $this->c->receiverLogistics, $conciliation, $uuid)->assertOk();

    crtAccept($this, $this->c->receiverAdmin, $conciliation, $uuid)
        ->assertConflict()->assertJsonPath('code', 'CONCILIATION_CHANGED');
    $this->actingAs($this->c->carrierLogistics)->post("/api/admin/conciliations/{$conciliation->uuid}/counter", [
        'proposal_uuid' => $uuid, 'quantity_kg' => '80', 'reason' => 'Otra vez',
    ], ['Accept' => 'application/json'])->assertConflict()->assertJsonPath('code', 'CONCILIATION_CHANGED');

    expect($conciliation->proposals()->count())->toBe(1)
        ->and($conciliation->fresh()->agreed_quantity_kg)->toBe('95.500');
});

test('spec 019 FR-016: 404 idéntico para la tercera organización y un uuid inexistente o mal formado', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);
    $uuid = crtPendingUuid($conciliation);

    $stranger = crtAccept($this, $this->c->strangerLogistics, $conciliation, $uuid)->assertNotFound();
    $missing = $this->actingAs($this->c->strangerLogistics)
        ->postJson('/api/admin/conciliations/'.str()->uuid().'/accept', ['proposal_uuid' => $uuid])->assertNotFound();
    $malformed = $this->actingAs($this->c->strangerLogistics)
        ->postJson('/api/admin/conciliations/no-es-uuid/accept', ['proposal_uuid' => $uuid])->assertNotFound();

    expect($stranger->json('message'))->toBe(Conciliation::NOT_FOUND_MESSAGE)
        ->and($missing->json('message'))->toBe(Conciliation::NOT_FOUND_MESSAGE)
        ->and($malformed->json('message'))->toBe(Conciliation::NOT_FOUND_MESSAGE);
    crtCounter($this, $this->c->strangerLogistics, $conciliation)->assertNotFound();
    $this->actingAs($this->c->strangerLogistics)->getJson("/api/admin/conciliations/{$conciliation->uuid}")->assertNotFound();
});

test('spec 019 FR-015: el staff ve pero no actúa; CONDUCTOR_AUXILIAR no actúa', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);

    $this->actingAs($this->c->staff)->getJson("/api/admin/conciliations/{$conciliation->uuid}")->assertOk()
        ->assertJsonPath('data.permissions', ['can_accept' => false, 'can_counter' => false]);
    crtAccept($this, $this->c->staff, $conciliation)->assertForbidden();
    crtCounter($this, $this->c->staff, $conciliation)->assertForbidden();
    crtAccept($this, $this->c->receiverDriver, $conciliation)->assertForbidden();
    crtCounter($this, $this->c->receiverDriver, $conciliation)->assertForbidden();
});

test('spec 019 FR-012 SC-003: la recepción, sus grupos y el MDE quedan iguales tras acordar', function () {
    $snapshot = fn () => [
        DB::table('unload_receptions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        DB::table('unload_reception_groups')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        DB::table('manifest_unloads')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
    $before = $snapshot();

    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup, '480');
    crtCounter($this, $this->c->receiverLogistics, $conciliation, ['quantity_kg' => '470'])->assertOk();
    crtAccept($this, $this->c->carrierLogistics, $conciliation)->assertOk();

    expect($snapshot())->toBe($before);
});

test('spec 019 R12: eventos CONCILIATION_COUNTERED y CONCILIATION_AGREED, sin el motivo', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup);
    crtCounter($this, $this->c->receiverLogistics, $conciliation, ['quantity_kg' => '91', 'reason' => 'Secreto 987654'])->assertOk();
    $counter = $conciliation->pendingProposal()->sole();
    crtAccept($this, $this->c->carrierAdmin, $conciliation)->assertOk();

    $countered = SecurityLog::query()->where('event_type', 'CONCILIATION_COUNTERED')->sole();
    $agreed = SecurityLog::query()->where('event_type', 'CONCILIATION_AGREED')->sole();

    expect($countered->user_id)->toBe($this->c->receiverLogistics->id)
        ->and($countered->metadata)->toMatchArray([
            'conciliation_id' => $conciliation->id, 'proposal_id' => $counter->id, 'quantity_kg' => '91.000',
            'acting_organization_id' => $this->c->receiver->id, 'evidence_file_ids' => [],
            'reference_number' => $conciliation->reference_number, 'unload_reception_group_id' => $this->c->outOfToleranceGroup->id,
        ])
        ->and(json_encode($countered->metadata).$countered->description)->not->toContain('987654')
        ->and($agreed->user_id)->toBe($this->c->carrierAdmin->id)
        ->and($agreed->metadata)->toMatchArray([
            'conciliation_id' => $conciliation->id, 'proposal_id' => $counter->id, 'quantity_kg' => '91.000',
            'acting_organization_id' => $this->c->carrier->id,
        ]);
});

test('spec 019 contracts §4: el detalle se carga sin N+1', function () {
    $conciliation = crtOpen($this, $this->c->carrierLogistics, $this->c->outOfToleranceGroup, '80');
    $count = function () use ($conciliation) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->c->receiverLogistics)->getJson("/api/admin/conciliations/{$conciliation->uuid}")->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    // Base con dos propuestas (una ya respondida) y evidencias; luego cinco.
    crtCounter($this, $this->c->receiverLogistics, $conciliation, [
        'quantity_kg' => '81', 'evidence' => [UploadedFile::fake()->create('e.pdf', 10, 'application/pdf')],
    ])->assertOk();
    $withTwo = $count();

    $actors = [$this->c->carrierLogistics, $this->c->receiverAdmin, $this->c->carrierAdmin];
    foreach ($actors as $i => $actor) {
        crtCounter($this, $actor, $conciliation, [
            'quantity_kg' => (string) (82 + $i),
            'evidence' => [UploadedFile::fake()->create("e{$i}.pdf", 10, 'application/pdf'), UploadedFile::fake()->image("f{$i}.jpg")],
        ])->assertOk();
    }

    expect($conciliation->proposals()->count())->toBe(5)->and($count())->toBe($withTwo);
});
