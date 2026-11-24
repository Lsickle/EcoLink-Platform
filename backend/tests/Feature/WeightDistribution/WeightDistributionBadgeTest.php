<?php

use App\Http\Resources\UnloadReceptionResource;
use App\Models\UnloadReception;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use App\Services\WeightDistribution\WeightDistributionService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US4, T039; contracts §7, FR-023): estado de la distribución en
// la recepción (spec 015) y en la conciliación (spec 019).

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
});

function wd20bPlant($test, $actor, UnloadReception $reception): array
{
    return UnloadReceptionResource::presentForPlant($reception->fresh(), $actor);
}

test('spec 020 contracts §7: la recepción expone su uuid y el estado PENDING → DRAFT → CONFIRMED con modo y enlace', function () {
    $distribution = app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];
    $actor = $this->s->subgestorLogistics;

    $plant = wd20bPlant($this, $actor, $this->s->reception);
    expect($plant['uuid'])->toBe($this->s->reception->uuid)
        ->and($plant['weight_distribution'])->toBe(['status' => 'PENDING', 'mode' => 'SUBGESTOR', 'uuid' => $distribution->uuid, 'can_request' => false])
        ->and(UnloadReceptionResource::present($this->s->reception->fresh(), $actor)['weight_distribution']['status'])->toBe('PENDING')
        ->and(UnloadReceptionResource::present($this->s->reception->fresh(), $actor)['uuid'])->toBe($this->s->reception->uuid)
        ->and(UnloadReceptionResource::presentForCarrierList($this->s->reception->fresh(), $actor)['weight_distribution']['uuid'])->toBe($distribution->uuid);

    WeightDistributionService::saveDraft($distribution, $actor, 1, array_map(fn (array $cell) => $cell['quantity_kg'], WeightDistributionMatrix::for($distribution)->cells()));
    expect(wd20bPlant($this, $actor, $this->s->reception)['weight_distribution']['status'])->toBe('DRAFT');

    WeightDistributionService::confirm($distribution, $actor, 2);
    expect(wd20bPlant($this, $this->s->receiverLogistics, $this->s->reception)['weight_distribution'])
        ->toBe(['status' => 'CONFIRMED', 'mode' => 'SUBGESTOR', 'uuid' => $distribution->uuid, 'can_request' => false]);
});

test('spec 020 contracts §7 FR-024: con base y sin distribución, NOT_PREPARED con can_request solo para la transportadora', function () {
    $ready = $this->s->outOfToleranceReception();
    $this->s->conciliation($ready['outOfTolerance'], '92.000');

    expect(wd20bPlant($this, $this->s->subgestorLogistics, $ready['reception'])['weight_distribution'])
        ->toBe(['status' => 'NOT_PREPARED', 'mode' => null, 'uuid' => null, 'can_request' => true])
        ->and(wd20bPlant($this, $this->s->receiverLogistics, $ready['reception'])['weight_distribution']['can_request'])->toBeFalse()
        ->and(wd20bPlant($this, $this->s->staff, $ready['reception'])['weight_distribution']['can_request'])->toBeFalse();
});

test('spec 020 contracts §7: conciliación pendiente → AWAITING_CONCILIATION; sin cerrar → null', function () {
    $awaiting = $this->s->outOfToleranceReception();
    $this->s->conciliation($awaiting['outOfTolerance']);

    expect(wd20bPlant($this, $this->s->subgestorLogistics, $awaiting['reception'])['weight_distribution'])
        ->toBe(['status' => 'AWAITING_CONCILIATION', 'mode' => null, 'uuid' => null, 'can_request' => false]);

    $noConciliation = $this->s->outOfToleranceReception();
    expect(wd20bPlant($this, $this->s->subgestorLogistics, $noConciliation['reception'])['weight_distribution']['status'])->toBe('AWAITING_CONCILIATION');

    $open = $this->s->openReception();
    expect(UnloadReceptionResource::presentForCarrierList($open->fresh(), $this->s->subgestorLogistics)['weight_distribution'])->toBeNull();
});

test('spec 020 contracts §7 H7: sin weight_distributions.read, solo el estado', function () {
    app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics);

    expect(UnloadReceptionResource::present($this->s->reception->fresh(), $this->s->subgestorDriver)['weight_distribution'])->toBe(['status' => 'PENDING']);
});

test('spec 020 contracts §7: la automática muestra CONFIRMED con modo AUTOMATIC', function () {
    $reception = $this->s->plainCarrierReception();
    $distribution = app(WeightDistributionReadiness::class)->evaluate($reception)['distribution'];
    $carrier = actorWithSeededRoles(['LOGÍSTICA'], $reception->tenant_organization_id);

    expect(wd20bPlant($this, $carrier, $reception)['weight_distribution'])
        ->toBe(['status' => 'CONFIRMED', 'mode' => 'AUTOMATIC', 'uuid' => $distribution->uuid, 'can_request' => false]);
});

test('spec 020 contracts §7: la conciliación trae el estado de la distribución de su descargue', function () {
    $awaiting = $this->s->outOfToleranceReception();
    $open = $this->s->conciliation($awaiting['outOfTolerance']);

    $this->actingAs($this->s->subgestorLogistics)->getJson("/api/admin/conciliations/{$open->uuid}")->assertOk()
        ->assertJsonPath('data.weight_distribution', ['status' => 'AWAITING_CONCILIATION', 'mode' => null, 'uuid' => null, 'can_request' => false]);

    $agreed = $this->s->outOfToleranceReception();
    $conciliation = $this->s->conciliation($agreed['outOfTolerance'], '92.000');
    $distribution = app(WeightDistributionReadiness::class)->evaluate($agreed['reception'], $this->s->subgestorLogistics)['distribution'];

    $this->actingAs($this->s->receiverLogistics)->getJson("/api/admin/conciliations/{$conciliation->uuid}")->assertOk()
        ->assertJsonPath('data.weight_distribution', ['status' => 'PENDING', 'mode' => 'SUBGESTOR', 'uuid' => $distribution->uuid, 'can_request' => false]);
});

test('spec 020 contracts §7: sin N+1 en los listados de recepciones', function () {
    $readiness = app(WeightDistributionReadiness::class);
    $count = function (Collection $receptions): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        UnloadReceptionResource::presentCarrierList($receptions, $this->s->subgestorLogistics);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $addReception = function () use ($readiness): int {
        $extra = $this->s->outOfToleranceReception();
        $this->s->conciliation($extra['outOfTolerance'], '92.000');
        $readiness->evaluate($extra['reception'], $this->s->subgestorLogistics);

        return $extra['reception']->id;
    };

    $readiness->evaluate($this->s->reception, $this->s->subgestorLogistics);
    $ids = [$this->s->reception->id, $addReception()];
    $count(UnloadReception::query()->whereKey($ids)->get());
    $base = $count(UnloadReception::query()->whereKey($ids)->get());

    foreach (range(1, 3) as $ignored) {
        $ids[] = $addReception();
    }

    expect($count(UnloadReception::query()->whereKey($ids)->get()))->toBe($base);
});
