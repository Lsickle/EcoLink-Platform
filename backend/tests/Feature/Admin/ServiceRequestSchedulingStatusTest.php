<?php

use Tests\Support\CollectionRouteScenario;

// Spec 012 (FR-007, contracts/api.md "GET /service-requests", T034).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->gestorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
});

test('FR-007: UNSCHEDULED -> PARTIAL -> SCHEDULED, con is_scheduled por ítem, en show e index', function () {
    $show = fn () => $this->actingAs($this->gestorAdmin)->getJson("/api/admin/service-requests/{$this->s->requestB->id}")->assertOk();

    $show()->assertJsonPath('service_request.scheduling_status', 'UNSCHEDULED')
        ->assertJsonPath('service_request.unscheduled_items_count', 2)
        ->assertJsonPath('service_request.items.0.is_scheduled', false);

    [$first, $second] = $this->s->requestB->items()->orderBy('item_sequence')->get()->all();

    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $first->id, 'scheduled_quantity' => 300]]]),
    ]));

    $response = $show()->assertJsonPath('service_request.scheduling_status', 'PARTIAL')
        ->assertJsonPath('service_request.unscheduled_items_count', 1);
    $items = collect($response->json('service_request.items'))->keyBy('id');
    expect($items[$first->id]['is_scheduled'])->toBeTrue()
        ->and($items[$second->id]['is_scheduled'])->toBeFalse();

    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $second->id, 'scheduled_quantity' => 2]]]),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));

    $show()->assertJsonPath('service_request.scheduling_status', 'SCHEDULED')
        ->assertJsonPath('service_request.unscheduled_items_count', 0);

    $index = $this->actingAs($this->gestorAdmin)->getJson('/api/admin/service-requests')->assertOk();
    $row = collect($index->json('data'))->firstWhere('id', $this->s->requestB->id);
    expect($row['scheduling_status'])->toBe('SCHEDULED')
        ->and($row)->not->toHaveKey('accepted_items_count');
});

test('FR-007: una solicitud que no está Aprobada no tiene estado de programación', function () {
    scrForceStatus($this->s->requestA, 'UNDER_REVIEW');

    $this->actingAs($this->gestorAdmin)->getJson("/api/admin/service-requests/{$this->s->requestA->id}")
        ->assertOk()
        ->assertJsonPath('service_request.scheduling_status', null)
        ->assertJsonPath('service_request.unscheduled_items_count', null);
});
