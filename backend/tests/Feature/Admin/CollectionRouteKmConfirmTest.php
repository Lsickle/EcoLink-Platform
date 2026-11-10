<?php

use App\Jobs\CalculateRouteKmJob;
use App\Services\Geo\FakeRoutingService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (FR-009, SC-004, T069): confirmar despacha el cálculo después del
// commit y nunca falla por el servicio de rutas.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

test('FR-009: confirmar despacha el cálculo afterCommit y suma km_calculation a la respuesta', function () {
    app(FakeRoutingService::class)->failWith('unavailable');
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    app(FakeRoutingService::class)->failWith(null);

    Queue::fake();
    $response = $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])->assertOk();

    expect($response->json('collection_route.km_calculation.status'))->toBe('PENDING');
    Queue::assertPushedOn('geo-routing', CalculateRouteKmJob::class, fn (CalculateRouteKmJob $job) => $job->version === $route->fresh()->version);
});

test('SC-004: con el servicio de rutas caído se confirma igual', function () {
    app(FakeRoutingService::class)->failWith('unavailable');
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])
        ->assertOk()->assertJsonPath('collection_route.status.code', 'CONF')
        ->assertJsonPath('collection_route.km_calculation.status', 'UNAVAILABLE');

    expect(RouteKmHelpers::stops($route)[0]->leg_km)->toBeNull();
});
