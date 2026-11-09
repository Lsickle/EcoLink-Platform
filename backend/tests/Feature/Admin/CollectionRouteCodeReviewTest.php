<?php

use App\Models\GeneratorGestorRelationship;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012: hallazgos de /code-review del 2026-11-09 sobre el backend del
// planificador de recorridos (FR-004, FR-018, FR-020, FR-023, FR-027, FR-032).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
});

/** Paradas actuales del recorrido como payload (para reenviarlas). */
function rvStopsPayload(TransportRoute $route): array
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->with('transportSchedule.items')->get()
        ->map(fn (TransportRouteStop $stop) => $stop->isPickup()
            ? [
                'stop_type' => 'PICKUP', 'transport_schedule_id' => $stop->transport_schedule_id,
                'service_request_id' => $stop->transportSchedule->waste_service_request_id,
                'items' => $stop->transportSchedule->items->map(fn (TransportScheduleItem $item) => ['waste_service_request_item_id' => $item->waste_service_request_item_id, 'scheduled_quantity' => (float) $item->scheduled_quantity])->all(),
            ]
            : ['stop_type' => 'UNLOAD', 'id' => $stop->id, 'unload_branch_id' => $stop->unload_branch_id])
        ->all();
}

function rvPut($test, TransportRoute $route, array $stops, array $header = [])
{
    return $test->actingAs($test->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [
        ...$test->s->routePayload($stops, $header), 'expected_version' => $route->fresh()->version,
    ]);
}

function rvConfirmedRoute($test): TransportRoute
{
    $route = $test->s->createRoute($test, $test->s->gestorUser, $test->s->routePayload([
        $test->s->pickupPayload($test->s->requestA),
        $test->s->pickupPayload($test->s->requestB),
        $test->s->unloadPayload($test->s->plant1),
    ]));

    return $test->s->confirmRoute($test, $test->s->gestorUser, $route);
}

test('FR-020/FR-023: reprogramar un Confirmado dejando una recolección sin descargue responde 422 por parada', function () {
    $route = rvConfirmedRoute($this);
    $stops = rvStopsPayload($route);
    // La recolección B queda después del único descargue: sin descargue posterior.
    [$stops[1], $stops[2]] = [$stops[2], $stops[1]];

    $response = rvPut($this, $route, $stops)->assertUnprocessable();

    expect(array_keys($response->json('errors')))->toBe(['stops.2.unload_stop_id']);
    expect(TransportRouteStop::query()->where('transport_route_id', $route->id)->whereNull('unload_stop_id')->where('stop_type', 'PICKUP')->count())->toBe(0);
});

test('FR-020/FR-023: reprogramar un Confirmado con un vínculo inactivo responde 422 en esa parada', function () {
    $route = rvConfirmedRoute($this);
    GeneratorGestorRelationship::query()->where('generator_organization_id', $this->s->generatorB->id)->update(['is_active' => false]);

    $errors = rvPut($this, $route, rvStopsPayload($route))->assertUnprocessable()->json('errors');

    expect(array_keys($errors))->toBe(['stops.1.service_request_id'])
        ->and($errors['stops.1.service_request_id'][0])->toContain('vínculo');

    // Quitar la recolección inválida sí se puede.
    $stops = rvStopsPayload($route);
    unset($stops[1]);
    rvPut($this, $route, array_values($stops))->assertOk();
});

test('FR-027: En ruta exige que cada recolección tenga un descargue asignado', function () {
    $route = rvConfirmedRoute($this);
    TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', 'PICKUP')->orderBy('stop_sequence')->limit(1)->update(['unload_stop_id' => null]);

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->fresh()->version])
        ->assertUnprocessable()->assertJsonValidationErrors('stops.0.unload_stop_id');

    expect($route->fresh()->statusCode())->toBe('CONF');
});

test('FR-018: el Generador no ve la programación cancelada de un recorrido que nunca se confirmó', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/cancel", ['expected_version' => $route->fresh()->version, 'reason' => 'Ya no va.'])->assertOk();

    $collections = $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/service-requests/{$this->s->requestA->id}")->assertOk()->json('service_request.collections');

    expect($collections)->toBe([]);
});

test('FR-018: el Generador sí ve la programación cancelada de un recorrido que llegó a confirmarse', function () {
    $route = rvConfirmedRoute($this);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/cancel", ['expected_version' => $route->fresh()->version, 'reason' => 'Vehículo varado.'])->assertOk();

    $collections = $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/service-requests/{$this->s->requestA->id}")->assertOk()->json('service_request.collections');

    expect($collections)->toHaveCount(1)->and($collections[0]['status'])->toBe('CANCELLED');
});

test('editar sin start_branch_id conserva el punto de partida del recorrido; la base del vehículo solo aplica al crear', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ], ['start_branch_id' => $this->s->plant2->id]));

    $payload = $this->s->routePayload(rvStopsPayload($route));
    unset($payload['start_branch_id']);

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", [...$payload, 'expected_version' => $route->fresh()->version])->assertOk();

    expect($route->fresh()->start_branch_id)->toBe($this->s->plant2->id);
});

test('quitar una recolección y volver a agregarla sin transport_schedule_id en el mismo PUT no choca con sus propios residuos', function (bool $confirmed) {
    $route = $confirmed ? rvConfirmedRoute($this) : $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $stops = rvStopsPayload($route);
    $oldScheduleId = $stops[0]['transport_schedule_id'];
    unset($stops[0]['transport_schedule_id']);

    $response = rvPut($this, $route, $stops)->assertOk();

    $newScheduleId = $response->json('collection_route.stops.0.transport_schedule_id');
    expect($newScheduleId)->not->toBe($oldScheduleId)
        ->and(TransportScheduleItem::query()->where('transport_schedule_id', $newScheduleId)->where('is_active', true)->count())->toBe(1)
        ->and(TransportSchedule::withTrashed()->find($oldScheduleId)->items()->withTrashed()->where('is_active', true)->count())->toBe(0);
})->with(['Borrador' => false, 'Confirmado' => true]);

test('el fin de la franja de recolección debe ser posterior a su inicio (422 por parada)', function () {
    $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB, [
            'pickup_window_start' => now()->addDay()->setTime(14, 0)->toIso8601ZuluString(),
            'pickup_window_end' => now()->addDay()->setTime(13, 0)->toIso8601ZuluString(),
        ]),
        $this->s->unloadPayload($this->s->plant1),
    ]))->assertUnprocessable()->assertOnlyJsonValidationErrors('stops.1.pickup_window_end');
});

test('US8 (R12, data-model): el regreso a la base es opcional, sin él el total no es parcial si todos los tramos tienen km', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 12.5]),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 10]),
    ]));

    expect($route->fresh()->km_is_partial)->toBeFalse()
        ->and((float) $route->fresh()->total_km)->toBe(22.5);
});
