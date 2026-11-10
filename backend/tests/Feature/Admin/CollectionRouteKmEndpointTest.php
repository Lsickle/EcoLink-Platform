<?php

use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\GeoCircuitBreaker;
use App\Services\RouteKmService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (FR-009, FR-010, contracts "POST/GET /collection-routes/{id}/km", T070).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 40, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1),
    ], ['return_leg_km' => 30, 'return_leg_km_source' => 'MANUAL']));
    [$this->pickup, $this->unload] = RouteKmHelpers::stops($this->route);
    $this->url = "/api/admin/collection-routes/{$this->route->id}/km";
});

test('FR-010: "Recalcular tramo" pasa los MANUAL pedidos a CALCULATED y sube la versión', function () {
    $version = $this->route->fresh()->version;

    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $version, 'reset_manual_stop_ids' => [$this->pickup->id], 'reset_manual_return_leg' => true])
        ->assertOk()->assertJsonPath('collection_route.km_calculation.status', 'DONE');

    $route = $this->route->fresh();
    expect($route->version)->toBe($version + 1)
        ->and(RouteKmHelpers::stops($route)[0]->leg_km_source)->toBe('CALCULATED')
        ->and((float) RouteKmHelpers::stops($route)[0]->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->base, $this->s->branchA))
        ->and($route->return_leg_km_source)->toBe('CALCULATED');
});

test('FR-009: sin resets la versión no cambia; recalcula lo que quedó sin km por un fallo; 202 PENDING en cola', function () {
    app(FakeRoutingService::class)->failWith('unavailable');
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$this->route->id}", RouteKmHelpers::reorderPayload($this->s, $this->route, [
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id, 'leg_km' => 40, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant2, ['leg_km_source' => 'CALCULATED']),
    ]))->assertOk();
    app(FakeRoutingService::class)->failWith(null);
    $version = $this->route->fresh()->version;

    Queue::fake();
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $version])
        ->assertStatus(202)->assertJsonPath('collection_route.km_calculation.status', 'PENDING');

    expect($this->route->fresh()->version)->toBe($version);
});

test('200 DONE/PARTIAL sin nada calculable; 422 en FIN/CANC; 409 por versión', function () {
    $this->s->withoutLocation($this->s->plant1);
    app(RouteKmService::class)->recalculateWithoutBump($this->route->id);

    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertOk()->assertJsonPath('collection_route.km_calculation.status', 'PARTIAL');

    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => 999])->assertStatus(409);

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/cancel", ['expected_version' => $this->route->fresh()->version, 'reason' => 'Prueba'])->assertOk();
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(422)->assertJsonValidationErrors('status');
});

test('R10: sin clave o con el breaker abierto responde 503 enseguida y no encola', function () {
    config(['services.geo.routing' => 'ors', 'services.ors.api_key' => null]);
    Queue::fake();

    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_NOT_CONFIGURED');

    config(['services.geo.routing' => 'fake']);
    GeoCircuitBreaker::open('fake', GeoCircuitBreaker::QUOTA, 30);
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_QUOTA_EXCEEDED');

    Queue::assertNothingPushed();
});

test('contracts: throttle route-km de 12 por minuto', function () {
    foreach (range(1, 12) as $attempt) {
        $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])->assertSuccessful();
    }

    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])->assertStatus(429);
});

test('GET /km: forma liviana; el Gestor de la cadena y el Generador reciben 403', function () {
    $data = $this->actingAs($this->s->gestorUser)->getJson($this->url)->assertOk()->json('data');

    expect($data)->toHaveKeys(['version', 'km_calculation', 'total_km', 'km_is_partial', 'total_duration_seconds', 'return_leg', 'legs', 'missing_locations'])
        ->and($data['legs'][0])->toMatchArray(['stop_id' => $this->pickup->id, 'km' => 40.0, 'source' => 'MANUAL'])
        ->and($data['return_leg'])->toMatchArray(['km' => 30.0, 'source' => 'MANUAL']);

    $subgestorRoute = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $subgestorRoute);

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$subgestorRoute->id}")->assertOk()->assertJsonPath('collection_route.read_only', true);
    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$subgestorRoute->id}/km")->assertForbidden();
    $this->actingAs($this->s->generatorAUser)->getJson($this->url)->assertForbidden();
});
