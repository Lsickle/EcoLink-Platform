<?php

use App\Models\Branch;
use App\Models\UnloadRequest;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (FR-014, FR-024, SC-005, D9/D10, research R7, T083): ninguna
// vista nueva muestra coordenadas que hoy no se ven en las listas.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

/** Recorrido Confirmado del Subgestor con una recolección de cadena, una delegada y sus plantas. */
function geoSubgestorRoute($test)
{
    $s = $test->s;
    $route = $s->createRoute($test, $s->subgestorUser, $s->subgestorRoutePayload([
        $s->pickupPayload($s->requestC),
        $s->unloadPayload($s->plant1),
        $s->pickupPayload($s->requestCDelegated),
        $s->unloadPayload($s->subgestorPlant),
    ]));

    return $s->confirmRoute($test, $s->subgestorUser, $route);
}

test('FR-014/SC-005: el Gestor de la cadena ve location solo de SUS recolecciones y plantas, sin base, tramos, km ni capacidades', function () {
    $route = geoSubgestorRoute($this);

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');

    expect($view['read_only'])->toBeTrue()
        ->and($view['stops'])->toHaveCount(2)
        ->and($view['stops'][0]['branch']['location'])->toBe(['status' => 'CONFIRMED', 'latitude' => 4.8617, 'longitude' => -74.0322])
        ->and($view['stops'][1]['unload_branch']['location'])->toBe(['status' => 'CONFIRMED', 'latitude' => 4.7059, 'longitude' => -74.2302]);

    foreach (['start_branch', 'km_calculation', 'missing_locations', 'capabilities', 'return_leg_km', 'return_leg_geometry', 'total_km', 'total_duration_seconds'] as $key) {
        expect($view)->not->toHaveKey($key);
    }

    $json = json_encode($view);
    expect($json)->not->toContain('leg_')
        ->and($json)->not->toContain('-74.13')     // planta del Subgestor (delegada)
        ->and($json)->not->toContain('-74.1');     // base del Subgestor (4.65, -74.10)

    // En el listado tampoco.
    $list = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes')->assertOk()->json('data');
    expect(json_encode($list))->not->toContain('-74.13')->not->toContain('leg_geometry');
});

test('FR-014: una sede ajena sin confirmar no envía coordenadas al Gestor de la cadena', function () {
    $this->s->withPendingLocation($this->s->branchC, 4.9, -74.0);
    $route = geoSubgestorRoute($this);

    $view = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');
    expect($view['stops'][0]['branch']['location'])->toBe(['status' => 'PENDING', 'latitude' => null, 'longitude' => null]);
});

test('D9/D10: el Generador no recibe latitude, longitude ni leg_geometry en su solicitud ni en sus Solicitudes de Descargue', function () {
    $route = geoSubgestorRoute($this);
    $direct = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA), $this->s->unloadPayload($this->s->plant1)]));
    $this->s->confirmRoute($this, $this->s->gestorUser, $direct);

    $responses = [
        $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/service-requests/{$this->s->requestC->id}")->assertOk(),
        $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/service-requests/{$this->s->requestCDelegated->id}")->assertOk(),
        $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/service-requests/{$this->s->requestA->id}")->assertOk(),
        $this->actingAs($this->s->generatorCUser)->getJson('/api/admin/unload-requests')->assertOk(),
        $this->actingAs($this->s->generatorAUser)->getJson('/api/admin/unload-requests')->assertOk(),
    ];

    foreach (UnloadRequest::query()->whereIn('transport_route_id', [$route->id, $direct->id])->get() as $unloadRequest) {
        $responses[] = $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}");
    }

    foreach ($responses as $response) {
        $json = json_encode($response->json());
        expect($json)->not->toContain('"latitude"')
            ->and($json)->not->toContain('"longitude"')
            ->and($json)->not->toContain('leg_geometry')
            ->and($json)->not->toContain('suggested_latitude');
    }

    // En la cadena y la delegada, C no ve la planta (D9/D10).
    expect(json_encode($responses[0]->json()))->not->toContain('Planta Mosquera')
        ->and(json_encode($responses[1]->json()))->not->toContain('Acopio Subgestor');
});

test('R7: la serialización genérica de una sede nunca lleva coordenadas', function () {
    $array = Branch::query()->find($this->s->plant1->id)->toArray();

    expect($array)->not->toHaveKey('latitude')
        ->and($array)->not->toHaveKey('longitude')
        ->and($array)->not->toHaveKey('suggested_latitude')
        ->and($array)->not->toHaveKey('location_confirmed_by');
});

test('FR-024: GET /branches/{id}/location de una sede ajena sin relación es 404', function () {
    $this->actingAs($this->s->subgestorUser)->getJson("/api/admin/branches/{$this->s->branchA->id}/location")->assertNotFound();
    $this->actingAs($this->s->generatorBUser)->getJson("/api/admin/branches/{$this->s->plant1->id}/location")->assertNotFound();
});
