<?php

use App\Jobs\CalculateRouteKmJob;
use App\Models\TransportRoute;
use App\Services\Geo\GeoMath;
use App\Services\RouteKmService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (US2, FR-008, FR-010, research R4, T060): firmas por tramo,
// invalidación al guardar y despacho del cálculo en la cola geo.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    $this->stops = fn () => [
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ];
});

test('R4: al guardar con algo calculable queda PENDING con km_calc_version y despacha el job afterCommit en la cola geo', function () {
    Queue::fake();
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload(($this->stops)()));

    $route->refresh();
    expect($route->km_calc_status)->toBe('PENDING')
        ->and($route->km_calc_version)->toBe($route->version)
        ->and(collect(RouteKmHelpers::stops($route))->pluck('leg_km')->all())->toBe([null, null, null]);

    Queue::assertPushedOn('geo-routing', CalculateRouteKmJob::class, fn (CalculateRouteKmJob $job) => $job->routeId === $route->id && $job->version === $route->version);
});

test('FR-008: base -> paradas -> base calculados con la firma sha256(proveedor|perfil|origen|destino) a 6 decimales', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload(($this->stops)()))->fresh();
    [$a, $b, $unload] = RouteKmHelpers::stops($route);

    expect((float) $a->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->base, $this->s->branchA))
        ->and($a->leg_km_source)->toBe('CALCULATED')
        ->and($a->leg_km_provider)->toBe('fake')
        ->and($a->leg_duration_seconds)->toBeGreaterThan(0)
        ->and($a->leg_geometry)->not->toBeNull()
        ->and($a->leg_km_signature)->toBe(GeoMath::legSignature('fake', 'driving-hgv', $this->s->base->fresh()->confirmedPoint(), $this->s->branchA->fresh()->confirmedPoint()))
        ->and((float) $unload->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->branchB, $this->s->plant1))
        ->and((float) $route->return_leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->plant1, $this->s->base))
        ->and($route->return_leg_km_source)->toBe('CALCULATED')
        ->and($route->km_calc_status)->toBe('DONE')
        ->and($route->km_is_partial)->toBeFalse();
});

test('US2-5: reordenar recalcula los calculados para el nuevo orden y conserva los manuales', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB, ['leg_km' => 15, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    [$a, $b, $unload] = RouteKmHelpers::stops($route);

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", RouteKmHelpers::reorderPayload($this->s, $route, [
        $this->s->pickupPayload($this->s->requestB, ['transport_schedule_id' => $b->transport_schedule_id, 'leg_km' => 15, 'leg_km_source' => 'MANUAL']),
        $this->s->pickupPayload($this->s->requestA, ['transport_schedule_id' => $a->transport_schedule_id, 'leg_km_source' => 'CALCULATED']),
        $this->s->unloadPayload($this->s->plant1, ['id' => $unload->id, 'leg_km_source' => 'CALCULATED']),
    ]))->assertOk();

    [$first, $second, $third] = RouteKmHelpers::stops($route);
    expect($first->id)->toBe($b->id)
        ->and((float) $first->leg_km)->toBe(15.0)
        ->and($first->leg_km_source)->toBe('MANUAL')
        ->and((float) $second->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->branchB, $this->s->branchA))
        ->and((float) $third->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->branchA, $this->s->plant1));
});

test('R4: cambiar la base o reconfirmar una sede vacía y recalcula los calculados', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload(($this->stops)()));
    $before = (float) RouteKmHelpers::stops($route)[0]->leg_km;

    $this->s->confirmLocation($this->s->branchA, 4.7600, -74.0500);
    app(RouteKmService::class)->recalculateWithoutBump($route->id);

    expect((float) RouteKmHelpers::stops($route)[0]->leg_km)->not->toBe($before)
        ->and((float) RouteKmHelpers::stops($route)[0]->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->base, $this->s->branchA));
});

test('P1: una sede PENDING con su punto anterior NO es calculable', function () {
    $this->s->branchA->forceFill(['location_status' => 'PENDING'])->save();

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload(($this->stops)()))->fresh();
    [$a, $b, $unload] = RouteKmHelpers::stops($route);

    expect($a->leg_km)->toBeNull()
        ->and($b->leg_km)->toBeNull()
        ->and($unload->leg_km)->not->toBeNull()
        ->and($route->km_calc_status)->toBe('PARTIAL')
        ->and($route->km_is_partial)->toBeTrue();
});

test('R4: en un recorrido Cancelado no se despacha cálculo', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload(($this->stops)()));
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/cancel", ['expected_version' => $route->fresh()->version, 'reason' => 'Prueba'])->assertOk();

    Queue::fake();
    app(RouteKmService::class)->recalculateWithoutBump($route->id);

    Queue::assertNotPushed(CalculateRouteKmJob::class);
    expect(TransportRoute::query()->find($route->id)->km_calc_status)->toBe('DONE');
});
