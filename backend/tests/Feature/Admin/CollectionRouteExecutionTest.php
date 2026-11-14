<?php

use App\Models\CancellationReason;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Notifications\CollectionScheduleNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 012 US6 (FR-027 a FR-030, research R6, T063): ejecución desde la web.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CollectionRouteScenario::make($this);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    [$this->pickupA, $this->pickupB, $this->unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();
});

function ceAct($test, string $path, array $body = [], $actor = null)
{
    // Spec 014 (FR-006, T023): Recogido / No recogido / Descargado exigen la llegada.
    ManifestLoadScenario::arriveBeforeOutcome($test, $test->route, $path, $actor ?? $test->s->gestorUser);

    return $test->actingAs($actor ?? $test->s->gestorUser)->postJson("/api/admin/collection-routes/{$test->route->id}/{$path}", [
        'expected_version' => $test->route->fresh()->version, ...$body,
    ]);
}

function ceItems(TransportRouteStop $stop, float $factor = 1.0): array
{
    return TransportScheduleItem::query()->where('transport_schedule_id', $stop->transport_schedule_id)->get()
        ->map(fn (TransportScheduleItem $item) => ['transport_schedule_item_id' => $item->id, 'actual_quantity' => (float) $item->scheduled_quantity * $factor])->all();
}

test('FR-027: En ruta solo desde Confirmado con recursos válidos; recolecciones a EJEC', function () {
    $this->s->driver->forceFill(['is_active' => false])->save();
    ceAct($this, 'start')->assertUnprocessable()->assertJsonValidationErrors('transport_personnel_id');
    $this->s->driver->forceFill(['is_active' => true])->save();

    ceAct($this, 'start')->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
    expect(TransportSchedule::query()->find($this->pickupA->transport_schedule_id)->transportStatus->code)->toBe('EJEC');

    // Spec 014 (FR-018, US4): ya En ruta, start solo registra de nuevo la salida
    // del inicio si se anuló; con la salida vigente -> 422 ALREADY_RECORDED.
    ceAct($this, 'start')->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED');
});

test('FR-028: Recogido exige todos los residuos con cantidad >= 0, guarda lo real convertido y la carga usa lo real', function () {
    ceAct($this, 'start')->assertOk();

    ceAct($this, "stops/{$this->pickupB->id}/collect", ['items' => array_slice(ceItems($this->pickupB), 0, 1)])
        ->assertUnprocessable()->assertJsonValidationErrors('items');
    ceAct($this, "stops/{$this->pickupA->id}/collect", ['items' => [['transport_schedule_item_id' => ceItems($this->pickupA)[0]['transport_schedule_item_id'], 'actual_quantity' => -1]]])
        ->assertUnprocessable();

    $response = ceAct($this, "stops/{$this->pickupA->id}/collect", ['items' => ceItems($this->pickupA, 0.5)])->assertOk();

    $item = TransportScheduleItem::query()->where('transport_schedule_id', $this->pickupA->transport_schedule_id)->sole();
    expect((float) $item->actual_quantity)->toBe(60.0)
        ->and((float) $item->actual_weight_kg)->toBe(60.0)
        ->and($item->is_active)->toBeTrue()
        ->and(TransportSchedule::query()->find($this->pickupA->transport_schedule_id)->transportStatus->code)->toBe('FIN')
        ->and($response->json('collection_route.stops.0.execution_status'))->toBe('COLLECTED')
        ->and($response->json('collection_route.stops.0.load_after.kg'))->toEqual(60);

    // El residuo recogido no vuelve a pendientes.
    expect(collect($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items')->json('data'))->pluck('id'))->not->toContain($this->s->requestA->id);
});

test('FR-028: No recogido exige motivo, libera los residuos y avisa al Generador', function () {
    ceAct($this, 'start')->assertOk();

    ceAct($this, "stops/{$this->pickupB->id}/not-collected")->assertUnprocessable()->assertJsonValidationErrors('reason');
    ceAct($this, "stops/{$this->pickupB->id}/not-collected", ['reason' => 'No había nadie.'])->assertOk();

    expect(TransportSchedule::query()->find($this->pickupB->transport_schedule_id)->transportStatus->code)->toBe('CANC')
        ->and(TransportScheduleItem::query()->where('transport_schedule_id', $this->pickupB->transport_schedule_id)->where('is_active', true)->count())->toBe(0)
        ->and(UnloadRequest::query()->where('transport_route_id', $this->route->id)->sole()->items()->where('is_active', true)->pluck('generator_organization_id')->unique()->all())->toBe([$this->s->generatorA->id]);

    expect(collect($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items')->json('data'))->pluck('id'))->toContain($this->s->requestB->id);

    Notification::assertSentTo($this->s->generatorBUser, CollectionScheduleNotification::class, fn ($notification) => $notification->event === 'NOT_COLLECTED' && $notification->details['reason'] === 'No había nadie.');
});

test('R6: si nada se recoge para un descargue, queda SKIPPED y su UR se cancela', function () {
    ceAct($this, 'start')->assertOk();
    ceAct($this, "stops/{$this->pickupA->id}/not-collected", ['reason' => 'Cerrado.'])->assertOk();
    ceAct($this, "stops/{$this->pickupB->id}/not-collected", ['reason' => 'Cerrado.'])->assertOk();

    expect($this->unload->fresh()->execution_status)->toBe('SKIPPED')
        ->and(UnloadRequest::query()->where('transport_route_id', $this->route->id)->sole()->unloadRequestStatus->code)->toBe('CANCELLED');

    // Spec 014 (FR-010): el descargue SKIPPED no cuenta; la salida del último punto finaliza.
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->pickupA, $this->pickupB)
        ->assertJsonPath('collection_route.status.code', 'FIN');
});

test('FR-029: Descargado solo con sus recolecciones resueltas; la UR toma las cantidades reales', function () {
    ceAct($this, 'start')->assertOk();
    ceAct($this, "stops/{$this->pickupA->id}/collect", ['items' => ceItems($this->pickupA, 0.5)])->assertOk();

    // Spec 015 (FR-016, T012): las exigencias del "Descargado" las valida ahora la recepción del punto.
    ManifestLoadScenario::ensureArrived($this, $this->unload, $this->s->gestorUser);
    $response = UnloadReceptionScenario::receptionResponse($this, $this->unload, $this->s->gestorUser)->assertUnprocessable();
    expect($response->json('errors.stops.0'))->toContain('2');

    ceAct($this, "stops/{$this->pickupB->id}/not-collected", ['reason' => 'Sin residuos.'])->assertOk();
    // Spec 013 (RN-193): el descargue exige el manifiesto firmado.
    ManifestLoadScenario::signCollected($this, $this->pickupA, $this->s->gestorUser);
    UnloadReceptionScenario::unload($this, $this->unload, $this->s->gestorUser);
    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk()
        ->assertJsonPath('collection_route.stops.2.execution_status', 'UNLOADED');

    $lines = UnloadRequest::query()->where('transport_route_id', $this->route->id)->sole()->items()->where('is_active', true)->get();
    expect($lines)->toHaveCount(1)
        ->and((float) $lines[0]->requested_quantity)->toBe(60.0);
});

test('FR-030 / spec 014 FR-010: no finaliza mientras falte la salida de algún punto (finish -> 410) y después no se edita', function () {
    ceAct($this, 'start')->assertOk();

    // Spec 014 (FR-010): "Finalizar" ya no existe.
    ceAct($this, 'finish')->assertStatus(410);

    ceAct($this, "stops/{$this->pickupA->id}/collect", ['items' => ceItems($this->pickupA)])->assertOk();
    ceAct($this, "stops/{$this->pickupB->id}/collect", ['items' => ceItems($this->pickupB)])->assertOk();
    // Spec 013 (RN-193): el descargue exige los manifiestos firmados.
    ManifestLoadScenario::signCollected($this, $this->pickupA, $this->s->gestorUser);
    ManifestLoadScenario::signCollected($this, $this->pickupB, $this->s->gestorUser);
    UnloadReceptionScenario::unload($this, $this->unload, $this->s->gestorUser);
    // Todas resueltas pero sin salidas: sigue En ruta.
    expect($this->route->fresh()->statusCode())->toBe('EJEC');
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->pickupA, $this->pickupB)->assertJsonPath('collection_route.status.code', 'EJEC');
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->unload)->assertJsonPath('collection_route.status.code', 'FIN');

    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$this->route->id}", [...$this->s->routePayload(), 'expected_version' => $this->route->fresh()->version])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    ceAct($this, "stops/{$this->pickupA->id}/not-collected", ['reason' => 'tarde'])->assertUnprocessable();
});

test('403 a quien no programa; 409 por versión; una parada de otro recorrido -> 404', function () {
    ceAct($this, 'start', [], $this->s->subgestorUser)->assertForbidden();

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/start", ['expected_version' => 1])->assertStatus(409);

    ceAct($this, 'start')->assertOk();
    $other = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));
    $foreignStop = TransportRouteStop::factory()->unload($this->s->plant1)->create(['transport_route_id' => $other->id, 'stop_sequence' => 1]);

    ceAct($this, "stops/{$foreignStop->id}/unload")->assertNotFound();
    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->route->id}/stops/{$foreignStop->id}/reception")->assertNotFound();
});

test('FR-027: En ruta exige al menos una recolección activa; el recorrido Confirmado que quedó vacío sigue Confirmado', function () {
    $reason = ['cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'), 'cancellation_details' => 'Ya no necesitamos la recolección.'];
    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/service-requests/{$this->s->requestA->id}/cancel", $reason)->assertOk();
    $this->actingAs($this->s->generatorBUser)->postJson("/api/admin/service-requests/{$this->s->requestB->id}/cancel", $reason)->assertOk();

    ceAct($this, 'start')->assertUnprocessable()
        ->assertJsonValidationErrors(['stops' => 'El recorrido no tiene recolecciones. Agregue una o cancele el recorrido.']);

    expect($this->route->fresh()->statusCode())->toBe('CONF');
});
