<?php

use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\Vehicle;
use App\Models\WasteServiceRequest;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US1 (FR-001 a FR-009, FR-026, T029/T033): armar y editar un
// recorrido en Borrador.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

function creUpdate($test, TransportRoute $route, array $payload)
{
    return $test->actingAs($test->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [
        ...$payload, 'expected_version' => $route->fresh()->version,
    ]);
}

test('FR-001/FR-002: POST crea un Borrador con vehículo, conductor, auxiliar y base por defecto la del vehículo', function () {
    $payload = $this->s->routePayload();
    unset($payload['start_branch_id']);

    $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $payload)
        ->assertCreated()
        ->assertJsonPath('collection_route.status.code', 'BOR')
        ->assertJsonPath('collection_route.read_only', false)
        ->assertJsonPath('collection_route.version', 1)
        ->assertJsonPath('collection_route.vehicle.id', $this->s->vehicle->id)
        ->assertJsonPath('collection_route.driver.id', $this->s->driver->id)
        ->assertJsonPath('collection_route.assistant.id', $this->s->assistant->id)
        ->assertJsonPath('collection_route.start_branch.id', $this->s->base->id);

    $route = TransportRoute::query()->findOrFail($response->json('collection_route.id'));
    expect($route->route_kind)->toBe('TRIP')
        ->and($route->organization_id)->toBe($this->s->gestor->id)
        ->and($route->route_date->toDateString())->toBe(now()->addDay()->toDateString());
});

test('US1-1: PUT con paradas crea una programación BOR por solicitud con sus ítems y los recursos del recorrido', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload());

    $response = creUpdate($this, $route, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['pickup_window_start' => now()->addDay()->setTime(13, 0)->toIso8601ZuluString(), 'pickup_window_end' => now()->addDay()->setTime(14, 0)->toIso8601ZuluString()]),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]))->assertOk();

    $stops = $response->json('collection_route.stops');
    expect($stops)->toHaveCount(3)
        ->and(array_column($stops, 'stop_type'))->toBe(['PICKUP', 'PICKUP', 'UNLOAD'])
        ->and(array_column($stops, 'stop_sequence'))->toBe([1, 2, 3])
        ->and($stops[0]['service_request']['id'])->toBe($this->s->requestA->id)
        ->and($stops[0]['unload_stop_id'])->toBe($stops[2]['id'])
        ->and($stops[1]['unload_stop_id'])->toBe($stops[2]['id'])
        ->and($stops[1]['items'])->toHaveCount(2);

    $schedule = TransportSchedule::query()->findOrFail($stops[0]['transport_schedule_id']);
    expect($schedule->transportStatus->code)->toBe('BOR')
        ->and($schedule->organization_id)->toBe($this->s->gestor->id)
        ->and($schedule->vehicle_id)->toBe($this->s->vehicle->id)
        ->and($schedule->transport_personnel_id)->toBe($this->s->driver->id)
        ->and($schedule->assistant_personnel_id)->toBe($this->s->assistant->id)
        ->and($schedule->source_branch_id)->toBe($this->s->branchA->id)
        ->and($schedule->destination_branch_id)->toBe($this->s->plant1->id)
        ->and($schedule->scheduled_pickup_at->toIso8601ZuluString())->toBe(now()->addDay()->setTime(13, 0)->toIso8601ZuluString())
        ->and($schedule->items()->count())->toBe(1);
});

test('US1-2/FR-004: reordenar renumera sin colisión y reasigna el descargue al primero posterior', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant2),
    ]));

    $stops = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get();
    [$pickupA, $unload1, $pickupB, $unload2] = $stops->all();

    expect($pickupA->unload_stop_id)->toBe($unload1->id)
        ->and($pickupB->unload_stop_id)->toBe($unload2->id);

    // Nuevo orden: B, A, descargue 2, descargue 1 -> ambos bajan en la planta 2.
    $response = creUpdate($this, $route, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['transport_schedule_id' => $pickupB->transport_schedule_id]),
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $pickupA->transport_schedule_id]),
        $this->s->unloadPayload($this->s->plant2, ['id' => $unload2->id]),
        $this->s->unloadPayload($this->s->plant1, ['id' => $unload1->id]),
    ]))->assertOk();

    $stops = collect($response->json('collection_route.stops'));
    expect($stops->pluck('id')->all())->toBe([$pickupB->id, $pickupA->id, $unload2->id, $unload1->id])
        ->and($stops->pluck('stop_sequence')->all())->toBe([1, 2, 3, 4])
        ->and($stops[0]['unload_stop_id'])->toBe($unload2->id)
        ->and($stops[1]['unload_stop_id'])->toBe($unload2->id);

    expect(TransportSchedule::query()->find($pickupA->transport_schedule_id)->destination_branch_id)->toBe($this->s->plant2->id);
});

test('quitar una recolección en Borrador hace soft delete y libera el índice', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $scheduleId = TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'PICKUP')->value('transport_schedule_id');

    creUpdate($this, $route, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)]))->assertOk();

    expect(TransportSchedule::query()->find($scheduleId))->toBeNull()
        ->and(TransportSchedule::withTrashed()->find($scheduleId))->not->toBeNull()
        ->and(TransportScheduleItem::query()->where('transport_schedule_id', $scheduleId)->count())->toBe(0);

    // El residuo vuelve a estar disponible para otro recorrido.
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)]));
});

test('US1-4/FR-007: con residuos parciales la solicitud queda PARTIAL y los demás siguen disponibles', function () {
    $itemB1 = $this->s->requestB->items()->orderBy('item_sequence')->first();

    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $itemB1->id, 'scheduled_quantity' => 300]]]),
    ]));

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id))->getJson("/api/admin/service-requests/{$this->s->requestB->id}")
        ->assertOk()
        ->assertJsonPath('service_request.scheduling_status', 'PARTIAL')
        ->assertJsonPath('service_request.unscheduled_items_count', 1);

    $pending = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items')->assertOk();
    $requestB = collect($pending->json('data'))->firstWhere('id', $this->s->requestB->id);
    expect($requestB['scheduling_status'])->toBe('PARTIAL')
        ->and($requestB['items'])->toHaveCount(1);
});

test('US1-5/FR-006: un residuo en otro recorrido o en una programación vieja no se puede agregar (422)', function () {
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)]));

    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('stops.0.items.0.waste_service_request_item_id');
});

test('misma solicitud dos veces en un recorrido o más de 150 paradas -> 422', function () {
    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $this->s->requestB->items()->orderBy('item_sequence')->first()->id, 'scheduled_quantity' => 1]]]),
        $this->s->pickupPayload($this->s->requestB, ['items' => [['waste_service_request_item_id' => $this->s->requestB->items()->orderBy('item_sequence')->skip(1)->first()->id, 'scheduled_quantity' => 1]]]),
    ]))->assertUnprocessable()->assertJsonValidationErrors('stops.1.service_request_id');

    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload(
        array_fill(0, 151, $this->s->unloadPayload($this->s->plant1)),
    ))->assertUnprocessable()->assertJsonValidationErrors('stops');
});

test('planta incompatible -> 422; planta propia que no es la del tratamiento -> solo advertencia (S6)', function () {
    $foreignPlant = Branch::factory()->create();

    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($foreignPlant),
    ]))->assertUnprocessable()->assertJsonValidationErrors('stops.1.unload_branch_id');

    $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant2),
    ]))->assertCreated();

    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->toContain('PLANT_NOT_TREATMENT_BRANCH');
});

test('recursos: vehículo fuera de servicio o inactivo, personal no asignable, auxiliar = conductor y base ajena -> 422', function () {
    $post = fn (array $overrides) => $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([], $overrides));

    $post(['vehicle_id' => $this->s->vehicleOutOfService->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
    $inactive = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'is_active' => false]);
    $post(['vehicle_id' => $inactive->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
    $post(['vehicle_id' => $this->s->subgestorVehicle->id])->assertUnprocessable()->assertJsonValidationErrors('vehicle_id');
    $post(['transport_personnel_id' => $this->s->subgestorDriver->id])->assertUnprocessable()->assertJsonValidationErrors('transport_personnel_id');
    $post(['assistant_personnel_id' => $this->s->driver->id])->assertUnprocessable()->assertJsonValidationErrors('assistant_personnel_id');
    $post(['start_branch_id' => $this->s->subgestorBase->id])->assertUnprocessable()->assertJsonValidationErrors('start_branch_id');

    $this->s->assistant->forceFill(['is_active' => false])->save();
    $post([])->assertUnprocessable()->assertJsonValidationErrors('assistant_personnel_id');
});

test('FR-026: expected_version distinto -> 409 con la versión vigente', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload());

    creUpdate($this, $route, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)]))->assertOk();

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [
        ...$this->s->routePayload(), 'expected_version' => 1,
    ])->assertStatus(409)->assertJsonPath('collection_route.version', 2);
});

test('T033: al guardar se precalculan conteos, carga máxima, faltantes y km del recorrido', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10]),
        $this->s->pickupPayload($this->s->requestB, ['leg_km' => 5]),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 20]),
    ], ['return_leg_km' => 8]));

    $route->refresh();
    expect($route->pickup_count)->toBe(2)
        ->and($route->unload_count)->toBe(1)
        ->and((float) $route->planned_max_load_kg)->toBe(420.0)
        ->and((float) $route->planned_max_load_m3)->toBe(2.0)
        ->and($route->has_missing_weight)->toBeTrue()
        ->and($route->has_missing_volume)->toBeTrue()
        ->and((float) $route->total_km)->toBe(43.0)
        ->and($route->km_is_partial)->toBeFalse();
});

test('la solicitud debe estar APROBADA: otra en revisión responde el 422 genérico', function () {
    $underReview = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, WasteServiceRequest::FLOW_DIRECT, [['KG', 10]]);
    scrForceStatus($underReview, 'UNDER_REVIEW');

    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($underReview),
    ]))->assertUnprocessable()->assertJsonValidationErrors('stops.0.service_request_id');
});
