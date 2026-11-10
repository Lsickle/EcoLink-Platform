<?php

use App\Models\Branch;
use App\Models\Municipality;
use Illuminate\Support\Facades\DB;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US6-2, FR-006 B, contracts "GET /branches/location-review", T110).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id);
    $this->url = '/api/admin/branches/location-review';
});

test('scope=own: sedes de la organización, por defecto NONE y PENDING, con counts', function () {
    $pending = Branch::factory()->create(['organization_id' => $this->s->generatorA->id]);
    $this->s->withPendingLocation($pending, 4.7, -74.1);
    $confirmed = $this->s->confirmLocation(Branch::factory()->create(['organization_id' => $this->s->generatorA->id]), 4.7, -74.1);

    $response = $this->actingAs($this->admin)->getJson($this->url)->assertOk();
    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($this->s->branchA->id)->toContain($pending->id)->not->toContain($confirmed->id)->not->toContain($this->s->branchB->id)
        ->and($response->json('counts'))->toBe(['NONE' => 1, 'PENDING' => 1, 'CONFIRMED' => 1])
        ->and(collect($response->json('data'))->firstWhere('id', $pending->id))->toMatchArray([
            'location' => ['status' => 'PENDING', 'latitude' => null, 'longitude' => null],
            'can_confirm' => true, 'blocked_reason' => null,
        ])
        ->and(collect($response->json('data'))->firstWhere('id', $pending->id)['suggested'])->toMatchArray(['latitude' => 4.7, 'longitude' => -74.1, 'status' => 'FOUND']);

    $all = $this->actingAs($this->admin)->getJson($this->url.'?'.http_build_query(['status' => ['CONFIRMED']]))->json('data');
    expect(collect($all)->pluck('id')->all())->toBe([$confirmed->id]);
});

test('scope=schedulable: solo sedes de Generadores clientes que el actor puede confirmar; organization solo id y legal_name', function () {
    $this->s->confirmLocation($this->s->branchB, 4.7, -74.1);

    $data = $this->actingAs($this->s->gestorUser)->getJson($this->url.'?'.http_build_query(['scope' => 'schedulable', 'status' => ['NONE', 'PENDING', 'CONFIRMED']]))->assertOk()->json('data');
    $rows = collect($data)->keyBy('id');

    expect($rows->keys()->sort()->values()->all())->toBe(collect([$this->s->branchA->id, $this->s->branchB->id])->sort()->values()->all())
        ->and($rows[$this->s->branchA->id]['organization'])->toBe(['id' => $this->s->generatorA->id, 'legal_name' => $this->s->generatorA->legal_name])
        ->and($rows[$this->s->branchA->id]['pending_requests_count'])->toBe(1)
        ->and($rows[$this->s->branchB->id]['can_confirm'])->toBeFalse()
        ->and($rows[$this->s->branchB->id]['blocked_reason'])->toBe('LOCATION_CONFIRMED_BY_OWNER');

    $subgestor = $this->actingAs($this->s->subgestorUser)->getJson($this->url.'?scope=schedulable')->assertOk()->json('data');
    expect(collect($subgestor)->pluck('id')->all())->toBe([$this->s->branchC->id])
        ->and(collect($subgestor)->first()['pending_requests_count'])->toBe(2);
});

test('403: scope=schedulable sin transport_schedules.update; scope=own sin branches.read', function () {
    $this->actingAs(actorWithSeededRoles([], $this->s->gestor->id))->getJson($this->url.'?scope=schedulable')->assertForbidden();
    $this->actingAs(actorWithSeededRoles([], $this->s->gestor->id))->getJson($this->url)->assertForbidden();
});

test('filtros department_id, municipality_id, search; per_page ≤ 50; staff con organization_id', function () {
    $municipality = Municipality::factory()->create();
    $this->s->branchA->forceFill(['municipality_id' => $municipality->id, 'department_id' => $municipality->department_id, 'address' => 'Cra 7 # 72-41'])->save();
    Branch::factory()->create(['organization_id' => $this->s->generatorA->id]);

    foreach ([['municipality_id' => $municipality->id], ['department_id' => $municipality->department_id], ['search' => 'Cra 7']] as $filter) {
        expect(collect($this->actingAs($this->admin)->getJson($this->url.'?'.http_build_query($filter))->json('data'))->pluck('id')->all())->toBe([$this->s->branchA->id]);
    }

    $this->actingAs($this->admin)->getJson($this->url.'?per_page=51')->assertStatus(422);

    $staff = $this->actingAs($this->s->staffUser())->getJson($this->url.'?organization_id='.$this->s->generatorB->id)->assertOk()->json('data');
    expect(collect($staff)->pluck('id')->all())->toBe([$this->s->branchB->id]);
});

test('sin N+1', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->s->gestorUser)->getJson($this->url.'?scope=schedulable')->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $count();
    $before = $count();

    foreach (range(1, 4) as $i) {
        $this->s->approvedRequest($this->s->generatorA, Branch::factory()->create(['organization_id' => $this->s->generatorA->id]), 'DIRECT', [['KG', 5]]);
    }

    expect($count())->toBe($before);
});

test('hallazgo web 2026-11-10: facets de departamento y municipio sobre las sedes que el actor puede ver, sin aplicar los filtros', function () {
    $bogota = Municipality::factory()->create(['name' => 'Bogotá D.C.']);
    $chia = Municipality::factory()->create(['name' => 'Chía']);
    $ajeno = Municipality::factory()->create(['name' => 'Municipio Ajeno']);
    $this->s->branchA->forceFill(['municipality_id' => $bogota->id, 'department_id' => $bogota->department_id])->save();
    Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'municipality_id' => $chia->id, 'department_id' => null]);
    $this->s->branchB->forceFill(['municipality_id' => $ajeno->id, 'department_id' => $ajeno->department_id])->save();

    $facets = $this->actingAs($this->admin)->getJson($this->url.'?'.http_build_query(['municipality_id' => $bogota->id]))->assertOk()->json('facets');

    expect(collect($facets['municipalities'])->pluck('name')->all())->toBe(['Bogotá D.C.', 'Chía'])
        ->and($facets['municipalities'][0])->toBe(['id' => $bogota->id, 'name' => 'Bogotá D.C.', 'department_id' => $bogota->department_id])
        ->and(collect($facets['departments'])->pluck('id')->sort()->values()->all())->toBe(collect([$bogota->department_id, $chia->department_id])->unique()->sort()->values()->all())
        ->and(collect($facets['departments'])->pluck('id'))->not->toContain($ajeno->department_id);

    // LOGÍSTICA (sin geography.read) en scope=schedulable: solo las sedes que puede confirmar.
    $schedulable = $this->actingAs($this->s->gestorUser)->getJson($this->url.'?'.http_build_query(['scope' => 'schedulable']))->assertOk()->json('facets');
    expect(collect($schedulable['municipalities'])->pluck('name')->all())->toBe(['Bogotá D.C.', 'Municipio Ajeno']);

    $subgestor = $this->actingAs($this->s->subgestorUser)->getJson($this->url.'?'.http_build_query(['scope' => 'schedulable']))->assertOk()->json('facets');
    expect(collect($subgestor['municipalities'])->pluck('name'))->not->toContain('Bogotá D.C.')->not->toContain('Municipio Ajeno');
});

test('hallazgo D 2026-11-10: pending_requests_count solo cuenta solicitudes con residuos sin programar (criterio de pending-items)', function () {
    $second = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 50]]);
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $rows = collect($this->actingAs($this->s->gestorUser)->getJson($this->url.'?scope=schedulable')->assertOk()->json('data'))->keyBy('id');
    $pendingIds = collect($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items')->assertOk()->json('data'))
        ->filter(fn (array $row) => $row['branch']['id'] === $this->s->branchA->id)->pluck('id')->all();

    expect($pendingIds)->toBe([$second->id])
        ->and($rows[$this->s->branchA->id]['pending_requests_count'])->toBe(1);
});
