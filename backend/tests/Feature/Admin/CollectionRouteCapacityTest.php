<?php

use App\Models\TransportScheduleItem;
use App\Models\WasteServiceRequest;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US3 (FR-010 a FR-012, decisión 5, T039): carga a bordo en kg y m3.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

test('FR-011: al programar se guardan los kg y m3 convertidos de cada residuo', function () {
    $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->pickupPayload($this->s->requestCDelegated),
    ]));

    $tonItem = TransportScheduleItem::query()->where('waste_service_request_item_id', $this->s->requestC->items()->first()->id)->firstOrFail();
    $ltItem = TransportScheduleItem::query()->where('waste_service_request_item_id', $this->s->requestCDelegated->items()->first()->id)->firstOrFail();

    expect((float) $tonItem->estimated_weight_kg)->toBe(500.0)
        ->and($tonItem->estimated_volume_m3)->toBeNull()
        ->and($ltItem->estimated_weight_kg)->toBeNull()
        ->and((float) $ltItem->estimated_volume_m3)->toBe(0.4);
});

test('FR-012/decisión 5: la carga sube en recolecciones y baja en el descargue; el exceso solo advierte (200)', function () {
    $heavy = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, WasteServiceRequest::FLOW_DIRECT, [['KG', 900]]);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->pickupPayload($heavy),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $response = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk();
    $stops = $response->json('collection_route.stops');

    // B lleva 300 KG (sin dato de volumen) y 2 M3 (sin dato de peso).
    expect($stops[0]['load_after'])->toMatchArray(['kg' => 300, 'm3' => 2, 'missing_weight' => true, 'missing_volume' => true])
        ->and($stops[1]['load_after'])->toMatchArray(['kg' => 1200, 'm3' => 2, 'missing_volume' => true])
        ->and($stops[2]['load_after'])->toMatchArray(['kg' => 0, 'm3' => 0, 'missing_weight' => false, 'missing_volume' => false]);

    $warnings = collect($response->json('collection_route.warnings'));
    expect($warnings->where('code', 'CAPACITY_EXCEEDED_KG')->pluck('stop_id')->all())->toBe([$stops[1]['id']])
        ->and($warnings->where('code', 'MISSING_WEIGHT')->pluck('stop_id')->all())->toBe([$stops[0]['id']])
        ->and($warnings->where('code', 'MISSING_VOLUME')->pluck('stop_id')->values()->all())->toBe([$stops[0]['id'], $stops[1]['id']])
        ->and($warnings->where('code', 'CAPACITY_EXCEEDED_M3'))->toBeEmpty();

    expect($response->json('collection_route.max_load_kg'))->toEqual(1200)
        ->and($response->json('collection_route.has_missing_weight'))->toBeTrue();
});

test('US1-3: una recolección para otra planta sigue a bordo después del primer descargue', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->pickupPayload($this->s->requestCDelegated),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]));

    $stops = $this->actingAs($this->s->subgestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->json('collection_route.stops');

    // C (cadena) baja en la planta del Gestor; la delegada solo en la del Subgestor.
    expect($stops[0]['unload_stop_id'])->toBe($stops[2]['id'])
        ->and($stops[1]['unload_stop_id'])->toBe($stops[3]['id'])
        ->and($stops[2]['load_after'])->toMatchArray(['kg' => 0, 'm3' => 0.4])
        ->and($stops[3]['load_after'])->toMatchArray(['kg' => 0, 'm3' => 0]);
});

test('US3-6: vehículo sin capacidad registrada -> capacity null y sin advertencia de exceso', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));

    $response = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk();

    expect($response->json('collection_route.vehicle.capacity_kg'))->toBeNull()
        ->and($response->json('collection_route.vehicle.capacity_m3'))->toBeNull()
        ->and(collect($response->json('collection_route.warnings'))->whereIn('code', ['CAPACITY_EXCEEDED_KG', 'CAPACITY_EXCEEDED_M3']))->toBeEmpty();
});
