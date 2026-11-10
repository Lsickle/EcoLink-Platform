<?php

use App\Models\Branch;
use App\Models\BranchType;
use App\Models\Locality;
use App\Models\Municipality;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\FakeGeocoder;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (FR-004, FR-007, P5, T072, M3): hallazgos de /code-review del
// 2026-11-10 sobre la ubicación de sedes.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create(['name' => 'Bogotá D.C.']);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id);
});

/** Centro de Bogotá que devuelve el buscador simulado para el municipio. */
function geoFakeMunicipalityCenter(): FakeGeocoder
{
    return app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.7110, -74.0721, 'Bogotá D.C.')]);
}

test('FR-004/T072: cambiar la dirección de una sede CONFIRMED invalida los km CALCULATED de sus recorridos activos y marca BRANCH_LOCATION_CHANGED', function () {
    $this->s->withConfirmedLocations();
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    [$pickup, $unload] = RouteKmHelpers::stops($route);
    expect($pickup->leg_km_source)->toBe('CALCULATED')->and($unload->leg_km_source)->toBe('CALCULATED');
    $version = $route->fresh()->version;

    $this->actingAs($this->admin)->putJson("/api/admin/branches/{$this->s->branchA->id}", ['address' => 'Cl 100 # 15-20'])
        ->assertOk()->assertJsonPath('location_reset', true);

    [$pickup, $unload] = RouteKmHelpers::stops($route);
    $fresh = $route->fresh();

    expect($pickup->leg_km)->toBeNull()
        ->and($pickup->leg_km_source)->toBeNull()
        ->and($unload->leg_km)->toBeNull()
        ->and($fresh->return_leg_km)->not->toBeNull()
        ->and($fresh->km_is_partial)->toBeTrue()
        ->and($fresh->km_calc_status)->toBe('PARTIAL')
        ->and($fresh->version)->toBe($version)
        ->and($fresh->branch_location_changed_at)->not->toBeNull();

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');
    expect(collect($view['warnings'])->pluck('code'))->toContain('BRANCH_LOCATION_CHANGED');
});

test('FR-004: cambiar la dirección de una sede que no estaba CONFIRMED no toca los recorridos', function () {
    $this->s->withConfirmedLocations();
    $this->s->withPendingLocation($this->s->branchA);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $this->actingAs($this->admin)->putJson("/api/admin/branches/{$this->s->branchA->id}", ['address' => 'Cl 100 # 15-20'])->assertOk();

    expect($route->fresh()->branch_location_changed_at)->toBeNull();
});

test('FR-004: cambiar solo la localidad no devuelve la sede a PENDING', function () {
    $branch = $this->s->branchA;
    $locality = Locality::factory()->create(['municipality_id' => $this->municipality->id]);
    $other = Locality::factory()->create(['municipality_id' => $this->municipality->id]);
    $branch->forceFill([
        'municipality_id' => $this->municipality->id, 'department_id' => $this->municipality->department_id,
        'country_id' => $this->municipality->department->country_id, 'locality_id' => $locality->id, 'address' => 'Cl 80 # 70-15',
    ])->save();
    $this->s->confirmLocation($branch, 4.69, -74.08);

    $this->actingAs($this->admin)->putJson("/api/admin/branches/{$branch->id}", ['locality_id' => $other->id])
        ->assertOk()->assertJsonPath('location_reset', false);

    expect($branch->fresh()->location_status)->toBe('CONFIRMED')
        ->and($branch->fresh()->locality_id)->toBe($other->id);
});

test('FR-004: un espacio de más en la dirección no cuenta como cambio de dirección', function () {
    $branch = $this->s->branchA;
    $branch->forceFill(['address' => 'Cl 80 # 70-15'])->save();
    $this->s->confirmLocation($branch, 4.69, -74.08);

    $this->actingAs($this->admin)->putJson("/api/admin/branches/{$branch->id}", ['address' => 'Cl 80 # 70-15 '])
        ->assertOk()->assertJsonPath('location_reset', false);

    expect($branch->fresh()->location_status)->toBe('CONFIRMED');
});

/** Sede de A en Bogotá, sin el centro del municipio en caché. */
function geoBranchWithoutCenter($test): Branch
{
    $test->s->branchA->forceFill(['address' => 'Cl 80 # 70-15', 'municipality_id' => $test->municipality->id, 'department_id' => $test->municipality->department_id])->save();
    Cache::forget(BranchGeolocationService::municipalityCacheKey($test->municipality->id));

    return $test->s->branchA->fresh();
}

test('FR-007/P5: confirmar sin el centro en caché lo busca; un punto cercano no advierte y el centro queda en caché', function () {
    $branch = geoBranchWithoutCenter($this);
    $fake = geoFakeMunicipalityCenter();

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$branch->id}/location/confirm", [
        'expected_location_version' => 0, 'latitude' => 4.70, 'longitude' => -74.08,
    ])->assertOk()->assertJsonPath('data.location.status', 'CONFIRMED');

    expect($fake->queries)->toHaveCount(1)
        ->and($fake->queries[0]->address)->toBeNull()
        ->and(Cache::get(BranchGeolocationService::municipalityCacheKey($this->municipality->id)))->toBe(['latitude' => 4.711, 'longitude' => -74.0721]);
});

test('FR-007/P5: confirmar sin el centro en caché detecta FAR_FROM_MUNICIPALITY a 300 km', function () {
    $branch = geoBranchWithoutCenter($this);
    geoFakeMunicipalityCenter();

    $response = $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$branch->id}/location/confirm", [
        'expected_location_version' => 0, 'latitude' => 7.41, 'longitude' => -74.0721,
    ])->assertStatus(422);

    $far = collect($response->json('location.warnings'))->firstWhere('code', 'FAR_FROM_MUNICIPALITY');
    expect($far)->not->toBeNull()
        ->and($far['distance_km'])->toBeGreaterThan(290)->toBeLessThan(310)
        ->and(collect($response->json('location.warnings'))->pluck('code'))->not->toContain('MUNICIPALITY_DISTANCE_UNVERIFIED');
});

test('FR-007/P5: con el buscador caído u ocupado se mantiene MUNICIPALITY_DISTANCE_UNVERIFIED, sin 503, y se acepta', function (string $mode) {
    $branch = geoBranchWithoutCenter($this);
    app(FakeGeocoder::class)->failWith($mode);
    $url = "/api/admin/branches/{$branch->id}/location/confirm";

    $response = $this->actingAs($this->s->generatorAUser)->postJson($url, ['expected_location_version' => 0, 'latitude' => 4.70, 'longitude' => -74.08])
        ->assertStatus(422);
    expect(collect($response->json('location.warnings'))->pluck('code')->all())->toBe(['MUNICIPALITY_DISTANCE_UNVERIFIED']);

    $this->actingAs($this->s->generatorAUser)->postJson($url, ['expected_location_version' => 0, 'latitude' => 4.70, 'longitude' => -74.08, 'acknowledge_warnings' => true])
        ->assertOk();
})->with(['unavailable', 'quota']);

test('FR-007/P5: POST /branches con location también busca el centro del municipio', function () {
    geoFakeMunicipalityCenter();
    Cache::forget(BranchGeolocationService::municipalityCacheKey($this->municipality->id));
    $payload = [
        'branch_type_id' => BranchType::factory()->create()->id,
        'name' => 'Sede Norte',
        'country_id' => $this->municipality->department->country_id,
        'department_id' => $this->municipality->department_id,
        'municipality_id' => $this->municipality->id,
        'address' => 'Cl 80 # 70-15',
    ];

    $this->actingAs($this->admin)->postJson('/api/admin/branches', [...$payload, 'location' => ['latitude' => 7.41, 'longitude' => -74.0721]])
        ->assertStatus(422)->assertJsonPath('location.warnings.0.code', 'FAR_FROM_MUNICIPALITY');

    $this->actingAs($this->admin)->postJson('/api/admin/branches', [...$payload, 'location' => ['latitude' => 4.70, 'longitude' => -74.08]])
        ->assertCreated()->assertJsonPath('branch.location.status', 'CONFIRMED');
});
