<?php

use App\Models\Branch;
use App\Models\Locality;
use App\Models\Municipality;
use Illuminate\Support\Facades\DB;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US5, FR-013, FR-024, P6, contracts "Pendientes en el mapa", T100).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->s->confirmLocation($this->s->branchA, 4.7417, -74.0836);
    $this->s->withPendingLocation($this->s->branchB, 4.7069, -74.1146);
});

test('US5-1/P6: points con CONFIRMED y PENDING (punto sugerido) y without_location aparte', function () {
    $noLocation = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'name' => 'Sede Chía']);
    $request = $this->s->approvedRequest($this->s->generatorA, $noLocation, 'DIRECT', [['KG', 5]]);

    $data = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items/map')->assertOk()->json('data');
    $points = collect($data['points'])->keyBy('service_request_id');

    expect($points)->toHaveCount(2)
        ->and($points[$this->s->requestA->id])->toMatchArray([
            'branch_id' => $this->s->branchA->id, 'branch_name' => 'Sede A', 'latitude' => 4.7417, 'longitude' => -74.0836,
            'location_status' => 'CONFIRMED', 'unscheduled_items_count' => 1, 'is_exclusive_service' => false,
            'generator' => ['id' => $this->s->generatorA->id, 'legal_name' => $this->s->generatorA->legal_name],
        ])
        ->and($points[$this->s->requestB->id])->toMatchArray(['latitude' => 4.7069, 'location_status' => 'PENDING'])
        ->and($data['without_location'])->toBe([[
            'service_request_id' => $request->id, 'request_code' => $request->request_code, 'branch_id' => $noLocation->id,
            'branch_name' => 'Sede Chía', 'location_status' => 'NONE', 'can_confirm' => true,
        ]])
        ->and($data['truncated'])->toBeFalse()
        ->and($data['limit'])->toBe(1000);
});

test('FR-024: solo lo que la organización puede programar', function () {
    $subgestor = $this->actingAs($this->s->subgestorUser)->getJson('/api/admin/collection-routes/pending-items/map')->assertOk()->json('data');
    $ids = collect($subgestor['points'])->pluck('service_request_id')->merge(collect($subgestor['without_location'])->pluck('service_request_id'));

    expect($ids->sort()->values()->all())->toBe(collect([$this->s->requestC->id, $this->s->requestCDelegated->id])->sort()->values()->all())
        ->and(json_encode($subgestor))->not->toContain('4.7417');

    // Igual que pending-items (012): el Generador no programa, no ve nada.
    $generator = $this->actingAs($this->s->generatorAUser)->getJson('/api/admin/collection-routes/pending-items/map')->assertOk()->json('data');
    expect($generator['points'])->toBe([])->and($generator['without_location'])->toBe([]);
});

test('US5-3: filtros de departamento, municipio, localidad y búsqueda; truncated con más del límite', function () {
    $municipality = Municipality::factory()->create();
    $locality = Locality::factory()->create(['municipality_id' => $municipality->id]);
    $this->s->branchA->forceFill(['municipality_id' => $municipality->id, 'department_id' => $municipality->department_id, 'locality_id' => $locality->id])->save();

    foreach ([['municipality_id' => $municipality->id], ['department_id' => $municipality->department_id], ['locality_id' => $locality->id], ['search' => $this->s->requestA->request_code]] as $filter) {
        $points = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items/map?'.http_build_query($filter))->assertOk()->json('data.points');
        expect(collect($points)->pluck('service_request_id')->all())->toBe([$this->s->requestA->id]);
    }

    config(['services.geo.pending_map_limit' => 1]);
    $data = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items/map')->assertOk()->json('data');
    expect($data['truncated'])->toBeTrue()->and($data['points'])->toHaveCount(1);
});

test('contracts: pending-items suma branch.location y branch.suggested; service_request_ids[] ignora ids ajenos', function () {
    $rows = collect($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$this->s->requestA->id]['branch']['location'])->toBe(['status' => 'CONFIRMED', 'latitude' => 4.7417, 'longitude' => -74.0836])
        ->and($rows[$this->s->requestA->id]['branch'])->not->toHaveKey('suggested')
        ->and($rows[$this->s->requestB->id]['branch']['location'])->toBe(['status' => 'PENDING', 'latitude' => null, 'longitude' => null])
        ->and($rows[$this->s->requestB->id]['branch']['suggested'])->toBe(['latitude' => 4.7069, 'longitude' => -74.1146]);

    $filtered = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items?'.http_build_query(['service_request_ids' => [$this->s->requestA->id, $this->s->requestC->id]]))->assertOk()->json('data');
    expect(collect($filtered)->pluck('id')->all())->toBe([$this->s->requestA->id]);

    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items?'.http_build_query(['service_request_ids' => range(1, 201)]))
        ->assertStatus(422)->assertJsonValidationErrors('service_request_ids');
});

test('sin N+1: el número de consultas del mapa no crece con las pendientes', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items/map')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count();
    $before = $count();

    foreach (range(1, 5) as $i) {
        $this->s->approvedRequest($this->s->generatorA, Branch::factory()->create(['organization_id' => $this->s->generatorA->id]), 'DIRECT', [['KG', 5]]);
    }

    expect($count())->toBe($before);
});
