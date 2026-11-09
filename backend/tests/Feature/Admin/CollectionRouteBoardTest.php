<?php

use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US2 (FR-005, FR-012, SC-002, T035/T038): tablero del día por vehículo.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->date = now()->addDay()->toDateString();
});

function cbBoard($test, ?string $date = null)
{
    return $test->actingAs($test->s->gestorUser)->getJson('/api/admin/collection-routes/board?date='.($date ?? $test->date))->assertOk();
}

test('US2-1/US2-3: cada vehículo con sus recorridos del día en orden de salida, con totales; dos recorridos del mismo vehículo', function () {
    $late = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10]),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 5]),
    ], ['departure_at' => now()->addDay()->setTime(18, 0)->toIso8601ZuluString()]));
    $early = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
    ], ['departure_at' => now()->addDay()->setTime(13, 0)->toIso8601ZuluString(), 'planned_end_at' => now()->addDay()->setTime(15, 0)->toIso8601ZuluString()]));

    $vehicles = collect(cbBoard($this)->json('vehicles'))->keyBy('id');
    $lane = $vehicles[$this->s->vehicle->id];

    expect(array_column($lane['routes'], 'id'))->toBe([$early->id, $late->id])
        ->and($lane['capacity_kg'])->toEqual(1000)
        ->and($lane['capacity_m3'])->toEqual(10)
        ->and($lane['is_assignable'])->toBeTrue()
        ->and($lane['routes'][1]['pickup_count'])->toBe(1)
        ->and($lane['routes'][1]['unload_count'])->toBe(1)
        ->and($lane['routes'][1]['total_km'])->toEqual(15)
        ->and($lane['routes'][1]['km_is_partial'])->toBeFalse()
        ->and($lane['routes'][0]['max_load_kg'])->toEqual(300)
        ->and($lane['routes'][0]['max_load_m3'])->toEqual(2)
        ->and($lane['routes'][0]['status']['code'])->toBe('BOR');
});

test('US2-4: vehículo fuera de servicio o inactivo -> is_assignable false; sin capacidad -> null', function () {
    $vehicles = collect(cbBoard($this)->json('vehicles'))->keyBy('id');

    expect($vehicles[$this->s->vehicleOutOfService->id]['is_assignable'])->toBeFalse()
        ->and($vehicles[$this->s->vehicleWithoutM3->id]['capacity_kg'])->toBeNull()
        ->and($vehicles[$this->s->vehicleWithoutM3->id]['capacity_m3'])->toBeNull();
});

test('el día se interpreta en America/Bogota: una salida a las 23:30 Bogotá cae en ese día', function () {
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([], [
        'departure_at' => Carbon::parse($this->date.' 23:30', 'America/Bogota')->toIso8601String(),
    ]));

    $lane = collect(cbBoard($this)->json('vehicles'))->firstWhere('id', $this->s->vehicle->id);
    expect($lane['routes'])->toHaveCount(1);

    $nextDay = collect(cbBoard($this, Carbon::parse($this->date)->addDay()->toDateString())->json('vehicles'))->firstWhere('id', $this->s->vehicle->id);
    expect($nextDay['routes'])->toHaveCount(0);
});

test('aislamiento: el tablero solo muestra vehículos y recorridos de la organización del actor', function () {
    $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([$this->s->pickupPayload($this->s->requestC)]));

    $ids = collect(cbBoard($this)->json('vehicles'))->pluck('id');
    expect($ids)->not->toContain($this->s->subgestorVehicle->id);

    $subgestorBoard = $this->actingAs($this->s->subgestorUser)->getJson('/api/admin/collection-routes/board?date='.$this->date)->assertOk();
    expect(collect($subgestorBoard->json('vehicles'))->pluck('id')->all())->toBe([$this->s->subgestorVehicle->id])
        ->and($subgestorBoard->json('vehicles.0.routes'))->toHaveCount(1)
        ->and($subgestorBoard->json('pending_count'))->toBe(1);

    // El Generador (ADMINISTRADOR tiene `transport_schedules.read`) solo ve lo suyo: nada.
    $generatorBoard = $this->actingAs($this->s->generatorAUser)->getJson('/api/admin/collection-routes/board?date='.$this->date)->assertOk();
    expect($generatorBoard->json('vehicles'))->toBe([])
        ->and($generatorBoard->json('pending_count'))->toBe(0);
});

test('SC-002: número fijo de consultas, sin N+1 (10 vehículos, 200 recolecciones)', function () {
    $statusId = TransportStatus::query()->where('code', 'CONF')->value('id');
    $seed = function (int $vehicles) use ($statusId) {
        Vehicle::factory()->count($vehicles)->create(['organization_id' => $this->s->gestor->id])->each(function (Vehicle $vehicle) use ($statusId) {
            TransportRoute::factory()->count(2)->trip()->create([
                'organization_id' => $this->s->gestor->id,
                'vehicle_id' => $vehicle->id,
                'transport_status_id' => $statusId,
                'route_date' => $this->date,
                'pickup_count' => 10,
            ]);
        });
    };

    $countQueries = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        cbBoard($this);
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $seed(2);
    $countQueries(); // calienta la caché de permisos del actor
    $few = $countQueries();
    $seed(8);
    $many = $countQueries();

    expect($many)->toBe($few);
});

test('US2/FR-005 (T038): se advierte el cruce en hora de vehículo, conductor o auxiliar con otro recorrido del día', function () {
    $first = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([], [
        'departure_at' => now()->addDay()->setTime(13, 0)->toIso8601ZuluString(),
        'planned_end_at' => now()->addDay()->setTime(16, 0)->toIso8601ZuluString(),
    ]));

    $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([], [
        'vehicle_id' => $this->s->vehicleWithoutM3->id,
        'assistant_personnel_id' => null,
        'departure_at' => now()->addDay()->setTime(15, 0)->toIso8601ZuluString(),
        'planned_end_at' => now()->addDay()->setTime(17, 0)->toIso8601ZuluString(),
    ]))->assertCreated();

    $overlap = collect($response->json('collection_route.warnings'))->firstWhere('code', 'RESOURCE_OVERLAP');
    expect($overlap)->not->toBeNull()
        ->and($overlap['field'])->toBe('transport_personnel_id')
        ->and($overlap['other_route_id'])->toBe($first->id);

    $later = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([], [
        'departure_at' => now()->addDay()->setTime(17, 0)->toIso8601ZuluString(),
    ]))->assertCreated();

    expect(collect($later->json('collection_route.warnings'))->where('code', 'RESOURCE_OVERLAP')->where('other_route_id', $first->id))->toBeEmpty();
});
