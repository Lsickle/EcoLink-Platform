<?php

use App\Jobs\PrepareWeightDistribution;
use App\Models\Conciliation;
use App\Models\Organization;
use App\Models\SecurityLog;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Database\Seeders\ConciliationStatusSeeder;
use Database\Seeders\ConciliationWorkflowSeeder;
use Database\Seeders\WeightDistributionStatusSeeder;
use Database\Seeders\WeightDistributionWorkflowSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US3, T022; research R4, FR-024, Clarification 20): el cierre del
// descargue y el acuerdo de la conciliación solo despachan el job
// `PrepareWeightDistribution` después del commit; la preparación nunca corre
// dentro de esas transacciones, y un fallo no las revierte.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
});

/** Flujo real de la 015: solo A con 100 kg, recibido = declarado (dentro de tolerancia), firmado y CLOSED. */
function wd20hkCloseRealUnload($test): UnloadReception
{
    $u = UnloadReceptionScenario::make($test);
    foreach ([ConciliationStatusSeeder::class, ConciliationWorkflowSeeder::class, WeightDistributionStatusSeeder::class, WeightDistributionWorkflowSeeder::class] as $seeder) {
        $test->seed($seeder);
    }

    $u->loadOnlyA(100);

    return $u->unloadStop($u->m->unload);
}

function wd20hkOpen($test, User $actor, UnloadReceptionGroup $group, array $extra = []): Conciliation
{
    $response = $test->actingAs($actor)->post('/api/admin/conciliations', [
        'unload_reception_group_id' => $group->id,
        'quantity_kg' => '95',
        'reason' => 'Propuesta inicial',
        ...$extra,
    ], ['Accept' => 'application/json'])->assertCreated();

    return Conciliation::query()->where('uuid', $response->json('data.uuid'))->sole();
}

function wd20hkAccept($test, User $actor, Conciliation $conciliation): void
{
    $test->actingAs($actor)->postJson("/api/admin/conciliations/{$conciliation->uuid}/accept", [
        'proposal_uuid' => $conciliation->fresh()->pendingProposal()->sole()->uuid,
    ])->assertOk();
}

test('spec 020 FR-024: completeStop() despacha PrepareWeightDistribution después del commit, sin preparar dentro del cierre', function () {
    Queue::fake();

    $reception = wd20hkCloseRealUnload($this);

    Queue::assertPushed(PrepareWeightDistribution::class, fn (PrepareWeightDistribution $job) => $job->receptionId === $reception->id);
    expect($reception->isClosed())->toBeTrue()
        ->and(WeightDistribution::query()->where('unload_reception_id', $reception->id)->exists())->toBeFalse();
});

test('spec 020 R4: al ejecutar el job tras el cierre se crea la distribución (todos los grupos con base)', function () {
    $reception = wd20hkCloseRealUnload($this);

    $distribution = WeightDistribution::query()->where('unload_reception_id', $reception->id)->sole();
    expect($distribution->groups()->count())->toBe($reception->groups()->count());
});

test('spec 020 FR-024: si la preparación falla, el cierre queda hecho, sin distribución, y se registra WEIGHT_DISTRIBUTION_PREPARE_FAILED', function () {
    $this->mock(WeightDistributionReadiness::class)->shouldReceive('evaluate')->andThrow(new RuntimeException('dato personal 3001234567'));

    $reception = wd20hkCloseRealUnload($this);

    expect($reception->fresh()->isClosed())->toBeTrue()
        ->and(WeightDistribution::query()->count())->toBe(0);

    $log = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_PREPARE_FAILED')->sole();
    expect($log->result)->toBe('FAILURE')
        ->and($log->metadata['unload_reception_id'])->toBe($reception->id)
        ->and(json_encode($log->metadata).$log->description)->not->toContain('3001234567');
});

describe('acuerdo de la conciliación', function () {
    beforeEach(function () {
        $this->s = WeightDistributionScenario::make($this);
    });

    test('spec 020 FR-024: accept() despacha el job al acordar y la distribución queda creada', function () {
        $variant = $this->s->outOfToleranceReception();
        $conciliation = wd20hkOpen($this, $this->s->subgestorLogistics, $variant['outOfTolerance']);

        Queue::fake();
        wd20hkAccept($this, $this->s->receiverOperations, $conciliation);
        Queue::assertPushed(PrepareWeightDistribution::class, fn (PrepareWeightDistribution $job) => $job->receptionId === $variant['reception']->id);
        expect(WeightDistribution::query()->count())->toBe(0);
    });

    test('spec 020 R4: con el job real, el acuerdo deja la distribución SUBGESTOR por distribuir con la base acordada', function () {
        $variant = $this->s->outOfToleranceReception();
        $conciliation = wd20hkOpen($this, $this->s->subgestorLogistics, $variant['outOfTolerance']);

        wd20hkAccept($this, $this->s->receiverOperations, $conciliation);

        $distribution = WeightDistribution::query()->where('unload_reception_id', $variant['reception']->id)->sole();
        expect($distribution->mode)->toBe('SUBGESTOR')
            ->and($distribution->statusCode())->toBe('DRAFT')
            ->and($distribution->created_by_trigger_user_id)->toBe($this->s->receiverOperations->id)
            ->and((string) $distribution->groups()->where('unload_reception_group_id', $variant['outOfTolerance']->id)->value('base_kg'))->toBe('95.000');
    });

    test('spec 020 FR-002: con otra conciliación aún pendiente, el job no crea nada', function () {
        $variant = $this->s->outOfToleranceReception();
        $this->s->group($variant['reception'], Treatment::factory()->create(['name' => 'C Otro']), $this->s->receiver, '45.000', ['Y1' => [1, 3, '50.000']]);
        $conciliation = wd20hkOpen($this, $this->s->subgestorLogistics, $variant['outOfTolerance']);

        wd20hkAccept($this, $this->s->receiverOperations, $conciliation);

        expect($conciliation->fresh()->isAgreed())->toBeTrue()
            ->and(WeightDistribution::query()->count())->toBe(0);
    });

    test('spec 020 FR-024: registerSingleParty() despacha el job y la distribución queda creada', function () {
        $external = $this->s->externalReception();
        $group = $this->s->group($external, $this->s->treatmentB, Organization::query()->findOrFail($external->receiving_organization_id), '45.000', ['S1' => [2, 3, '50.000']]);

        Queue::fake();
        wd20hkOpen($this, $this->s->subgestorLogistics, $group, ['evidence' => [UploadedFile::fake()->create('acta.pdf', 50, 'application/pdf')]]);
        Queue::assertPushed(PrepareWeightDistribution::class, fn (PrepareWeightDistribution $job) => $job->receptionId === $external->id);

        (new PrepareWeightDistribution($external->id, $this->s->subgestorLogistics->id))->handle(app(WeightDistributionReadiness::class));
        expect(WeightDistribution::query()->where('unload_reception_id', $external->id)->sole()->mode)->toBe('SUBGESTOR');
    });

    test('spec 020 FR-024: si la preparación falla, el acuerdo queda hecho y sin distribución', function () {
        $variant = $this->s->outOfToleranceReception();
        $conciliation = wd20hkOpen($this, $this->s->subgestorLogistics, $variant['outOfTolerance']);
        $this->mock(WeightDistributionReadiness::class)->shouldReceive('evaluate')->andThrow(new RuntimeException('boom'));

        wd20hkAccept($this, $this->s->receiverOperations, $conciliation);

        expect($conciliation->fresh()->isAgreed())->toBeTrue()
            ->and(WeightDistribution::query()->count())->toBe(0)
            ->and(SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_PREPARE_FAILED')->count())->toBe(1);
    });

    test('spec 020 R4: el job es idempotente, va después del commit y reintenta 3 veces con backoff', function () {
        $job = new PrepareWeightDistribution($this->s->reception->id, $this->s->subgestorLogistics->id);

        $job->handle(app(WeightDistributionReadiness::class));
        $job->handle(app(WeightDistributionReadiness::class));

        expect(WeightDistribution::query()->where('unload_reception_id', $this->s->reception->id)->count())->toBe(1)
            ->and($job->tries)->toBe(3)
            ->and($job->backoff)->not->toBeEmpty()
            ->and($job->afterCommit)->toBeTrue();
    });

    test('spec 020 R4: el job ignora una recepción o un usuario que ya no existen', function () {
        (new PrepareWeightDistribution(999999, 999999))->handle(app(WeightDistributionReadiness::class));

        expect(WeightDistribution::query()->count())->toBe(0);
    });
});
