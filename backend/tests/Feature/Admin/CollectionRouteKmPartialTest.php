<?php

use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (FR-011, US2-3, cambio visible (a), T064).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

test('FR-011: con la base confirmada, un regreso sin km hace parcial el total', function () {
    $this->s->confirmLocation($this->s->base, 4.6782, -74.1469);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 5, 'leg_km_source' => 'MANUAL']),
    ]));

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect($view['km_is_partial'])->toBeTrue()
        ->and(collect($view['missing_locations'])->pluck('role')->all())->toBe(['PICKUP', 'UNLOAD']);
});

test('FR-011: con la base sin ubicación el regreso sigue opcional, como en la 012', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10]),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 5]),
    ]));

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect($view['km_is_partial'])->toBeFalse()
        ->and($view['missing_locations'][0])->toMatchArray(['role' => 'START', 'branch_id' => $this->s->base->id, 'location_status' => 'NONE']);
});

test('US2-3: missing_locations dice qué sede falta confirmar, con stop_id y can_confirm según la Policy', function () {
    $this->s->withConfirmedLocations();
    $this->s->withoutLocation($this->s->branchA);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    [$a] = RouteKmHelpers::stops($route);

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect($view['missing_locations'])->toBe([[
        'branch_id' => $this->s->branchA->id, 'name' => 'Sede A', 'role' => 'PICKUP', 'stop_id' => $a->id,
        'location_status' => 'NONE', 'can_confirm' => true,
    ]])
        ->and($view['km_is_partial'])->toBeTrue()
        ->and($view['stops'][0]['leg_km'])->toBeNull()
        ->and($view['stops'][1]['leg_km'])->toBeNull()
        ->and($view['stops'][2]['leg_km'])->not->toBeNull();
});
