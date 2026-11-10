<?php

use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Services\CollectionRouteEditor;
use App\Services\Geo\FakeRouteOptimizer;
use App\Services\RouteOrderSuggester;
use App\Services\SuggestOrderRejected;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (US4, FR-016 a FR-018, research R1.4/R9, P2/P4/P7/P8, T091).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

/** Solicitudes directas en sedes de A a esas latitudes (lng -74.10), confirmadas. */
function geoZigzagRequests(CollectionRouteScenario $s, array $latitudes, float $kg = 100): array
{
    return array_map(function (float $latitude) use ($s, $kg) {
        $branch = Branch::factory()->create(['organization_id' => $s->generatorA->id, 'name' => 'Sede '.$latitude]);
        $s->confirmLocation($branch, $latitude, -74.10);

        return $s->approvedRequest($s->generatorA, $branch, 'DIRECT', [['KG', $kg]]);
    }, $latitudes);
}

function geoSuggest(TransportRoute $route, bool $exclude = true): array
{
    return app(RouteOrderSuggester::class)->suggest($route->fresh(), (int) $route->fresh()->version, $exclude);
}

function geoSuggestError(TransportRoute $route, bool $exclude = true): array
{
    try {
        geoSuggest($route, $exclude);
    } catch (SuggestOrderRejected $exception) {
        return ['code' => $exception->reason, 'errors' => [$exception->field => [$exception->getMessage()]], 'extra' => $exception->extra];
    }

    throw new RuntimeException('No lanzó 422');
}

test('SC-003/FR-016: en un recorrido en desorden la propuesta reduce los km y no guarda nada', function () {
    $requests = geoZigzagRequests($this->s, [4.80, 4.70, 4.82, 4.71]);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        ...array_map(fn ($request) => $this->s->pickupPayload($request), $requests),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $version = $route->fresh()->version;
    $before = collect(RouteKmHelpers::stops($route))->pluck('id')->all();

    $proposal = geoSuggest($route);

    expect($proposal['km_proposed'])->toBeLessThan($proposal['km_current'])
        ->and($proposal['km_difference'])->toBe(round($proposal['km_proposed'] - $proposal['km_current'], 2))
        ->and($proposal['based_on_version'])->toBe($version)
        ->and($proposal['compared_stops_count'])->toBe(5)
        ->and(collect($proposal['stops'])->pluck('stop_type')->all())->toBe(['PICKUP', 'PICKUP', 'PICKUP', 'PICKUP', 'UNLOAD'])
        ->and($proposal['stops'][4])->toMatchArray(['stop_type' => 'UNLOAD', 'unload_branch_id' => $this->s->plant1->id])
        ->and($proposal['stops'][4]['id'])->not->toBeNull()
        ->and($proposal['attribution'])->toBeString();

    $schedules = collect($proposal['stops'])->where('stop_type', 'PICKUP')->pluck('transport_schedule_id');
    expect(TransportSchedule::query()->whereIn('id', $schedules)->get()->sortBy(fn ($schedule) => $schedules->search($schedule->id))->map(fn ($schedule) => $schedule->wasteServiceRequest->id)->values()->all())
        ->toBe([$requests[1]->id, $requests[3]->id, $requests[0]->id, $requests[2]->id]);

    expect($route->fresh()->version)->toBe($version)
        ->and(collect(RouteKmHelpers::stops($route))->pluck('id')->all())->toBe($before);
});

test('precondiciones: STATUS, EXCLUSIVE_SERVICE, BASE_WITHOUT_LOCATION (P7), NOTHING_TO_OPTIMIZE y TOO_MANY_STOPS (P8)', function () {
    $requests = geoZigzagRequests($this->s, [4.80, 4.70, 4.82]);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        ...array_map(fn ($request) => $this->s->pickupPayload($request), $requests),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    config(['services.ors.max_optimization_stops' => 2]);
    $tooMany = geoSuggestError($route);
    expect($tooMany['code'])->toBe('TOO_MANY_STOPS')
        ->and($tooMany['errors']['stops'][0])->toContain('hasta 2')->toContain('tiene 3');
    config(['services.ors.max_optimization_stops' => 50]);

    $this->s->withoutLocation($this->s->base);
    expect(geoSuggestError($route)['code'])->toBe('BASE_WITHOUT_LOCATION');
    $this->s->confirmLocation($this->s->base, 4.6782, -74.1469);

    $single = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));
    expect(geoSuggestError($single)['code'])->toBe('NOTHING_TO_OPTIMIZE');

    $exclusiveRequest = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 5]], exclusive: true);
    $exclusive = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($exclusiveRequest), $this->s->unloadPayload($this->s->plant1)], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));
    expect(geoSuggestError($exclusive)['code'])->toBe('EXCLUSIVE_SERVICE');

    $route->forceFill(['transport_status_id' => CollectionRouteEditor::statusId('EJEC')])->save();
    expect(geoSuggestError($route)['code'])->toBe('STATUS');
});

test('FR-018/P2: las sin ubicación, sin descargue o con planta sin ubicación quedan al final, marcadas; con exclude_missing_locations=false, MISSING_LOCATIONS', function () {
    [$north, $south] = geoZigzagRequests($this->s, [4.80, 4.70]);
    $noLocation = geoZigzagRequests($this->s, [4.75])[0];
    $this->s->withoutLocation($noLocation->branch);
    $toPlant2 = geoZigzagRequests($this->s, [4.72])[0];
    $this->s->withoutLocation($this->s->plant2);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($north),
        $this->s->pickupPayload($noLocation),
        $this->s->pickupPayload($south),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($toPlant2),
        $this->s->unloadPayload($this->s->plant2),
        $this->s->pickupPayload($this->s->requestB),
    ]));

    $proposal = geoSuggest($route);
    $codes = collect($proposal['issues'])->pluck('code', 'transport_schedule_id');
    $tail = array_slice($proposal['stops'], -5);

    expect(collect($tail)->pluck('excluded')->unique()->all())->toBe([true])
        ->and($codes->filter(fn ($code) => str_starts_with($code, 'EXCLUDED_'))->values()->sort()->values()->all())
        ->toBe(['EXCLUDED_NO_UNLOAD_ASSIGNED', 'EXCLUDED_PICKUP_WITHOUT_LOCATION', 'EXCLUDED_PLANT_WITHOUT_LOCATION'])
        ->and(collect($tail)->firstWhere('stop_type', 'UNLOAD')['unload_branch_id'] ?? null)->not->toBeNull();

    // P2: el descargue en la planta sin ubicación va detrás de su recolección.
    $plant2Index = collect($proposal['stops'])->search(fn ($stop) => ($stop['unload_branch_id'] ?? null) === $this->s->plant2->id);
    $toPlant2Index = collect($proposal['stops'])->search(fn ($stop) => ($stop['transport_schedule_id'] ?? null) !== null && TransportSchedule::query()->find($stop['transport_schedule_id'])->waste_service_request_id === $toPlant2->id);
    expect($plant2Index)->toBeGreaterThan($toPlant2Index);

    expect(geoSuggestError($route, exclude: false)['code'])->toBe('MISSING_LOCATIONS');
});

test('US4-4: ventanas y capacidad que no se cumplen se informan y la propuesta se puede aceptar', function () {
    [$first, $second] = geoZigzagRequests($this->s, [4.80, 4.70], kg: 700);
    $departure = now()->addDay()->setTime(12, 0);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($first, ['pickup_window_start' => $departure->copy()->toIso8601ZuluString(), 'pickup_window_end' => $departure->copy()->addMinutes(5)->toIso8601ZuluString()]),
        $this->s->pickupPayload($second),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $proposal = geoSuggest($route);
    $codes = collect($proposal['issues'])->pluck('code')->all();

    expect($codes)->toContain('WINDOW_LATE')
        ->and($codes)->toContain('CAPACITY_EXCEEDED_KG')
        ->and(collect($proposal['issues'])->firstWhere('code', 'WINDOW_LATE'))->toHaveKeys(['eta', 'window_end', 'message', 'stop_id']);

    // Aceptar = PUT con el orden propuesto.
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", $this->s->routePayload(
        collect($proposal['stops'])->map(fn ($stop) => $stop['stop_type'] === 'PICKUP'
            ? $this->s->pickupPayload(TransportSchedule::query()->find($stop['transport_schedule_id'])->wasteServiceRequest, ['transport_schedule_id' => $stop['transport_schedule_id']])
            : $this->s->unloadPayload(Branch::query()->find($stop['unload_branch_id']), ['id' => $stop['id']]))->all(),
        ['expected_version' => $proposal['based_on_version']],
    ))->assertOk();
});

test('R1.4: problema con un shipment por recolección, servicio, setup, ventanas, [salida, fin] y capacidad [kg, L] con ceil', function () {
    [$first, $second] = geoZigzagRequests($this->s, [4.80, 4.70], kg: 100.2);
    config(['services.geo.pickup_service_minutes' => 15, 'services.geo.unload_service_minutes' => 30]);
    $departure = now()->addDay()->setTime(12, 0);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($first, ['pickup_window_start' => $departure->copy()->addHour()->toIso8601ZuluString(), 'pickup_window_end' => $departure->copy()->addHours(2)->toIso8601ZuluString()]),
        $this->s->pickupPayload($second),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    geoSuggest($route);
    $problem = collect(app(FakeRouteOptimizer::class)->problems)->last();

    expect($problem->shipments)->toHaveCount(2)
        ->and($problem->capacity)->toBe([1000, 10000])
        ->and($problem->shipments[0]->amount)->toBe([101, 0])
        ->and($problem->shipments[0]->pickupServiceSeconds)->toBe(900)
        ->and($problem->shipments[0]->deliverySetupSeconds)->toBe(1800)
        ->and($problem->shipments[0]->pickupTimeWindows)->toBe([[$departure->copy()->addHour()->getTimestamp(), $departure->copy()->addHours(2)->getTimestamp()]])
        ->and($problem->shipments[1]->pickupTimeWindows)->toBe([])
        ->and($problem->timeWindow)->toBe([$departure->getTimestamp(), $departure->copy()->addDay()->getTimestamp()])
        ->and($problem->start->latitude)->toBe(4.6782);
});

test('R1.4: sin capacidad en m³ esa dimensión se quita de todos los arreglos', function () {
    [$first, $second] = geoZigzagRequests($this->s, [4.80, 4.70]);
    $this->s->vehicle->forceFill(['max_volume_m3' => null])->save();
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($first), $this->s->pickupPayload($second), $this->s->unloadPayload($this->s->plant1)]));

    geoSuggest($route);
    $problem = collect(app(FakeRouteOptimizer::class)->problems)->last();

    expect($problem->capacity)->toBe([1000])->and($problem->shipments[0]->amount)->toBe([100]);
});

test('P4 y no asignadas: dos visitas a la planta se informan en unload_changes; las no asignadas van al final con su descargue', function () {
    [$first, $second, $third] = geoZigzagRequests($this->s, [4.80, 4.70, 4.75]);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($first), $this->s->pickupPayload($second), $this->s->pickupPayload($third), $this->s->unloadPayload($this->s->plant1),
    ]));

    app(FakeRouteOptimizer::class)->withUnassigned([0]);
    $proposal = geoSuggest($route);

    expect(collect($proposal['stops'])->pluck('stop_type')->all())->toBe(['PICKUP', 'PICKUP', 'UNLOAD', 'PICKUP', 'UNLOAD'])
        ->and($proposal['stops'][4])->toMatchArray(['id' => null, 'is_new' => true, 'unload_branch_id' => $this->s->plant1->id])
        ->and($proposal['unload_changes'])->toBe([['unload_branch_id' => $this->s->plant1->id, 'visits_current' => 1, 'visits_proposed' => 2]])
        ->and(collect($proposal['issues'])->pluck('code'))->toContain('UNASSIGNED_BY_OPTIMIZER');
});
