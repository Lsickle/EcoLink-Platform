<?php

use App\Services\Geo\FakeRoutingService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (US2-2, FR-009, FR-010, contracts "PUT /collection-routes", T062).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    [$this->pickup, $this->unload] = RouteKmHelpers::stops($this->route);
});

function geoPut($test, array $stops, array $overrides = [])
{
    return $test->actingAs($test->s->gestorUser)->putJson("/api/admin/collection-routes/{$test->route->id}", RouteKmHelpers::reorderPayload($test->s, $test->route, $stops, $overrides));
}

test('US2-2: MANUAL guarda el valor enviado (también null) y CALCULATED ignora el leg_km enviado', function () {
    geoPut($this, [
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id, 'leg_km' => 22.5, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1, ['id' => $this->unload->id, 'leg_km' => 999, 'leg_km_source' => 'CALCULATED']),
    ], ['return_leg_km' => null, 'return_leg_km_source' => 'MANUAL'])->assertOk();

    [$pickup, $unload] = RouteKmHelpers::stops($this->route);
    expect((float) $pickup->leg_km)->toBe(22.5)
        ->and($pickup->leg_km_source)->toBe('MANUAL')
        ->and($pickup->leg_geometry)->toBeNull()
        ->and((float) $unload->leg_km)->toBe((float) $this->unload->leg_km)
        ->and($unload->leg_km_source)->toBe('CALCULATED')
        ->and($this->route->fresh()->return_leg_km)->toBeNull()
        ->and($this->route->fresh()->return_leg_km_source)->toBe('MANUAL');
});

test('compatibilidad: sin leg_km_source un valor distinto es MANUAL y uno igual o ausente conserva el origen', function () {
    geoPut($this, [
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id, 'leg_km' => (float) $this->pickup->leg_km]),
        $this->s->unloadPayload($this->s->plant1, ['id' => $this->unload->id, 'leg_km' => 7]),
    ])->assertOk();

    [$pickup, $unload] = RouteKmHelpers::stops($this->route);
    expect($pickup->leg_km_source)->toBe('CALCULATED')
        ->and($unload->leg_km_source)->toBe('MANUAL')
        ->and((float) $unload->leg_km)->toBe(7.0);
});

test('contracts: leg_km_source fuera de catálogo es 422', function () {
    geoPut($this, [
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id, 'leg_km_source' => 'AUTO']),
        $this->s->unloadPayload($this->s->plant1, ['id' => $this->unload->id]),
    ], ['return_leg_km_source' => 'X'])->assertStatus(422)->assertJsonValidationErrors(['stops.0.leg_km_source', 'return_leg_km_source']);
});

test('contracts: la respuesta trae km_calculation PENDING y los tramos por recalcular en null', function () {
    Queue::fake();

    $response = geoPut($this, [
        $this->s->unloadPayload($this->s->plant2, ['leg_km_source' => 'CALCULATED']),
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id, 'leg_km_source' => 'CALCULATED']),
        $this->s->unloadPayload($this->s->plant1, ['id' => $this->unload->id, 'leg_km_source' => 'CALCULATED']),
    ])->assertOk();

    // El tramo A -> Planta Mosquera no cambió: conserva su km calculado.
    expect($response->json('collection_route.km_calculation.status'))->toBe('PENDING')
        ->and(collect($response->json('collection_route.stops'))->pluck('leg_km')->all())->toBe([null, null, (float) $this->unload->leg_km])
        ->and(collect($response->json('collection_route.stops'))->pluck('leg_km_source')->all())->toBe([null, null, 'CALCULATED']);
});

test('FR-009/US2-4: con el servicio de rutas caído el guardado responde 200, nunca 503, y los km existentes no cambian', function () {
    app(FakeRoutingService::class)->failWith('unavailable');

    geoPut($this, [
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id]),
        $this->s->unloadPayload($this->s->plant1, ['id' => $this->unload->id]),
    ], ['observations' => 'cambio'])->assertOk();

    [$pickup] = RouteKmHelpers::stops($this->route);
    expect((float) $pickup->leg_km)->toBe((float) $this->pickup->leg_km);
});

test('R8 de la 012: la concurrencia y el 409 no cambian', function () {
    geoPut($this, [$this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $this->pickup->transport_schedule_id])], ['expected_version' => 99])
        ->assertStatus(409);
});
