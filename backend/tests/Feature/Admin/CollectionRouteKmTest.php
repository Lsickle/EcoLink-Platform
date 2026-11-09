<?php

use Tests\Support\CollectionRouteScenario;

// Spec 012 US8 (FR-032, research R12, T067): km estimados a mano.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

test('US8-1: km por tramo y de regreso; acumulado por parada y total', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 12.5]),
        $this->s->pickupPayload($this->s->requestB, ['leg_km' => 7.5]),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 10]),
    ], ['return_leg_km' => 5]));

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect(array_column($view['stops'], 'leg_km'))->toEqual([12.5, 7.5, 10])
        ->and(array_column($view['stops'], 'cumulative_km'))->toEqual([12.5, 20, 30])
        ->and($view['return_leg_km'])->toEqual(5)
        ->and($view['total_km'])->toEqual(35)
        ->and($view['km_is_partial'])->toBeFalse();

    $lane = collect($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/board?date='.now()->addDay()->toDateString())->json('vehicles'))->firstWhere('id', $this->s->vehicle->id);
    expect($lane['routes'][0]['total_km'])->toEqual(35)
        ->and($lane['routes'][0]['km_is_partial'])->toBeFalse();
});

test('US8-2: con tramos sin km el total es parcial', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 12.5]),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect($view['total_km'])->toEqual(12.5)
        ->and($view['km_is_partial'])->toBeTrue()
        ->and($view['stops'][1]['cumulative_km'])->toBeNull()
        ->and($route->fresh()->km_is_partial)->toBeTrue();
});
