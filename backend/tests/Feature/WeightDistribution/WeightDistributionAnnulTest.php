<?php

use App\Http\Resources\UnloadReceptionResource;
use App\Jobs\PrepareWeightDistribution;
use App\Models\BusinessRole;
use App\Models\OrganizationBusinessRole;
use App\Models\Role;
use App\Models\SecurityLog;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionLine;
use App\Models\WorkflowLog;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US5, T053; contracts §4b; FR-004, FR-010, FR-022, FR-025, FR-026,
// Clarification 21, research R13): la transportadora anula una distribución
// confirmada con un motivo; la anulada queda consultable en solo lectura y el
// descargue se vuelve a preparar con el modo vigente.

beforeEach(function () {
    Notification::fake();
    $this->s = WeightDistributionScenario::make($this);
    $this->readiness = app(WeightDistributionReadiness::class);
});

/** Distribución SUBGESTOR del escenario confirmada con la sugerencia (versión 2). */
function wd20anlConfirmed($test): WeightDistribution
{
    $distribution = $test->readiness->evaluate($test->s->reception, $test->s->subgestorLogistics)['distribution'];

    return WeightDistributionService::confirm($distribution, $test->s->subgestorLogistics, 1);
}

function wd20anlAnnul($test, User $actor, WeightDistribution|string $distribution, array $body = []): TestResponse
{
    $uuid = $distribution instanceof WeightDistribution ? $distribution->uuid : $distribution;
    $version = $distribution instanceof WeightDistribution ? $distribution->fresh()->version : 1;

    return $test->actingAs($actor)->postJson("/api/admin/weight-distributions/{$uuid}/annul", [
        'expected_version' => $version,
        'reason' => 'Error de digitación en la sede del Generador 2.',
        ...$body,
    ]);
}

function wd20anlCurrent(UnloadReception $reception): ?WeightDistribution
{
    return WeightDistribution::query()->where('unload_reception_id', $reception->id)->whereNull('annulled_at')->first();
}

test('spec 020 FR-025 contracts §4b: 200 con ANNULLED, quién, cuándo y por qué, WorkflowLog y cantidades intactas', function () {
    $confirmed = wd20anlConfirmed($this);
    $quantities = WeightDistributionLine::query()->where('weight_distribution_id', $confirmed->id)->orderBy('id')->pluck('quantity_kg')->all();
    $actor = $this->s->subgestorOperations;

    $response = wd20anlAnnul($this, $actor, $confirmed)->assertOk()
        ->assertJsonPath('data.uuid', $confirmed->uuid)
        ->assertJsonPath('data.status.code', 'ANNULLED')
        ->assertJsonPath('data.status.name', 'Anulada')
        ->assertJsonPath('data.version', 3)
        ->assertJsonPath('data.annulment_reason', 'Error de digitación en la sede del Generador 2.')
        ->assertJsonPath('data.annulled_by.name', $actor->person?->full_name ?? $actor->username)
        ->assertJsonPath('data.permissions.manage', false)
        ->assertJsonPath('data.permissions.annul', false);

    $annulled = $confirmed->fresh();
    expect($annulled->annulled_at)->not->toBeNull()
        ->and($response->json('data.annulled_at'))->toBe($annulled->annulled_at->toIso8601ZuluString())
        ->and($annulled->annulled_by_user_id)->toBe($actor->id)
        ->and($annulled->statusCode())->toBe('ANNULLED')
        ->and($annulled->confirmed_at)->not->toBeNull()
        ->and(WeightDistributionLine::query()->where('weight_distribution_id', $confirmed->id)->orderBy('id')->pluck('quantity_kg')->all())->toBe($quantities);

    $log = WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $confirmed->id)->where('new_status', 'ANNULLED')->sole();
    expect($log->previous_status)->toBe('CONFIRMED')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->source)->toBe('api')
        ->and($log->tenant_organization_id)->toBe($this->s->subgestor->id);
});

test('spec 020 FR-025: el motivo es obligatorio, de 1 a 2000 caracteres, y expected_version también', function (array $body, string $field) {
    $confirmed = wd20anlConfirmed($this);

    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed, $body)->assertUnprocessable()->assertJsonValidationErrors([$field]);

    expect($confirmed->fresh()->annulled_at)->toBeNull();
})->with([
    'sin motivo' => [['reason' => null], 'reason'],
    'motivo vacío' => [['reason' => '   '], 'reason'],
    'motivo de más de 2000' => [['reason' => str_repeat('x', 2001)], 'reason'],
    'sin versión' => [['expected_version' => null], 'expected_version'],
]);

test('spec 020 FR-025: 422 NOT_CONFIRMED para un borrador y ALREADY_ANNULLED para una anulada', function () {
    $draft = $this->readiness->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];

    wd20anlAnnul($this, $this->s->subgestorLogistics, $draft)->assertUnprocessable()->assertJsonPath('code', 'NOT_CONFIRMED');

    $confirmed = WeightDistributionService::confirm($draft, $this->s->subgestorLogistics, 1);
    Queue::fake();
    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertOk();

    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_ANNULLED');
});

test('spec 020 FR-012: 409 DISTRIBUTION_CHANGED con una versión vieja', function () {
    $confirmed = wd20anlConfirmed($this);

    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed, ['expected_version' => 1])
        ->assertStatus(409)->assertJsonPath('code', 'DISTRIBUTION_CHANGED');

    expect($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 FR-018 Clarification 21: 403 para el staff, la receptora y quien no tiene weight_distributions.annul', function () {
    $confirmed = wd20anlConfirmed($this);

    foreach ([$this->s->staff, $this->s->receiverLogistics, $this->s->receiverAdmin, $this->s->subgestorDriver] as $actor) {
        wd20anlAnnul($this, $actor, $confirmed)->assertForbidden();
    }

    expect($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 FR-017: 404 idéntico para la ajena y un uuid inexistente', function () {
    $confirmed = wd20anlConfirmed($this);

    $stranger = wd20anlAnnul($this, $this->s->strangerLogistics, $confirmed)->assertNotFound();
    $missing = wd20anlAnnul($this, $this->s->strangerLogistics, fake()->uuid())->assertNotFound();

    expect($stranger->json('message'))->toBe($missing->json('message'))
        ->and($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 FR-024: después del commit se despacha PrepareWeightDistribution del descargue', function () {
    $confirmed = wd20anlConfirmed($this);
    Queue::fake();

    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertOk();

    Queue::assertPushed(PrepareWeightDistribution::class, fn (PrepareWeightDistribution $job) => $job->receptionId === $this->s->reception->id
        && $job->triggerUserId === $this->s->subgestorLogistics->id);
});

test('spec 020 FR-025 FR-003: SUBGESTOR → la nueva queda DRAFT por distribuir con la sugerencia y la anulada la enlaza', function () {
    $confirmed = wd20anlConfirmed($this);

    $response = wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertOk();

    $current = wd20anlCurrent($this->s->reception);
    expect($current)->not->toBeNull()
        ->and($current->id)->not->toBe($confirmed->id)
        ->and($current->mode)->toBe('SUBGESTOR')
        ->and($current->statusCode())->toBe('DRAFT')
        ->and($current->draft_saved_at)->toBeNull()
        ->and($confirmed->fresh()->replaced_by_distribution_id)->toBe($current->id)
        ->and($response->json('data.replaced_by_uuid'))->toBe($current->uuid)
        ->and(WeightDistributionLine::query()->where('weight_distribution_id', $current->id)->pluck('quantity_kg', 'unload_reception_group_item_id')->all())
        ->toBe(WeightDistributionLine::query()->where('weight_distribution_id', $current->id)->pluck('suggested_kg', 'unload_reception_group_item_id')->all());
});

test('spec 020 FR-025 FR-016: AUTOMATIC → la nueva queda automática y confirmada', function () {
    $reception = $this->s->plainCarrierReception();
    $automatic = $this->readiness->evaluate($reception)['distribution'];
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $reception->tenant_organization_id);

    wd20anlAnnul($this, $carrier, $automatic)->assertOk()->assertJsonPath('data.status.code', 'ANNULLED');

    $current = wd20anlCurrent($reception);
    expect($current->mode)->toBe('AUTOMATIC')
        ->and($current->statusCode())->toBe('CONFIRMED')
        ->and($automatic->fresh()->replaced_by_distribution_id)->toBe($current->id);
});

test('spec 020 FR-025 R3: si la transportadora activó el rol SUBGESTOR después, la nueva es SUBGESTOR', function () {
    $reception = $this->s->plainCarrierReception();
    $automatic = $this->readiness->evaluate($reception)['distribution'];
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $reception->tenant_organization_id);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $reception->tenant_organization_id,
        'business_role_id' => BusinessRole::query()->where('code', 'SUBGESTOR')->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    wd20anlAnnul($this, $carrier, $automatic)->assertOk();

    $current = wd20anlCurrent($reception);
    expect($current->mode)->toBe('SUBGESTOR')
        ->and($current->statusCode())->toBe('DRAFT');
});

test('spec 020 contracts §2: la anulada se consulta en solo lectura con su línea de tiempo; la nueva muestra sus anuladas anteriores', function () {
    $confirmed = wd20anlConfirmed($this);
    $actor = $this->s->subgestorLogistics;

    $this->actingAs($actor)->getJson("/api/admin/weight-distributions/{$confirmed->uuid}")->assertOk()
        ->assertJsonPath('data.permissions.annul', true)
        ->assertJsonPath('data.annulled_at', null)
        ->assertJsonPath('data.annulled_predecessors', []);

    wd20anlAnnul($this, $actor, $confirmed)->assertOk();
    $current = wd20anlCurrent($this->s->reception);

    $annulled = $this->actingAs($this->s->receiverLogistics)->getJson("/api/admin/weight-distributions/{$confirmed->uuid}")->assertOk()
        ->assertJsonPath('data.status.code', 'ANNULLED')
        ->assertJsonPath('data.replaced_by_uuid', $current->uuid)
        ->assertJsonPath('data.permissions.manage', false)
        ->assertJsonPath('data.permissions.annul', false);

    $event = collect($annulled->json('data.timeline'))->last();
    expect($event['type'])->toBe('ANNULLED')
        ->and($event['user']['name'])->toBe($actor->person?->full_name ?? $actor->username)
        ->and($event['organization']['name'])->toBe($this->s->subgestor->legal_name)
        ->and($event['detail']['reason'])->toBe('Error de digitación en la sede del Generador 2.');

    $this->actingAs($actor)->getJson("/api/admin/weight-distributions/{$current->uuid}")->assertOk()
        ->assertJsonPath('data.replaced_by_uuid', null)
        ->assertJsonPath('data.annulled_predecessors.0.uuid', $confirmed->uuid)
        ->assertJsonPath('data.annulled_predecessors.0.reason', 'Error de digitación en la sede del Generador 2.')
        ->assertJsonPath('data.annulled_predecessors.0.annulled_by.name', $actor->person?->full_name ?? $actor->username)
        ->assertJsonPath('data.permissions.manage', true)
        ->assertJsonPath('data.permissions.annul', false);
});

test('spec 020 contracts §2: permissions.annul es falso para el staff y la receptora', function () {
    $confirmed = wd20anlConfirmed($this);

    foreach ([$this->s->staff, $this->s->receiverLogistics] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/weight-distributions/{$confirmed->uuid}")->assertOk()
            ->assertJsonPath('data.permissions.annul', false);
    }
});

test('spec 020 contracts §1 y §7: la bandeja no muestra la anulada y el resumen describe la vigente', function () {
    $confirmed = wd20anlConfirmed($this);
    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertOk();
    $current = wd20anlCurrent($this->s->reception);

    $pending = $this->actingAs($this->s->subgestorLogistics)->getJson('/api/admin/weight-distributions?tab=pending')->assertOk()
        ->assertJsonPath('meta.counts.pending', 1)
        ->assertJsonPath('meta.counts.draft', 0)
        ->assertJsonPath('meta.counts.confirmed', 0);
    expect(collect($pending->json('data'))->pluck('uuid')->all())->toBe([$current->uuid])
        ->and($pending->json('data.0.total_base_kg'))->toBe('131.300');

    expect(UnloadReceptionResource::presentForPlant($this->s->reception->fresh(), $this->s->subgestorLogistics)['weight_distribution'])
        ->toBe(['status' => 'PENDING', 'mode' => 'SUBGESTOR', 'uuid' => $current->uuid, 'can_request' => false]);
});

test('spec 020 R11: auditoría WEIGHT_DISTRIBUTION_ANNULLED sin el motivo en la metadata', function () {
    $confirmed = wd20anlConfirmed($this);

    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertOk();

    $log = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_ANNULLED')->sole();
    expect($log->result)->toBe('SUCCESS')
        ->and($log->user_id)->toBe($this->s->subgestorLogistics->id)
        ->and($log->metadata['weight_distribution_id'])->toBe($confirmed->id)
        ->and($log->metadata['unload_reception_id'])->toBe($this->s->reception->id)
        ->and(json_encode($log->metadata))->not->toContain('digitación')
        ->and($log->description)->not->toContain('digitación');
});

test('spec 020 FR-024 R12: si la preparación no corrió, "Solicitar distribución" y el backfill tratan el descargue como sin distribución', function () {
    $confirmed = wd20anlConfirmed($this);
    Queue::fake();
    wd20anlAnnul($this, $this->s->subgestorLogistics, $confirmed)->assertOk();

    expect(wd20anlCurrent($this->s->reception))->toBeNull()
        ->and(UnloadReceptionResource::presentForPlant($this->s->reception->fresh(), $this->s->subgestorLogistics)['weight_distribution']['status'])->toBe('NOT_PREPARED');

    $this->actingAs($this->s->subgestorLogistics)->getJson('/api/admin/weight-distributions?tab=pending')->assertOk()
        ->assertJsonPath('data.0.needs_preparation', true);

    $this->artisan('weight-distributions:backfill', ['--actor' => $this->s->staff->id])->assertSuccessful();

    $current = wd20anlCurrent($this->s->reception);
    expect($current)->not->toBeNull()
        ->and($confirmed->fresh()->replaced_by_distribution_id)->toBe($current->id);

    $this->actingAs($this->s->subgestorLogistics)->postJson("/api/admin/unload-receptions/{$this->s->reception->uuid}/weight-distribution")
        ->assertOk()->assertJsonPath('data.uuid', $current->uuid);
});

test('spec 020 FR-025 (T058 A3): 403 si la organización transportadora está inactiva', function () {
    $confirmed = wd20anlConfirmed($this);
    $this->s->subgestor->forceFill(['is_active' => false])->save();

    wd20anlAnnul($this, $this->s->subgestorLogistics->fresh(), $confirmed)->assertForbidden();

    expect($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 FR-017 R3 (T058 A3): la receptora de una EXTERNAL recibe el 404 idéntico al de un uuid inexistente', function () {
    $external = $this->s->externalReception();
    $draft = $this->readiness->evaluate($external, $this->s->subgestorLogistics)['distribution'];
    $confirmed = WeightDistributionService::confirm($draft, $this->s->subgestorLogistics, 1);
    $reference = actorWithSeededRoles(['LOGÍSTICA'], $external->receiving_organization_id);

    $denied = wd20anlAnnul($this, $reference, $confirmed)->assertNotFound();
    $missing = wd20anlAnnul($this, $reference, fake()->uuid())->assertNotFound();

    expect($denied->json('message'))->toBe($missing->json('message'))
        ->and($confirmed->fresh()->annulled_at)->toBeNull();
});

test('spec 020 R2 (T058 A3): 403 a un usuario de la transportadora con .annul y .read cuyo rol no está en la transición CONFIRMED -> ANNULLED', function () {
    $confirmed = wd20anlConfirmed($this);
    $actor = $this->s->subgestorLogistics;
    expect($actor->hasPermission('weight_distributions.annul'))->toBeTrue()
        ->and($actor->hasPermission('weight_distributions.read'))->toBeTrue();

    $transitionIds = WorkflowTransition::query()->where('from_status_code', 'CONFIRMED')->where('to_status_code', 'ANNULLED')->pluck('id');
    WorkflowTransitionRole::query()->whereIn('workflow_transition_id', $transitionIds)
        ->where('role_id', Role::query()->where('code', 'LOGÍSTICA')->value('id'))
        ->delete();

    wd20anlAnnul($this, $actor, $confirmed)->assertForbidden();

    expect($confirmed->fresh()->annulled_at)->toBeNull()
        ->and(WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('new_status', 'ANNULLED')->exists())->toBeFalse();
});

test('spec 020 FR-025 R3 (T058 A3): el generador en autotransporte anula su AUTOMATIC y la nueva vuelve AUTOMATIC y confirmada', function () {
    $reception = $this->s->selfTransportReception();
    $automatic = $this->readiness->evaluate($reception)['distribution'];
    expect($automatic->mode)->toBe('AUTOMATIC')->and($automatic->statusCode())->toBe('CONFIRMED');
    $generator = actorWithSeededRoles(['LOGÍSTICA'], $reception->tenant_organization_id);

    wd20anlAnnul($this, $generator, $automatic)->assertOk()->assertJsonPath('data.status.code', 'ANNULLED');

    $current = wd20anlCurrent($reception);
    expect($current)->not->toBeNull()
        ->and($current->mode)->toBe('AUTOMATIC')
        ->and($current->statusCode())->toBe('CONFIRMED')
        ->and($automatic->fresh()->replaced_by_distribution_id)->toBe($current->id);
});
