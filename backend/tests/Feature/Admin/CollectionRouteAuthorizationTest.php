<?php

use App\Models\Branch;
use App\Models\GestorCarrierAuthorization;
use App\Models\TransportPersonnel;
use App\Models\Vehicle;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US4 (FR-013, FR-015, D3, SC-003, T041): quién programa según el flujo.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

test('US4-2/SC-003: el Subgestor programa la cadena y la delegada con sus recursos', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->pickupPayload($this->s->requestCDelegated),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]));

    expect($route->organization_id)->toBe($this->s->subgestor->id);
});

test('US4-3/SC-003: el Gestor no puede programar solicitudes de cadena ni delegadas (422 genérico)', function () {
    foreach ([$this->s->requestC, $this->s->requestCDelegated] as $index => $serviceRequest) {
        $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
            $this->s->pickupPayload($serviceRequest),
        ]))->assertUnprocessable()->assertJsonValidationErrors('stops.0.service_request_id');

        expect($response->json('errors')['stops.0.service_request_id'][0])->toContain('no está disponible para programarse');
    }
});

test('T033: una solicitud inexistente y una que no le toca responden el mismo 422', function () {
    $foreign = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestC),
    ]))->json('errors')['stops.0.service_request_id'];

    $missing = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        ['stop_type' => 'PICKUP', 'service_request_id' => 999999, 'items' => [['waste_service_request_item_id' => 1, 'scheduled_quantity' => 1]]],
    ]))->json('errors')['stops.0.service_request_id'];

    expect($foreign)->toBe($missing);
});

test('FR-015: recursos de otra organización -> 422; editar un recorrido ajeno -> 403', function () {
    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([], ['vehicle_id' => $this->s->vehicle->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([], ['transport_personnel_id' => $this->s->driver->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('transport_personnel_id');

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload());

    $this->actingAs($this->s->subgestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->subgestorRoutePayload(), 'expected_version' => 1])->assertForbidden();
    $this->actingAs($this->s->subgestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertForbidden();
});

test('un usuario sin rol de programación no crea recorridos (403); el Generador tampoco programa', function () {
    $this->actingAs(actorWithSeededRoles([], $this->s->gestor->id))->postJson('/api/admin/collection-routes', $this->s->routePayload())->assertForbidden();

    // El Generador no tiene can_transport_waste.
    $this->actingAs($this->s->generatorAUser)->postJson('/api/admin/collection-routes', $this->s->routePayload())->assertForbidden();
});

test('D3: el transportador autorizado por el Subgestor programa la cadena; el autorizado solo por el Gestor no', function () {
    $carrier = CollectionRouteScenario::organization('TRANSPORTER');
    $vehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $driver = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    $base = Branch::factory()->create(['organization_id' => $carrier->id]);
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $carrier->id);
    $payload = fn () => $this->s->routePayload([$this->s->pickupPayload($this->s->requestC)], [
        'vehicle_id' => $vehicle->id, 'transport_personnel_id' => $driver->id, 'assistant_personnel_id' => null, 'start_branch_id' => $base->id,
    ]);

    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $this->actingAs($actor)->postJson('/api/admin/collection-routes', $payload())
        ->assertUnprocessable()->assertJsonValidationErrors('stops.0.service_request_id');

    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->subgestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $this->actingAs($actor)->postJson('/api/admin/collection-routes', $payload())->assertCreated();
});
