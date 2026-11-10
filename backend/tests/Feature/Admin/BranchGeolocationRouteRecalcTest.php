<?php

use App\Jobs\CalculateRouteKmJob;
use App\Models\TransportRoute;
use App\Services\Geo\GeoDailyQuota;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (US2-3, contracts "Efecto en recorridos", T072): confirmar la
// ubicación de una sede recalcula los recorridos que la usan, sin subir su
// versión.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    $this->s->withoutLocation($this->s->branchA);
});

test('US2-3: confirmar la sede de una recolección completa los km de los recorridos BOR/CONF sin subir su versión', function () {
    $draft = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $other = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant2),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));
    $versions = [$draft->fresh()->version, $other->fresh()->version];
    $otherKm = RouteKmHelpers::stops($other)[0]->leg_km;

    expect(RouteKmHelpers::stops($draft)[0]->leg_km)->toBeNull();

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$this->s->branchA->id}/location/confirm", [
        'expected_location_version' => $this->s->branchA->fresh()->location_version, 'latitude' => 4.7417, 'longitude' => -74.0836, 'acknowledge_warnings' => true,
    ])->assertOk();

    expect((float) RouteKmHelpers::stops($draft)[0]->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->base, $this->s->branchA))
        ->and($draft->fresh()->version)->toBe($versions[0])
        ->and($draft->fresh()->km_calc_status)->toBe('DONE')
        ->and($other->fresh()->version)->toBe($versions[1])
        ->and(RouteKmHelpers::stops($other)[0]->leg_km)->toBe($otherKm);
});

test('T072: los recorridos Finalizados o Cancelados no se recalculan', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/cancel", ['expected_version' => $route->fresh()->version, 'reason' => 'Prueba'])->assertOk();
    $status = TransportRoute::query()->find($route->id)->km_calc_status;

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$this->s->branchA->id}/location/confirm", [
        'expected_location_version' => $this->s->branchA->fresh()->location_version, 'latitude' => 4.7417, 'longitude' => -74.0836, 'acknowledge_warnings' => true,
    ])->assertOk();

    expect(RouteKmHelpers::stops($route)[0]->leg_km)->toBeNull()
        ->and($route->fresh()->km_calc_status)->toBe($status);
});

test('M3 (revisión de seguridad 2026-11-10): si otra organización cambia la ubicación, el recorrido queda marcado con la fecha y un aviso', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $before = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');
    expect($before['branch_location_changed_at'])->toBeNull()
        ->and(collect($before['warnings'])->pluck('code'))->not->toContain('BRANCH_LOCATION_CHANGED');

    $this->travelTo(now()->setTime(10, 30));
    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$this->s->branchA->id}/location/confirm", [
        'expected_location_version' => $this->s->branchA->fresh()->location_version, 'latitude' => 4.7417, 'longitude' => -74.0836, 'acknowledge_warnings' => true,
    ])->assertOk();

    $after = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()->json('collection_route');
    $warning = collect($after['warnings'])->firstWhere('code', 'BRANCH_LOCATION_CHANGED');

    expect($after['branch_location_changed_at'])->toBe(now()->toJSON())
        ->and($warning)->not->toBeNull()
        ->and($warning['at'])->toBe(now()->toJSON())
        ->and($warning['message'])->toContain('La ubicación de una sede cambió; km recalculados');
});

test('M3: si la misma organización del recorrido confirma la ubicación, no se marca', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/branches/{$this->s->branchA->id}/location/confirm", [
        'expected_location_version' => $this->s->branchA->fresh()->location_version, 'latitude' => 4.7417, 'longitude' => -74.0836, 'acknowledge_warnings' => true,
    ])->assertOk();

    expect($route->fresh()->branch_location_changed_at)->toBeNull();
});

// Revisión 2026-11-10 [Media]: el recálculo que dispara `confirm` lo paga la
// organización que confirma, no la dueña del recorrido.
test('M2: confirmar la sede de un recorrido ajeno no consume el cupo diario de km de la organización dueña del recorrido', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $ownerKey = 'geo-daily-job:'.GeoDailyQuota::KM_JOBS.':org:'.$route->organization_id;
    $actorKey = 'geo-daily-job:'.GeoDailyQuota::KM_JOBS.':org:'.$this->s->generatorAUser->tenant_organization_id;
    $ownerBefore = RateLimiter::attempts($ownerKey);
    $actorBefore = RateLimiter::attempts($actorKey);

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$this->s->branchA->id}/location/confirm", [
        'expected_location_version' => $this->s->branchA->fresh()->location_version, 'latitude' => 4.7417, 'longitude' => -74.0836, 'acknowledge_warnings' => true,
    ])->assertOk();

    expect(RateLimiter::attempts($ownerKey))->toBe($ownerBefore)
        ->and(RateLimiter::attempts($actorKey))->toBe($actorBefore + 1)
        ->and($route->fresh()->km_calc_status)->toBe('DONE');
});

test('M2: varias confirmaciones seguidas de la misma sede encolan un solo recálculo por recorrido, con espera y cobrado a quien confirma', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    Queue::fake();

    foreach ([[4.7417, -74.0836], [4.7420, -74.0840], [4.7425, -74.0845]] as [$latitude, $longitude]) {
        $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$this->s->branchA->id}/location/confirm", [
            'expected_location_version' => $this->s->branchA->fresh()->location_version, 'latitude' => $latitude, 'longitude' => $longitude, 'acknowledge_warnings' => true,
        ])->assertOk();
    }

    Queue::assertPushed(CalculateRouteKmJob::class, 1);
    Queue::assertPushed(CalculateRouteKmJob::class, fn (CalculateRouteKmJob $job) => $job->routeId === $route->id
        && $job->chargeOrganizationId === (int) $this->s->generatorAUser->tenant_organization_id
        && $job->delay > 0);
});

// Decisión 2026-11-10: la marca se borra cuando la organización dueña del
// recorrido lo vuelve a guardar o lo confirma (vio el aviso).
function markRouteLocationChanged($test): TransportRoute
{
    $route = $test->s->createRoute($test, $test->s->gestorUser, $test->s->routePayload([
        $test->s->pickupPayload($test->s->requestA),
        $test->s->unloadPayload($test->s->plant1),
    ]));
    $test->actingAs($test->s->generatorAUser)->postJson("/api/admin/branches/{$test->s->branchA->id}/location/confirm", [
        'expected_location_version' => $test->s->branchA->fresh()->location_version, 'latitude' => 4.7417, 'longitude' => -74.0836, 'acknowledge_warnings' => true,
    ])->assertOk();

    expect($route->fresh()->branch_location_changed_at)->not->toBeNull();

    return $route->fresh();
}

test('Decisión 2026-11-10: guardar el recorrido (organización dueña) borra branch_location_changed_at', function () {
    $route = markRouteLocationChanged($this);

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [
        ...$this->s->routePayload([
            $this->s->pickupPayload($this->s->requestA),
            $this->s->unloadPayload($this->s->plant1),
        ]),
        'expected_version' => $route->version,
    ])->assertOk();

    expect($route->fresh()->branch_location_changed_at)->toBeNull();
});

test('Decisión 2026-11-10: confirmar el recorrido (organización dueña) borra branch_location_changed_at', function () {
    $route = markRouteLocationChanged($this);

    $this->s->confirmRoute($this, $this->s->gestorUser, $route);

    expect($route->fresh()->branch_location_changed_at)->toBeNull();
});
