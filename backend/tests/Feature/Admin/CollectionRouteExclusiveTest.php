<?php

use App\Models\WasteServiceRequest;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US7 (FR-031, research R11, T065): servicio exclusivo.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->exclusive = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, WasteServiceRequest::FLOW_DIRECT, [['KG', 50], ['KG', 30]], exclusive: true);
});

function cxPost($test, array $stops, array $header = [])
{
    return $test->actingAs($test->s->gestorUser)->postJson('/api/admin/collection-routes', $test->s->routePayload($stops, $header));
}

test('US7-1/US7-2: una exclusiva con otras recolecciones -> 422 en ambos órdenes', function () {
    cxPost($this, [$this->s->pickupPayload($this->s->requestB), $this->s->pickupPayload($this->exclusive), $this->s->unloadPayload($this->s->plant1)])
        ->assertUnprocessable()->assertJsonValidationErrors('stops');
    cxPost($this, [$this->s->pickupPayload($this->exclusive), $this->s->pickupPayload($this->s->requestB), $this->s->unloadPayload($this->s->plant1)])
        ->assertUnprocessable()->assertJsonValidationErrors('stops');
});

test('US7-4: descargue intermedio o paradas extra -> 422', function () {
    cxPost($this, [$this->s->unloadPayload($this->s->plant2), $this->s->pickupPayload($this->exclusive), $this->s->unloadPayload($this->s->plant1)])
        ->assertUnprocessable()->assertJsonValidationErrors('stops');
    cxPost($this, [$this->s->pickupPayload($this->exclusive), $this->s->unloadPayload($this->s->plant1), $this->s->unloadPayload($this->s->plant2)])
        ->assertUnprocessable()->assertJsonValidationErrors('stops');
});

test('US7-3: repartir sus residuos crea otro recorrido igual de exclusivo; [exclusiva, descargue] se confirma', function () {
    [$first, $second] = $this->exclusive->items()->orderBy('item_sequence')->get()->all();

    $route = cxPost($this, [
        $this->s->pickupPayload($this->exclusive, ['items' => [['waste_service_request_item_id' => $first->id, 'scheduled_quantity' => 50]]]),
        $this->s->unloadPayload($this->s->plant1),
    ])->assertCreated()->assertJsonPath('collection_route.is_exclusive', true)->json('collection_route.id');

    $other = cxPost($this, [
        $this->s->pickupPayload($this->exclusive, ['items' => [['waste_service_request_item_id' => $second->id, 'scheduled_quantity' => 30]]]),
        $this->s->pickupPayload($this->s->requestB),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id])->assertUnprocessable();

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route}/confirm", ['expected_version' => 1])->assertOk();

    $board = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/board?date='.now()->addDay()->toDateString())->json('vehicles');
    expect(collect($board)->firstWhere('id', $this->s->vehicle->id)['routes'][0]['is_exclusive'])->toBeTrue();
});

test('una recolección exclusiva sola en Borrador se puede guardar', function () {
    cxPost($this, [$this->s->pickupPayload($this->exclusive)])->assertCreated();
});
