<?php

use App\Jobs\SuggestBranchLocationsJob;
use App\Models\Branch;
use App\Models\BranchGeolocationBatch;
use App\Models\Municipality;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\FakeGeocoder;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US6, FR-005, SC-006, research R3, T108).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create();
    Queue::fake();
});

function geoBatch(int $organizationId, int $total): BranchGeolocationBatch
{
    return BranchGeolocationBatch::query()->create(['organization_id' => $organizationId, 'total' => $total]);
}

function geoRunBatch(BranchGeolocationBatch $batch): void
{
    (new SuggestBranchLocationsJob($batch->id))->handle(app(BranchGeolocationService::class));
}

test('R3: bloques de hasta 40 con cursor last_branch_id y nuevo despacho al terminar el bloque', function () {
    $branches = Branch::factory()->count(45)->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80', 'municipality_id' => $this->municipality->id]);
    $batch = geoBatch($this->s->generatorA->id, 45);

    geoRunBatch($batch);

    $batch->refresh();
    expect($batch->processed)->toBe(40)
        ->and($batch->status)->toBe('RUNNING')
        ->and($batch->last_branch_id)->toBe($branches->sortBy('id')->values()[39]->id);
    Queue::assertPushedOn('geo-geocode', SuggestBranchLocationsJob::class);

    geoRunBatch($batch);
    $batch->refresh();
    expect($batch->processed)->toBe(45)->and($batch->status)->toBe('DONE')->and($batch->finished_at)->not->toBeNull();
});

test('contadores found, not_found, failed y cache_hits', function () {
    Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80', 'municipality_id' => $this->municipality->id]);
    Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80', 'municipality_id' => $this->municipality->id]);
    Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Vereda', 'municipality_id' => $this->municipality->id]);
    app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.7, -74.08, 'x')]);
    $batch = geoBatch($this->s->generatorA->id, 3);

    // La vereda no tiene resultado.
    $fake = new class extends FakeGeocoder
    {
        public function search(GeocodeQuery $query): array
        {
            return str_contains($query->address, 'Vereda') ? [] : [new GeocodeCandidate(4.7, -74.08, 'x')];
        }
    };
    $this->app->instance(FakeGeocoder::class, $fake);

    geoRunBatch($batch);

    expect($batch->fresh()->only(['found', 'not_found', 'failed', 'cache_hits', 'processed']))->toBe(['found' => 2, 'not_found' => 1, 'failed' => 0, 'cache_hits' => 1, 'processed' => 3]);
});

test('R3: 429/503 pausan el lote (PAUSED_RATE_LIMITED con mensaje) y se reanuda en 60 s', function () {
    Branch::factory()->count(2)->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80', 'municipality_id' => $this->municipality->id]);
    app(FakeGeocoder::class)->failWith('quota');
    $batch = geoBatch($this->s->generatorA->id, 2);

    geoRunBatch($batch);

    $batch->refresh();
    expect($batch->status)->toBe('PAUSED_RATE_LIMITED')
        ->and($batch->message)->toContain('60 s')
        ->and($batch->processed)->toBe(0);
    Queue::assertPushed(SuggestBranchLocationsJob::class, fn ($job) => $job->delay !== null);
});

test('configuración del job: un solo hilo por lote, timeout 75, 3 intentos, cola geo', function () {
    $job = new SuggestBranchLocationsJob(5);

    expect($job)->toBeInstanceOf(ShouldBeUniqueUntilProcessing::class)
        ->and($job->uniqueId())->toBe('5')
        ->and($job->timeout)->toBe(75)
        ->and($job->tries)->toBe(3)
        ->and($job->queue)->toBe('geo-geocode');
});

test('SC-006/US6-3: el lote nunca deja una sede CONFIRMED', function () {
    $branches = Branch::factory()->count(4)->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80', 'municipality_id' => $this->municipality->id]);
    $batch = geoBatch($this->s->generatorA->id, 4);

    geoRunBatch($batch);

    expect(Branch::query()->whereIn('id', $branches->pluck('id'))->where('location_status', 'CONFIRMED')->count())->toBe(0)
        ->and(Branch::query()->whereIn('id', $branches->pluck('id'))->whereNotNull('location_confirmed_at')->count())->toBe(0);
});
