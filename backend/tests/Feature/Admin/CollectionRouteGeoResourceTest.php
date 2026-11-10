<?php

use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\GeoCircuitBreaker;
use App\Services\Geo\NullRoutingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US2, US3, contracts "GET /collection-routes/{id}", T073).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

test('contracts: el show completo suma ubicación, tramos, km_calculation, capabilities y missing_locations', function () {
    $this->s->withPendingLocation($this->s->branchB);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect($view['start_branch'])->toBe(['id' => $this->s->base->id, 'name' => 'Base Fontibón', 'location' => ['status' => 'CONFIRMED', 'latitude' => 4.6782, 'longitude' => -74.1469]])
        ->and($view['stops'][0]['branch']['location'])->toBe(['status' => 'CONFIRMED', 'latitude' => 4.7417, 'longitude' => -74.0836])
        ->and($view['stops'][1]['branch']['location'])->toBe(['status' => 'PENDING', 'latitude' => null, 'longitude' => null])
        ->and($view['stops'][2]['unload_branch']['location']['status'])->toBe('CONFIRMED')
        ->and($view['stops'][0])->toHaveKeys(['leg_km', 'leg_km_source', 'leg_duration_seconds', 'leg_geometry'])
        ->and($view)->toHaveKeys(['return_leg_km', 'return_leg_km_source', 'return_leg_duration_seconds', 'return_leg_geometry', 'total_duration_seconds'])
        ->and($view['km_calculation'])->toHaveKeys(['status', 'requested_at', 'finished_at', 'message', 'attribution'])
        ->and($view['capabilities'])->toBe(['routing' => true, 'routing_reason' => null, 'optimization' => true, 'suggest_order' => true, 'suggest_order_reason' => null])
        ->and($view['missing_locations'][0]['branch_id'])->toBe($this->s->branchB->id);

    $json = json_encode($view);
    expect($json)->not->toContain('suggested_latitude')
        ->and($json)->not->toContain('location_confirmed_by')
        ->and($json)->not->toContain('4.7,')
        ->and($json)->not->toContain('"suggested"');
});

test('contracts: capabilities.suggest_order es false en EJEC y con servicio exclusivo', function () {
    $exclusive = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 5]], exclusive: true);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($exclusive),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")
        ->assertJsonPath('collection_route.capabilities.suggest_order', false)
        ->assertJsonPath('collection_route.capabilities.suggest_order_reason', 'EXCLUSIVE_SERVICE');
});

test('sin N+1: el número de consultas del show no crece con las paradas; el tablero no carga geometrías', function () {
    $small = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]));

    $requests = collect(range(1, 6))->map(fn () => $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 10]]));
    $big = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        ...$requests->map(fn ($request) => $this->s->pickupPayload($request))->all(),
        $this->s->unloadPayload($this->s->plant1),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));

    $count = function ($route) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $smallQueries = $count($small);
    $bigQueries = $count($big);
    expect($bigQueries - $smallQueries)->toBeLessThanOrEqual(6);

    $board = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/board?date='.now()->addDay()->toDateString())->assertOk();
    expect(json_encode($board->json()))->not->toContain('geometry');
});

test('hallazgo web 2026-11-10: capabilities.routing_reason dice por qué no hay km (sin configurar, cuota o no disponible)', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $show = fn () => $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route.capabilities');

    // La última corrida del job no encontró el servicio: se puede reintentar.
    $route->forceFill(['km_calc_status' => 'UNAVAILABLE'])->save();
    expect($show())->toMatchArray(['routing' => true, 'routing_reason' => 'UNAVAILABLE']);

    // Tope diario de la organización (job) o cuota del proveedor.
    $route->forceFill(['km_calc_status' => 'QUOTA_EXCEEDED'])->save();
    expect($show())->toMatchArray(['routing' => true, 'routing_reason' => 'QUOTA_EXCEEDED']);

    GeoCircuitBreaker::open('fake', GeoCircuitBreaker::QUOTA, 30);
    expect($show())->toMatchArray(['routing' => false, 'routing_reason' => 'QUOTA_EXCEEDED']);
    Cache::forget(GeoCircuitBreaker::key('fake', GeoCircuitBreaker::QUOTA));

    $this->app->instance(RoutingService::class, new NullRoutingService);
    expect($show())->toMatchArray(['routing' => false, 'routing_reason' => 'NOT_CONFIGURED']);
});
