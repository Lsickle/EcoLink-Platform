<?php

use App\Jobs\CalculateRouteKmJob;
use App\Models\TransportRoute;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\RouteLegsResult;
use App\Services\Geo\FakeRoutingService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (research R4.3, T068): el job contra un PUT simultáneo.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

test('R4: un PUT que llega entre legs() y la escritura gana; el job descarta y el editor no recibe un 409 espurio', function () {
    Queue::fake();
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]))->fresh();
    $version = $route->version;

    $this->app->instance(RoutingService::class, new class($route->id) extends FakeRoutingService
    {
        public function __construct(private readonly int $routeId) {}

        public function legs(array $points): RouteLegsResult
        {
            // Simula el PUT concurrente: otro guardado sube la versión.
            TransportRoute::query()->whereKey($this->routeId)->increment('version');

            return parent::legs($points);
        }
    });

    $job = new CalculateRouteKmJob($route->id, $version);
    $job->forceFinalAttempt = true;
    app()->call([$job, 'handle']);

    expect(RouteKmHelpers::stops($route)[0]->leg_km)->toBeNull()
        ->and($route->fresh()->version)->toBe($version + 1);

    $this->app->forgetInstance(RoutingService::class);
    [$pickup, $unload] = RouteKmHelpers::stops($route);
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", RouteKmHelpers::reorderPayload($this->s, $route, [
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $pickup->transport_schedule_id]),
        $this->s->unloadPayload($this->s->plant1, ['id' => $unload->id]),
    ]))->assertOk();
});

test('R4: el job que termina no sube la versión, así el editor abierto guarda sin 409', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $versionSeenByEditor = $this->s->gestorUser ? $route->fresh()->version : null;
    [$pickup, $unload] = RouteKmHelpers::stops($route);

    // El km ya llegó (cola sync); el editor guarda con la versión que tenía.
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $pickup->transport_schedule_id, 'leg_km' => 999, 'leg_km_source' => 'CALCULATED']),
        $this->s->unloadPayload($this->s->plant1, ['id' => $unload->id, 'leg_km_source' => 'CALCULATED']),
    ], ['expected_version' => $versionSeenByEditor]))->assertOk();

    // Un editor con km viejos no pisa los calculados.
    expect((float) RouteKmHelpers::stops($route)[0]->leg_km)->toBe((float) $pickup->leg_km)
        ->and(RouteKmHelpers::stops($route)[0]->leg_km_source)->toBe('CALCULATED');
});
