<?php

use App\Models\Branch;
use App\Services\Geo\FakeRouteOptimizer;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US4, FR-016 a FR-019, contracts "POST /collection-routes/{id}/suggest-order", T093).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->url = "/api/admin/collection-routes/{$this->route->id}/suggest-order";
});

test('FR-017: no guarda nada y devuelve la propuesta', function () {
    $version = $this->route->fresh()->version;

    $proposal = $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $version])->assertOk()->json('proposal');

    expect($proposal)->toHaveKeys(['based_on_version', 'stops', 'km_current', 'km_proposed', 'km_difference', 'duration_current_seconds', 'duration_proposed_seconds', 'compared_stops_count', 'issues', 'unload_changes', 'attribution'])
        ->and($this->route->fresh()->version)->toBe($version);
});

test('cambio visible (b): 409 si expected_version no coincide', function () {
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => 999])
        ->assertStatus(409)->assertJsonStructure(['message', 'collection_route']);
});

test('422 con el código del contrato; 503 ROUTING_* sin proveedor', function () {
    $this->s->withoutLocation($this->s->base);
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(422)->assertJsonPath('code', 'BASE_WITHOUT_LOCATION')->assertJsonValidationErrors('start_branch_id');
    $this->s->confirmLocation($this->s->base, 4.6782, -74.1469);

    app(FakeRouteOptimizer::class)->failWith('unavailable');
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_UNAVAILABLE');

    app(FakeRouteOptimizer::class)->failWith('rejected');
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(422)->assertJsonPath('code', 'UNROUTABLE_POINT');

    config(['services.geo.optimizer' => 'ors', 'services.ors.api_key' => null]);
    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_NOT_CONFIGURED');
});

test('FR-024: solo la programadora; el Gestor de la cadena y el Generador reciben 403', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([$this->s->pickupPayload($this->s->requestC), $this->s->unloadPayload($this->s->plant1)]));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/suggest-order", ['expected_version' => $route->fresh()->version])->assertForbidden();
    $this->actingAs($this->s->generatorAUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])->assertForbidden();
});

test('contracts: throttle route-optimization de 6 por minuto', function () {
    foreach (range(1, 6) as $attempt) {
        $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])->assertOk();
    }

    $this->actingAs($this->s->gestorUser)->postJson($this->url, ['expected_version' => $this->route->fresh()->version])->assertStatus(429);
});

test('SC-003: 50 recolecciones con el fake en menos de 15 s', function () {
    // SC-003 mide el rendimiento con 50 paradas. El tope real del plan
    // gratuito de ORS (34 por defecto, verificado el 2026-11-10: cada
    // recolección cuenta como 2 ubicaciones y el máximo es 70) es
    // configuración del proveedor, no de este escenario.
    config(['services.ors.max_optimization_stops' => 50]);

    $approval = $this->s->requestA->items()->first()->wasteTreatmentApproval;
    $requests = collect(range(1, 50))->map(function (int $i) use ($approval) {
        $branch = Branch::factory()->create(['organization_id' => $this->s->generatorA->id]);
        $this->s->confirmLocation($branch, 4.60 + $i * 0.005, -74.10 + ($i % 7) * 0.01);

        return $this->s->approvedRequest($this->s->generatorA, $branch, 'DIRECT', [['KG', 1]], reuseApproval: $approval);
    });
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        ...$requests->map(fn ($request) => $this->s->pickupPayload($request))->all(),
        $this->s->unloadPayload($this->s->plant1),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));

    $started = microtime(true);
    $proposal = $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/suggest-order", ['expected_version' => $route->fresh()->version])->assertOk()->json('proposal');

    expect(microtime(true) - $started)->toBeLessThan(15)
        ->and(collect($proposal['stops'])->where('stop_type', 'PICKUP'))->toHaveCount(50);
});
