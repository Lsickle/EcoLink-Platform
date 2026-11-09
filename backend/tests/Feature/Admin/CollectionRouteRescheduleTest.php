<?php

use App\Models\PlantReceptionSchedule;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Notifications\ReceptionScheduleNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US5 (FR-023, FR-025, D5, research R17, T046): reprogramar un
// recorrido Confirmado.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1, ['planned_arrival_at' => now()->addDay()->setTime(16, 0)->toIso8601ZuluString()]),
    ]));
    $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
});

/** Paradas actuales como payload (para reenviarlas sin cambios). */
function crStopsPayload(TransportRoute $route): array
{
    return TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->with('transportSchedule.items')->get()
        ->map(fn (TransportRouteStop $stop) => $stop->isPickup()
            ? [
                'stop_type' => 'PICKUP', 'transport_schedule_id' => $stop->transport_schedule_id,
                'service_request_id' => $stop->transportSchedule->waste_service_request_id,
                'pickup_window_start' => $stop->transportSchedule->pickup_window_start?->toIso8601ZuluString(),
                'pickup_window_end' => $stop->transportSchedule->pickup_window_end?->toIso8601ZuluString(),
                'items' => $stop->transportSchedule->items->map(fn (TransportScheduleItem $item) => ['waste_service_request_item_id' => $item->waste_service_request_item_id, 'scheduled_quantity' => (float) $item->scheduled_quantity])->all(),
            ]
            : ['stop_type' => 'UNLOAD', 'id' => $stop->id, 'unload_branch_id' => $stop->unload_branch_id, 'planned_arrival_at' => $stop->planned_arrival_at?->toIso8601ZuluString()])
        ->all();
}

function crPut($test, array $stops, array $header = [])
{
    return $test->actingAs($test->s->gestorUser)->putJson("/api/admin/collection-routes/{$test->route->id}", [
        ...$test->s->routePayload($stops, $header), 'expected_version' => $test->route->fresh()->version,
    ]);
}

function crPlant1Request($test): UnloadRequest
{
    return UnloadRequest::query()->where('transport_route_id', $test->route->id)->where('receiving_branch_id', $test->s->plant1->id)->where('is_active', true)->sole();
}

function crForceUnloadStatus(UnloadRequest $unloadRequest, string $code): void
{
    $unloadRequest->forceFill([
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $code)->value('id'),
        'decided_by' => $code === 'APPROVED' ? $unloadRequest->created_by : null,
        'decided_at' => $code === 'APPROVED' ? now() : null,
        'intermediary_decided_at' => $code === 'INTERMEDIARY_APPROVED' ? now() : null,
    ])->save();
}

test('FR-023: cambiar la franja, el vehículo y el personal actualiza las recolecciones y la UR', function () {
    $stops = crStopsPayload($this->route);
    $stops[0]['pickup_window_start'] = now()->addDay()->setTime(14, 0)->toIso8601ZuluString();

    crPut($this, $stops, ['vehicle_id' => $this->s->vehicleWithoutM3->id, 'transport_personnel_id' => $this->s->otherDriver->id])->assertOk();

    $schedule = TransportSchedule::query()->find($stops[0]['transport_schedule_id']);
    expect($schedule->transportStatus->code)->toBe('CONF')
        ->and($schedule->vehicle_id)->toBe($this->s->vehicleWithoutM3->id)
        ->and($schedule->transport_personnel_id)->toBe($this->s->otherDriver->id)
        ->and($schedule->scheduled_pickup_at->toIso8601ZuluString())->toBe($stops[0]['pickup_window_start']);

    $unloadRequest = crPlant1Request($this);
    expect($unloadRequest->vehicle_id)->toBe($this->s->vehicleWithoutM3->id)
        ->and($unloadRequest->transport_personnel_id)->toBe($this->s->otherDriver->id)
        ->and($unloadRequest->unloadRequestStatus->code)->toBe('SUBMITTED');
});

test('FR-025: un recurso que dejó de ser válido se reasigna sin cancelar', function () {
    $this->s->vehicle->forceFill(['operational_status' => 'OUT_OF_SERVICE'])->save();
    $this->s->driver->forceFill(['is_active' => false])->save();

    // Conservar el recurso inválido no falla al guardar (bloquea "En ruta").
    crPut($this, crStopsPayload($this->route))->assertOk();

    crPut($this, crStopsPayload($this->route), ['vehicle_id' => $this->s->vehicleWithoutM3->id, 'transport_personnel_id' => $this->s->otherDriver->id])
        ->assertOk()->assertJsonPath('collection_route.status.code', 'CONF');
});

test('US5-3: quitar una recolección de un Confirmado la cancela y sus residuos vuelven a pendientes', function () {
    $stops = crStopsPayload($this->route);
    $removedScheduleId = $stops[1]['transport_schedule_id'];
    unset($stops[1]);

    crPut($this, array_values($stops))->assertOk();

    $removed = TransportSchedule::query()->find($removedScheduleId);
    expect($removed->transportStatus->code)->toBe('CANC')
        ->and($removed->items()->where('is_active', true)->count())->toBe(0)
        ->and(crPlant1Request($this)->items()->where('is_active', true)->count())->toBe(1);
});

test('D5: planta nueva -> UR nueva; planta que sale -> UR CANCELLED y cita anulada', function () {
    $plant1Request = crPlant1Request($this);
    crForceUnloadStatus($plant1Request, 'APPROVED');
    $draftSchedule = PlantReceptionSchedule::factory()->create(['unload_request_id' => $plant1Request->id, 'receiving_branch_id' => $this->s->plant1->id]);

    $stops = crStopsPayload($this->route);
    $stops[2] = $this->s->unloadPayload($this->s->plant2);

    $response = crPut($this, $stops)->assertOk();

    expect($response->json('unload_requests_cancelled.0.id'))->toBe($plant1Request->id);
    expect($plant1Request->fresh()->unloadRequestStatus->code)->toBe('CANCELLED')
        ->and($plant1Request->fresh()->is_active)->toBeFalse()
        ->and(PlantReceptionSchedule::withTrashed()->find($draftSchedule->id)->is_active)->toBeFalse();

    expect(UnloadRequest::query()->where('transport_route_id', $this->route->id)->where('receiving_branch_id', $this->s->plant2->id)->where('is_active', true)->sole()->unloadRequestStatus->code)->toBe('SUBMITTED');
});

test('D5: UR APROBADA afectada vuelve a SUBMITTED con decisiones limpias; cita en Borrador anulada sin correo', function (string $status) {
    $unloadRequest = crPlant1Request($this);
    crForceUnloadStatus($unloadRequest, $status);
    $draftSchedule = PlantReceptionSchedule::factory()->create(['unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id]);

    $stops = crStopsPayload($this->route);
    $stops[0]['items'][0]['scheduled_quantity'] = 80;

    $response = crPut($this, $stops)->assertOk();

    $unloadRequest->refresh();
    expect($response->json('unload_requests_reset.0.id'))->toBe($unloadRequest->id)
        ->and($unloadRequest->unloadRequestStatus->code)->toBe('SUBMITTED')
        ->and($unloadRequest->decided_by)->toBeNull()
        ->and($unloadRequest->decided_at)->toBeNull()
        ->and($unloadRequest->intermediary_decided_at)->toBeNull()
        ->and($unloadRequest->rejection_reason)->toBeNull()
        ->and((float) $unloadRequest->items()->where('generator_organization_id', $this->s->generatorA->id)->value('requested_quantity'))->toBe(80.0);

    $voided = PlantReceptionSchedule::withTrashed()->find($draftSchedule->id);
    expect($voided->is_active)->toBeFalse()->and($voided->trashed())->toBeTrue();
    Notification::assertNotSentTo(new AnonymousNotifiable, ReceptionScheduleNotification::class);
})->with(['APPROVED', 'INTERMEDIARY_APPROVED']);

test('D5 (R17): cita Programada -> CANCELLED con correo de cita cancelada a cada Generador incluido', function () {
    $unloadRequest = crPlant1Request($this);
    crForceUnloadStatus($unloadRequest, 'APPROVED');
    $schedule = PlantReceptionSchedule::factory()->create([
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED, 'last_notified_at' => now(),
        'last_notified_start_at' => now()->addDay()->setTime(8, 0), 'last_notified_end_at' => now()->addDay()->setTime(9, 0),
    ]);

    $stops = crStopsPayload($this->route);
    $stops[2]['planned_arrival_at'] = now()->addDay()->setTime(17, 0)->toIso8601ZuluString();

    crPut($this, $stops)->assertOk();

    $schedule = PlantReceptionSchedule::query()->find($schedule->id);
    expect($schedule->status)->toBe(PlantReceptionSchedule::STATUS_CANCELLED)
        ->and($schedule->is_active)->toBeFalse();

    $notification = $schedule->notifications()->sole();
    expect($notification->kind)->toBe('CANCELLED')
        ->and($notification->recipients->pluck('recipient_organization_id')->filter()->unique()->sort()->values()->all())
        ->toBe(collect([$this->s->generatorA->id, $this->s->generatorB->id])->sort()->values()->all());

    Notification::assertSentTimes(ReceptionScheduleNotification::class, $notification->recipients->count());
});

test('reordenar sin cambiar la ETA no toca la UR; una UR REJECTED no se toca', function () {
    $unloadRequest = crPlant1Request($this);
    crForceUnloadStatus($unloadRequest, 'APPROVED');

    $stops = crStopsPayload($this->route);
    [$stops[0], $stops[1]] = [$stops[1], $stops[0]];
    crPut($this, $stops)->assertOk()->assertJsonPath('unload_requests_reset', []);
    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('APPROVED');

    crForceUnloadStatus($unloadRequest, 'REJECTED');
    $stops = crStopsPayload($this->route);
    $stops[0]['items'][0]['scheduled_quantity'] = 1;
    crPut($this, $stops)->assertOk();
    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('REJECTED');
});

test('US5-5: en ruta no se reprograma (422)', function () {
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/start", ['expected_version' => $this->route->fresh()->version])->assertOk();

    crPut($this, crStopsPayload($this->route), ['vehicle_id' => $this->s->vehicleWithoutM3->id])->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('una recolección agregada a un Confirmado nace Confirmada', function () {
    $extra = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 10]]);
    $stops = crStopsPayload($this->route);
    array_splice($stops, 2, 0, [$this->s->pickupPayload($extra)]);

    $response = crPut($this, $stops)->assertOk();
    $scheduleId = $response->json('collection_route.stops.2.transport_schedule_id');

    expect(TransportSchedule::query()->find($scheduleId)->transportStatus->code)->toBe('CONF')
        ->and(crPlant1Request($this)->items()->where('is_active', true)->count())->toBe(4);
});
