<?php

use App\Models\SecurityLog;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US3, T022b; contracts §1b; FR-024, Clarification 20): "Solicitar
// distribución" prepara de forma síncrona e idempotente la distribución que
// falta (el job falló o no ha corrido).

beforeEach(function () {
    Notification::fake();
    $this->s = WeightDistributionScenario::make($this);
});

function wd20rqRequest($test, User $actor, UnloadReception|string $reception): TestResponse
{
    $uuid = $reception instanceof UnloadReception ? $reception->uuid : $reception;

    return $test->actingAs($actor)->postJson("/api/admin/unload-receptions/{$uuid}/weight-distribution");
}

test('spec 020 FR-024 contracts §1b: crea la que falta (201) en DRAFT por distribuir para el Subgestor', function () {
    wd20rqRequest($this, $this->s->subgestorLogistics, $this->s->reception)->assertCreated()
        ->assertJsonPath('data.mode', 'SUBGESTOR')
        ->assertJsonPath('data.status.code', 'DRAFT')
        ->assertJsonPath('data.reception.uuid', $this->s->reception->uuid)
        ->assertJsonPath('data.permissions.manage', true);

    expect(WeightDistribution::query()->where('unload_reception_id', $this->s->reception->id)->sole()->created_by_trigger_user_id)
        ->toBe($this->s->subgestorLogistics->id);
});

test('spec 020 contracts §1b: una automática llega ya CONFIRMED', function () {
    $reception = $this->s->plainCarrierReception();
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $reception->tenant_organization_id);

    wd20rqRequest($this, $carrier, $reception)->assertCreated()
        ->assertJsonPath('data.mode', 'AUTOMATIC')
        ->assertJsonPath('data.status.code', 'CONFIRMED');
});

test('spec 020 FR-004: si ya existe, 200 con la existente', function () {
    $existing = app(WeightDistributionReadiness::class)->evaluate($this->s->reception)['distribution'];

    wd20rqRequest($this, $this->s->subgestorOperations, $this->s->reception)->assertOk()
        ->assertJsonPath('data.uuid', $existing->uuid);

    expect(WeightDistribution::query()->count())->toBe(1);
});

test('spec 020 FR-002: 422 NOT_READY sin cierre o con una conciliación pendiente', function () {
    wd20rqRequest($this, $this->s->subgestorLogistics, $this->s->openReception())
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_READY');

    $variant = $this->s->outOfToleranceReception();
    $this->s->conciliation($variant['outOfTolerance']);
    wd20rqRequest($this, $this->s->subgestorLogistics, $variant['reception'])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_READY');

    expect(WeightDistribution::query()->count())->toBe(0);
});

test('spec 020 FR-017: 404 idéntico para la ajena, la receptora EXTERNAL y un uuid inexistente', function () {
    $missing = wd20rqRequest($this, $this->s->strangerLogistics, fake()->uuid())->assertNotFound();
    $malformed = wd20rqRequest($this, $this->s->strangerLogistics, 'no-es-uuid')->assertNotFound();
    $stranger = wd20rqRequest($this, $this->s->strangerLogistics, $this->s->reception)->assertNotFound();

    $external = $this->s->externalReception();
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);
    $referenceResponse = wd20rqRequest($this, $reference, $external)->assertNotFound();

    expect($stranger->json('message'))->toBe($missing->json('message'))
        ->toBe($malformed->json('message'))
        ->toBe($referenceResponse->json('message'))
        ->and(WeightDistribution::query()->count())->toBe(0);
});

test('spec 020 FR-018: 403 para el staff, la receptora PLATFORM y CONDUCTOR_AUXILIAR', function () {
    foreach ([$this->s->staff, $this->s->receiverLogistics, $this->s->receiverAdmin, $this->s->subgestorDriver] as $actor) {
        wd20rqRequest($this, $actor, $this->s->reception)->assertForbidden();
    }

    expect(WeightDistribution::query()->count())->toBe(0);
});

test('spec 020 R8: una transportadora inactiva no solicita (403)', function () {
    $this->s->subgestor->forceFill(['is_active' => false])->save();

    wd20rqRequest($this, $this->s->subgestorLogistics->fresh(), $this->s->reception)->assertForbidden();
});

test('spec 020 R11: registra WEIGHT_DISTRIBUTION_REQUESTED con el resultado', function () {
    wd20rqRequest($this, $this->s->subgestorLogistics, $this->s->reception)->assertCreated();
    wd20rqRequest($this, $this->s->subgestorLogistics, $this->s->reception)->assertOk();
    wd20rqRequest($this, $this->s->subgestorLogistics, $this->s->openReception())->assertUnprocessable();

    $outcomes = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_REQUESTED')->orderBy('id')->get()
        ->map(fn (SecurityLog $log) => [$log->result, $log->metadata['outcome'], $log->user_id])->all();

    expect($outcomes)->toBe([
        ['SUCCESS', 'CREATED', $this->s->subgestorLogistics->id],
        ['SUCCESS', 'EXISTING', $this->s->subgestorLogistics->id],
        ['FAILURE', 'NOT_READY', $this->s->subgestorLogistics->id],
    ]);
});
