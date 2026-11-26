<?php

use App\Jobs\PrepareCertificates;
use App\Models\Certificate;
use App\Models\SecurityLog;
use App\Models\WeightDistribution;
use App\Services\Certificates\CertificateReadiness;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CertificateScenario;

// Spec 021 (T011; research R2): la confirmación de una distribución
// (manual o automática) despacha `PrepareCertificates` después del commit;
// un fallo del job no revierte la confirmación; el backfill crea lo que
// falta.

beforeEach(function () {
    Notification::fake();
    $this->s = CertificateScenario::make($this);
});

test('spec 021 R2: WeightDistributionService::confirm() despacha PrepareCertificates después del commit', function () {
    $case = $this->s->chainCase(confirm: false);
    Queue::fake();

    $confirmed = WeightDistributionService::confirm($case['distribution'], $this->s->subgestorAdmin, $case['distribution']->version);

    Queue::assertPushed(PrepareCertificates::class, fn (PrepareCertificates $job) => $job->distributionId === $confirmed->id
        && $job->triggerUserId === $this->s->subgestorAdmin->id);
});

test('spec 021 R2: si la confirmación se revierte, no despacha nada', function () {
    $case = $this->s->chainCase(confirm: false);
    Queue::fake();

    try {
        DB::transaction(function () use ($case) {
            WeightDistributionService::confirm($case['distribution'], $this->s->subgestorAdmin, $case['distribution']->version);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Queue::assertNotPushed(PrepareCertificates::class);
});

test('spec 021 R2: la confirmación automática de WeightDistributionReadiness despacha PrepareCertificates', function () {
    $reception = $this->s->w->plainCarrierReception();
    Queue::fake();

    $distribution = app(WeightDistributionReadiness::class)->evaluate($reception, $this->s->staff)['distribution'];

    expect($distribution->mode)->toBe(WeightDistribution::MODE_AUTOMATIC);
    Queue::assertPushed(PrepareCertificates::class, fn (PrepareCertificates $job) => $job->distributionId === $distribution->id);
});

test('spec 021 R2: al correr el job tras la confirmación se crea el borrador', function () {
    $case = $this->s->chainCase(confirm: false);

    WeightDistributionService::confirm($case['distribution'], $this->s->subgestorAdmin, $case['distribution']->version);

    $certificate = Certificate::query()->where('service_request_id', $case['request']->id)->sole();

    expect($certificate->isDraft())->toBeTrue()
        ->and($certificate->subgestor_organization_id)->toBe($this->s->subgestor->id);
});

test('spec 021 R2: un fallo del job no revierte la confirmación y audita CERTIFICATE_PREPARE_FAILED sin el mensaje', function () {
    $case = $this->s->chainCase(confirm: false);
    $this->mock(CertificateReadiness::class)->shouldReceive('evaluateDistribution')->andThrow(new RuntimeException('dato personal'));

    $confirmed = WeightDistributionService::confirm($case['distribution'], $this->s->subgestorAdmin, $case['distribution']->version);

    $log = SecurityLog::query()->where('event_type', 'CERTIFICATE_PREPARE_FAILED')->sole();

    expect($confirmed->fresh()->isConfirmed())->toBeTrue()
        ->and(Certificate::query()->where('service_request_id', $case['request']->id)->exists())->toBeFalse()
        ->and($log->result)->toBe('FAILURE')
        ->and($log->metadata['weight_distribution_id'])->toBe($confirmed->id)
        ->and(json_encode($log->metadata).$log->description)->not->toContain('dato personal');
});

test('spec 021 R2: el job sobre una distribución inexistente no hace nada', function () {
    (new PrepareCertificates(999999, null))->handle(app(CertificateReadiness::class));

    expect(Certificate::query()->count())->toBe(0);
});

test('spec 021 R14: certificates:backfill sin --actor o con un usuario inexistente falla sin crear nada', function () {
    $this->artisan('certificates:backfill')->assertFailed();
    $this->artisan('certificates:backfill', ['--actor' => 999999])->assertFailed();

    expect(Certificate::query()->count())->toBe(0);
});

test('spec 021 R14: certificates:backfill crea los faltantes y es idempotente', function () {
    $zero = $this->s->zeroKgCase(allZero: true);
    $pending = $this->s->directCase(withRemainder: false);

    $this->artisan('certificates:backfill', ['--actor' => $this->s->staff->id])->assertSuccessful();

    $requests = Certificate::query()->pluck('service_request_id')->all();

    expect($requests)->toContain($this->s->direct['request']->id, $this->s->chain['request']->id, $this->s->twoGestors['request']->id)
        ->and($requests)->not->toContain($zero['request']->id, $pending['request']->id)
        ->and(Certificate::query()->where('service_request_id', $this->s->twoGestors['request']->id)->count())->toBe(2);

    $count = Certificate::query()->count();
    $this->artisan('certificates:backfill', ['--actor' => $this->s->staff->id])->assertSuccessful();

    expect(Certificate::query()->count())->toBe($count);
});
