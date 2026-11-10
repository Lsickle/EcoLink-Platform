<?php

use App\Jobs\SuggestBranchLocationJob;
use App\Models\Branch;
use App\Models\Municipality;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\FakeGeocoder;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (SC-006, FR-005, T054): ningún camino automático deja una sede
// CONFIRMED. Solo `confirm` y `POST /branches` con `location`, con un usuario.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create();
    app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.70, -74.08, 'Exacto')]);
});

test('SC-006: sugerencia individual, job y cambio de dirección nunca confirman', function () {
    $branches = Branch::factory()->count(3)->create(['organization_id' => $this->s->generatorA->id, 'municipality_id' => $this->municipality->id, 'address' => 'Cl 80']);
    $service = app(BranchGeolocationService::class);

    $service->suggest($branches[0], $this->s->generatorAUser, 0);
    (new SuggestBranchLocationJob($branches[1]->id))->handle($service);

    $this->s->confirmLocation($branches[2], 4.70, -74.08);
    $service->resetForAddressChange($branches[2]->fresh());
    (new SuggestBranchLocationJob($branches[2]->id))->handle($service);

    expect(Branch::query()->whereIn('id', $branches->pluck('id'))->pluck('location_status')->unique()->values()->all())->toBe(['PENDING']);
});

test('SC-006: aunque la sugerencia coincida exactamente con la dirección, queda por confirmar', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'municipality_id' => $this->municipality->id, 'address' => 'Cl 80']);

    (new SuggestBranchLocationJob($branch->id))->handle(app(BranchGeolocationService::class));
    (new SuggestBranchLocationJob($branch->id))->handle(app(BranchGeolocationService::class));

    expect($branch->fresh()->location_status)->toBe('PENDING')
        ->and($branch->fresh()->location_confirmed_at)->toBeNull();
});
