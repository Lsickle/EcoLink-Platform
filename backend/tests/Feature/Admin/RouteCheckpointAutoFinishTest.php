<?php

use App\Models\CancellationReason;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (US1, T014, FR-010, aclaración 8, research R3): la salida del
// último punto pendiente finaliza el recorrido; "Finalizar" se retira (410).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

function afPost($test, TransportRouteStop $stop, string $action, array $body = [])
{
    $route = $test->m->route->fresh();

    return $test->actingAs($test->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/{$action}", [
        'expected_version' => $route->version, ...$body,
    ]);
}

test('FR-010: la salida del último punto deja FIN con finished_at = hora de la marca; las programaciones quedan en su estado final', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $this->m->depart($this->m->pickupA)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');

    $this->m->arrive($this->m->pickupB)->assertOk();
    afPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    // Salida intermedia: todavía falta el descargue.
    $this->m->depart($this->m->pickupB)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    expect($this->m->route->fresh()->finished_at)->toBeNull();

    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);

    Carbon::setTestNow('2026-11-12 18:30:00');
    $this->m->depart($this->m->unload)->assertOk()
        ->assertJsonPath('collection_route.status.code', 'FIN')
        ->assertJsonPath('collection_route.finished_at', '2026-11-12T18:30:00.000000Z');

    $route = $this->m->route->fresh();
    $departure = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->unload->id)->where('checkpoint_type', 'DEPARTURE')->sole();

    expect($route->statusCode())->toBe('FIN')
        ->and($route->finished_at->equalTo($departure->recorded_at))->toBeTrue()
        ->and($route->finished_by)->toBe($this->m->s->gestorUser->id)
        ->and(TransportSchedule::query()->find($this->m->pickupA->transport_schedule_id)->transportStatus->code)->toBe('FIN')
        ->and(TransportSchedule::query()->find($this->m->pickupB->transport_schedule_id)->transportStatus->code)->toBe('CANC');
});

test('FR-010 / R3: los puntos SKIPPED no cuentan (dos No recogido -> descargue SKIPPED -> la salida del último finaliza)', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    afPost($this, $this->m->pickupA, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->arrive($this->m->pickupB)->assertOk();
    afPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    expect($this->m->unload->fresh()->execution_status)->toBe('SKIPPED');

    $this->m->depart($this->m->pickupA)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    $this->m->depart($this->m->pickupB)->assertOk()->assertJsonPath('collection_route.status.code', 'FIN');
});

test('FR-010 / R3: los puntos CANCELLED no cuentan', function () {
    $this->m->pickupB->forceFill(['execution_status' => TransportRouteStop::STATUS_CANCELLED])->save();

    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $this->m->depart($this->m->pickupA)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);

    $this->m->depart($this->m->unload)->assertOk()->assertJsonPath('collection_route.status.code', 'FIN');
});

test('FR-010: POST …/finish -> 410 y el recorrido sigue En ruta', function () {
    $route = $this->m->route->fresh();

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/finish", ['expected_version' => $route->version])
        ->assertStatus(410)
        ->assertExactJson(['message' => 'El recorrido se finaliza al registrar la salida del último punto.']);

    expect($route->fresh()->statusCode())->toBe('EJEC');
});

test('T023a / aclaración 21: un descargue SKIPPED con llegada acepta la salida y el recorrido no finaliza hasta registrarla', function () {
    $this->m->arrive($this->m->unload)->assertOk();
    $this->m->arrive($this->m->pickupA)->assertOk();
    afPost($this, $this->m->pickupA, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->arrive($this->m->pickupB)->assertOk();
    afPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    expect($this->m->unload->fresh()->execution_status)->toBe('SKIPPED');

    $this->m->depart($this->m->pickupA)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    $response = $this->m->depart($this->m->pickupB)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    expect($this->m->route->fresh()->finished_at)->toBeNull()
        ->and($response->json('collection_route.stops.2.permissions.can_depart'))->toBeTrue();

    Carbon::setTestNow('2026-11-12 18:30:00');
    $this->m->depart($this->m->unload)->assertOk()
        ->assertJsonPath('collection_route.status.code', 'FIN')
        ->assertJsonPath('collection_route.finished_at', '2026-11-12T18:30:00.000000Z');
});

test('T023a / aclaración 21: un SKIPPED sin llegada sigue rechazando llegada y salida', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    afPost($this, $this->m->pickupA, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->arrive($this->m->pickupB)->assertOk();
    afPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    expect($this->m->unload->fresh()->execution_status)->toBe('SKIPPED');

    $this->m->arrive($this->m->unload)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');
    $this->m->depart($this->m->unload)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');
});

/**
 * T023b / aclaración 23: en la realidad una parada llega a CANCELLED durante
 * EJEC cuando el Generador cancela su solicitud con el recorrido En ruta
 * (`CollectionRouteLifecycle::removeCancelledServiceRequest`, vía
 * `POST /service-requests/{id}/cancel`). Aquí se recorre ese mismo camino.
 */
function afCancelRequestInRoute($test, $user, $serviceRequest): void
{
    $test->actingAs($user)->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no necesitamos la recolección.',
    ])->assertOk();
}

test('T023b / aclaración 23: un punto CANCELLED con llegada acepta la salida y el recorrido no finaliza hasta registrarla', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    afCancelRequestInRoute($this, $this->m->s->generatorBUser, $this->m->s->requestB);
    expect($this->m->pickupB->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_CANCELLED);

    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $this->m->depart($this->m->pickupA)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);

    $response = $this->m->depart($this->m->unload)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    $stopB = collect($response->json('collection_route.stops'))->firstWhere('id', $this->m->pickupB->id);
    expect($this->m->route->fresh()->finished_at)->toBeNull()
        ->and($stopB['permissions']['can_depart'])->toBeTrue()
        ->and($stopB['permissions']['can_arrive'])->toBeFalse();

    Carbon::setTestNow('2026-11-12 18:30:00');
    $this->m->depart($this->m->pickupB)->assertOk()
        ->assertJsonPath('collection_route.status.code', 'FIN')
        ->assertJsonPath('collection_route.finished_at', '2026-11-12T18:30:00.000000Z');
});

test('T023b / aclaración 23: un CANCELLED sin llegada sigue rechazando llegada y salida, y no cuenta para finalizar', function () {
    afCancelRequestInRoute($this, $this->m->s->generatorBUser, $this->m->s->requestB);
    expect($this->m->pickupB->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_CANCELLED);

    $this->m->arrive($this->m->pickupB)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');
    $this->m->depart($this->m->pickupB)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');

    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $this->m->depart($this->m->pickupA)->assertOk();
    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);
    $this->m->depart($this->m->unload)->assertOk()->assertJsonPath('collection_route.status.code', 'FIN');
});

test('T023b / aclaración 23: anular la llegada de un CANCELLED se comporta como la de un SKIPPED (se anula y el punto deja de exigir salida)', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    afCancelRequestInRoute($this, $this->m->s->generatorBUser, $this->m->s->requestB);
    $arrival = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupB->id)->where('checkpoint_type', 'ARRIVAL')->sole();

    $this->m->voidCheckpoint($arrival->id)->assertOk();

    $this->m->arrive($this->m->pickupB)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');
    $this->m->depart($this->m->pickupB)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');

    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $this->m->depart($this->m->pickupA)->assertOk();
    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);
    $this->m->depart($this->m->unload)->assertOk()->assertJsonPath('collection_route.status.code', 'FIN');
});

test('T023b / aclaración 23: la salida de un CANCELLED con llegada se anula como cualquier marca (la última vigente)', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    afCancelRequestInRoute($this, $this->m->s->generatorBUser, $this->m->s->requestB);
    $this->m->depart($this->m->pickupB)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    $departure = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupB->id)->where('checkpoint_type', 'DEPARTURE')->sole();

    $this->m->voidCheckpoint($departure->id)->assertOk();
    $this->m->depart($this->m->pickupB)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
});
