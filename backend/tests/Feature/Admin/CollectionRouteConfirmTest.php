<?php

use App\Models\GeneratorGestorRelationship;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US5 (FR-020, FR-022, SC-006, research R5, T045): confirmar.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
});

function ccConfirm($test, TransportRoute $route, $actor = null)
{
    return $test->actingAs($actor ?? $test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version]);
}

test('FR-020: sin recolecciones o con recolecciones sin descargue no se confirma (422 con la lista)', function () {
    $empty = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)]));
    ccConfirm($this, $empty)->assertUnprocessable()->assertJsonValidationErrors('stops');

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($this->s->requestB),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));

    $response = ccConfirm($this, $route)->assertUnprocessable();
    expect(array_keys($response->json('errors')))->toBe(['stops.2.unload_stop_id']);
    expect($route->fresh()->statusCode())->toBe('BOR');
});

test('FR-020: revalida solicitud aprobada, vínculo, cartera y recursos', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    GeneratorGestorRelationship::query()->where('generator_organization_id', $this->s->generatorB->id)->update(['is_active' => false]);
    scrForceStatus($this->s->requestA, 'CANCELLED');
    $this->s->driver->forceFill(['is_active' => false])->save();
    $this->s->vehicle->forceFill(['operational_status' => 'OUT_OF_SERVICE'])->save();

    $errors = ccConfirm($this, $route)->assertUnprocessable()->json('errors');

    expect($errors)->toHaveKeys(['stops.0.service_request_id', 'stops.1.service_request_id', 'vehicle_id', 'transport_personnel_id'])
        ->and($errors['stops.1.service_request_id'][0])->toContain('vínculo');
    expect(UnloadRequest::query()->count())->toBe(0);
});

test('FR-022/SC-006: confirma, pasa recolecciones a CONF y crea una UR SUBMITTED por planta con líneas por residuo', function () {
    $arrival = now()->addDay()->setTime(16, 0);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1, ['planned_arrival_at' => $arrival->toIso8601ZuluString()]),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant2),
        // Segunda visita a la planta 1: sigue siendo UNA Solicitud de Descargue.
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $response = ccConfirm($this, $route)->assertOk()->assertJsonPath('collection_route.status.code', 'CONF');

    expect($response->json('unload_requests'))->toHaveCount(2);
    expect(TransportSchedule::query()->whereIn('id', $route->stops()->pluck('transport_schedule_id')->filter())->get()->map->transportStatus->pluck('code')->unique()->all())->toBe(['CONF']);

    $plant1 = UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $this->s->plant1->id)->firstOrFail();
    expect($plant1->unloadRequestStatus->code)->toBe('SUBMITTED')
        ->and($plant1->carrier_organization_id)->toBe($this->s->gestor->id)
        ->and($plant1->transport_schedule_id)->toBeNull()
        // Revisión de seguridad 2026-11-09 (ALTO 1): la sede de origen va solo en las líneas.
        ->and($plant1->origin_branch_id)->toBeNull()
        ->and($plant1->vehicle_id)->toBe($this->s->vehicle->id)
        ->and($plant1->transport_personnel_id)->toBe($this->s->driver->id)
        ->and($plant1->assistant_personnel_id)->toBe($this->s->assistant->id)
        ->and($plant1->estimated_arrival_at->toIso8601ZuluString())->toBe($arrival->toIso8601ZuluString());

    $lines = UnloadRequestItem::query()->where('unload_request_id', $plant1->id)->get();
    expect($lines)->toHaveCount(1)
        ->and($lines[0]->generator_organization_id)->toBe($this->s->generatorA->id)
        ->and($lines[0]->origin_branch_id)->toBe($this->s->branchA->id)
        ->and($lines[0]->transport_schedule_item_id)->not->toBeNull()
        ->and((float) $lines[0]->requested_quantity)->toBe(120.0);

    $plant2 = UnloadRequest::query()->where('transport_route_id', $route->id)->where('receiving_branch_id', $this->s->plant2->id)->firstOrFail();
    expect($plant2->items()->count())->toBe(2);
});

test('FR-022: con recolecciones de varias sedes para la misma planta, la cabecera no fija sede de origen', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    ccConfirm($this, $route)->assertOk();

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    expect($unloadRequest->origin_branch_id)->toBeNull()
        ->and($unloadRequest->items()->pluck('generator_organization_id')->unique()->sort()->values()->all())
        ->toBe(collect([$this->s->generatorA->id, $this->s->generatorB->id])->sort()->values()->all());
});

test('confirmar dos veces no duplica (estado y versión)', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $version = $route->version;

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $version])->assertOk();
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $version])->assertStatus(409);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])->assertUnprocessable();

    expect(UnloadRequest::query()->where('transport_route_id', $route->id)->count())->toBe(1);
});

test('la cadena: la UR del Subgestor en la planta del Gestor queda para que el Gestor la decida', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    ccConfirm($this, $route, $this->s->subgestorUser)->assertOk();

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    expect($unloadRequest->carrier_organization_id)->toBe($this->s->subgestor->id)
        ->and($unloadRequest->pendingDeciderOrganizationId())->toBe($this->s->gestor->id);
});
