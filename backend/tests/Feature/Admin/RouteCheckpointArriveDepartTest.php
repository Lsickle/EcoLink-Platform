<?php

use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (US1, T013, FR-002 a FR-009, CU-037.3, CU-035.5, RN-186):
// llegada y salida por punto, con orden estricto en cada punto (aclaración 4)
// y sin orden obligatorio entre puntos (research R4).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

function cpPost($test, TransportRouteStop $stop, string $action, array $body = [])
{
    $route = $test->m->route->fresh();

    return $test->actingAs($test->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/{$action}", [
        'expected_version' => $route->version, ...$body,
    ]);
}

function cpActive(TransportRouteStop $stop, string $type): ?TransportRouteCheckpoint
{
    return TransportRouteCheckpoint::query()->where('transport_route_stop_id', $stop->id)->where('checkpoint_type', $type)->whereNull('voided_at')->first();
}

test('CU-037.3 / FR-002 / FR-003 / RN-186: arrive en una recolección guarda la hora del servidor, el usuario y el punto', function () {
    Carbon::setTestNow('2026-11-12 15:42:00'); // 10:42 en Bogotá

    $response = $this->m->arrive($this->m->pickupA)->assertOk();

    $arrival = cpActive($this->m->pickupA, 'ARRIVAL');
    expect($arrival)->not->toBeNull()
        ->and($arrival->recorded_at->equalTo(Carbon::parse('2026-11-12 15:42:00')))->toBeTrue()
        ->and($arrival->recorded_by)->toBe($this->m->s->gestorUser->id)
        ->and($arrival->source)->toBe('USER')
        ->and($arrival->transport_route_id)->toBe($this->m->route->id)
        ->and($response->json('collection_route.version'))->toBe($this->m->route->fresh()->version);
});

test('FR-005: una segunda llegada -> 422 ALREADY_RECORDED con la hora existente (Bogotá) y recorded_at; una sola marca', function () {
    Carbon::setTestNow('2026-11-12 15:42:00');
    $this->m->arrive($this->m->pickupA)->assertOk();
    Carbon::setTestNow('2026-11-12 15:50:00');

    $response = $this->m->arrive($this->m->pickupA)->assertUnprocessable()
        ->assertJsonPath('code', 'ALREADY_RECORDED')
        ->assertJsonPath('recorded_at', '2026-11-12T15:42:00.000000Z');

    expect($response->json('errors.stop.0'))->toContain('10:42')
        ->and(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->count())->toBe(1);
});

test('FR-006: collect, not-collected y la recepción del descargue sin llegada -> 422 ARRIVAL_REQUIRED, sin cambiar la parada', function () {
    cpPost($this, $this->m->pickupA, 'collect', ['items' => $this->m->items($this->m->pickupA)])
        ->assertUnprocessable()->assertJsonPath('code', 'ARRIVAL_REQUIRED');
    cpPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])
        ->assertUnprocessable()->assertJsonPath('code', 'ARRIVAL_REQUIRED');
    // Spec 015 (FR-016, T012): "Descargado" pasó a la recepción del punto, con la misma exigencia.
    UnloadReceptionScenario::receptionResponse($this, $this->m->unload, $this->m->s->gestorUser)
        ->assertUnprocessable()->assertJsonPath('code', 'ARRIVAL_REQUIRED');

    expect($this->m->pickupA->fresh()->execution_status)->toBe('PENDING')
        ->and($this->m->pickupB->fresh()->execution_status)->toBe('PENDING')
        ->and($this->m->unload->fresh()->unloadReception)->toBeNull();
});

test('FR-007 / FR-008: depart sin llegada -> ARRIVAL_REQUIRED; sin resultado -> OUTCOME_REQUIRED; Recogido sin firmar -> MANIFEST_NOT_SIGNED; firmado -> 200', function () {
    $this->m->depart($this->m->pickupA)->assertUnprocessable()->assertJsonPath('code', 'ARRIVAL_REQUIRED');

    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->depart($this->m->pickupA)->assertUnprocessable()->assertJsonPath('code', 'OUTCOME_REQUIRED');

    $manifest = $this->m->collect($this->m->pickupA);
    $response = $this->m->depart($this->m->pickupA)->assertUnprocessable()
        ->assertJsonPath('code', 'MANIFEST_NOT_SIGNED')
        ->assertJsonPath('manifest_load.id', $manifest->id)
        ->assertJsonPath('manifest_load.manifest_number', $manifest->manifest_number)
        ->assertJsonPath('manifest_load.status.code', 'GENERATED');
    expect($response->json('message'))->toContain($manifest->manifest_number);

    $this->m->signBoth($manifest);
    Carbon::setTestNow('2026-11-12 16:10:00');
    $this->m->depart($this->m->pickupA)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');

    expect(cpActive($this->m->pickupA, 'DEPARTURE')->recorded_at->equalTo(Carbon::parse('2026-11-12 16:10:00')))->toBeTrue();

    $this->m->depart($this->m->pickupA)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED');
});

test('US1-6: la salida de un No recogido no exige manifiesto', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    cpPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'No había nadie.'])->assertOk();

    $this->m->depart($this->m->pickupB)->assertOk();
    expect(cpActive($this->m->pickupB, 'DEPARTURE'))->not->toBeNull();
});

test('FR-002 / R4: llegada y salida en un descargue, sin orden obligatorio entre puntos (se llega al 2 antes que al 1)', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $this->m->arrive($this->m->pickupA)->assertOk();
    cpPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->signBoth($this->m->collect($this->m->pickupA));

    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (aclaración 8, FR-014a): un descargue sin recepción cerrada no sale.
    $this->m->depart($this->m->unload)->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_NOT_CLOSED');
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);
    $this->m->depart($this->m->unload)->assertOk();

    expect(cpActive($this->m->unload, 'ARRIVAL'))->not->toBeNull()
        ->and(cpActive($this->m->unload, 'DEPARTURE'))->not->toBeNull();
});

test('FR-009: arrive a una parada que ya no está pendiente y sin llegada -> 422 STOP_NOT_PENDING', function () {
    $this->m->pickupB->forceFill(['execution_status' => TransportRouteStop::STATUS_CANCELLED])->save();

    $this->m->arrive($this->m->pickupB)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');
    expect(cpActive($this->m->pickupB, 'ARRIVAL'))->toBeNull();
});

test('FR-009: arrive o depart con el recorrido Confirmado (sin salida del inicio) -> 422 ROUTE_NOT_EXECUTING', function () {
    $s = CollectionRouteScenario::make($this);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));
    $pickup = $route->stops()->firstOrFail();

    $s->arrive($this, $s->gestorUser, $route, $pickup)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_NOT_EXECUTING');
    $s->depart($this, $s->gestorUser, $route, $pickup)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_NOT_EXECUTING');
});

test('T061a (I1): una versión vieja no da 409 si la llegada es válida; 404 con una parada de otro recorrido; 403 a otra organización', function () {
    $route = $this->m->route->fresh();

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/arrive", ['expected_version' => $route->version - 1])
        ->assertOk();

    $other = $this->m->s->createRoute($this, $this->m->s->gestorUser, $this->m->s->routePayload([], ['vehicle_id' => $this->m->s->vehicleWithoutM3->id]));
    $foreignStop = TransportRouteStop::factory()->unload($this->m->s->plant1)->create(['transport_route_id' => $other->id, 'stop_sequence' => 1]);

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$foreignStop->id}/arrive", ['expected_version' => $route->version])->assertNotFound();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$foreignStop->id}/depart", ['expected_version' => $route->version])->assertNotFound();

    $this->actingAs($this->m->s->subgestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/arrive", ['expected_version' => $route->version])->assertForbidden();

    expect(TransportRouteCheckpoint::query()->where('transport_route_id', $route->id)->whereNotNull('transport_route_stop_id')->count())->toBe(1);
});
