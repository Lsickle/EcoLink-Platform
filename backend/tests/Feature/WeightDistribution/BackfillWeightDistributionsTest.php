<?php

use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Support\Facades\Notification;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US3, T023; research R12, FR-024): `weight-distributions:backfill
// --actor=` prepara las distribuciones que faltan de las recepciones CLOSED
// (anteriores al despliegue o cuyo job falló). Idempotente.

beforeEach(function () {
    Notification::fake();
    $this->s = WeightDistributionScenario::make($this);
});

test('spec 020 R12: sin --actor, o con un usuario inexistente, falla sin crear nada', function () {
    $this->artisan('weight-distributions:backfill')->assertFailed();
    $this->artisan('weight-distributions:backfill', ['--actor' => 999999])->assertFailed();

    expect(WeightDistribution::query()->count())->toBe(0);
});

test('spec 020 R12: crea las faltantes de recepciones CLOSED con base, sin tocar las existentes ni las no listas', function () {
    $existing = app(WeightDistributionReadiness::class)->evaluate($this->s->externalReception())['distribution'];
    $automatic = $this->s->plainCarrierReception();
    $open = $this->s->openReception();
    $awaiting = $this->s->outOfToleranceReception()['reception'];
    $before = $existing->fresh()->only(['version', 'structure_hash', 'updated_at', 'draft_saved_at']);

    $this->artisan('weight-distributions:backfill', ['--actor' => $this->s->staff->id])->assertSuccessful();

    $byReception = WeightDistribution::query()->get()->keyBy('unload_reception_id');

    expect($byReception)->toHaveKeys([$this->s->reception->id, $automatic->id, $existing->unload_reception_id])
        ->and($byReception)->not->toHaveKey($open->id)
        ->and($byReception)->not->toHaveKey($awaiting->id)
        ->and($byReception[$this->s->reception->id]->mode)->toBe('SUBGESTOR')
        ->and($byReception[$this->s->reception->id]->created_by_trigger_user_id)->toBe($this->s->staff->id)
        ->and($byReception[$automatic->id]->statusCode())->toBe('CONFIRMED')
        ->and($existing->fresh()->only(['version', 'structure_hash', 'updated_at', 'draft_saved_at']))->toEqual($before);
});

test('spec 020 R12: es idempotente', function () {
    $this->artisan('weight-distributions:backfill', ['--actor' => $this->s->staff->id])->assertSuccessful();
    $count = WeightDistribution::query()->count();

    $this->artisan('weight-distributions:backfill', ['--actor' => $this->s->staff->id])->assertSuccessful();

    expect(WeightDistribution::query()->count())->toBe($count)->and($count)->toBeGreaterThan(0);
});

test('spec 020 R12 T048: una recepción que ya tiene distribución (created=false con distribución) cuenta como ya existente, no como sin base', function () {
    $existing = app(WeightDistributionReadiness::class)->evaluate($this->s->externalReception())['distribution'];
    $this->s->openReception();

    $this->mock(WeightDistributionReadiness::class)
        ->shouldReceive('evaluate')->once()->andReturn(['distribution' => $existing, 'created' => false])
        ->shouldReceive('evaluate')->andReturn(['distribution' => null, 'created' => false]);

    $this->artisan('weight-distributions:backfill', ['--actor' => $this->s->staff->id])
        ->expectsOutput('Distribuciones creadas: 0')
        ->expectsOutput('Ya existentes: 1')
        ->expectsOutputToContain('Descargues todavía sin base: ')
        ->assertSuccessful();
});
