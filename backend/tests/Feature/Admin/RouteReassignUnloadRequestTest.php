<?php

use App\Models\PlantReceptionSchedule;
use App\Models\TransportRoute;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\Vehicle;
use App\Notifications\ReceptionScheduleNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 016 (US1, T008, aclaración 8, research R3; modifica D5 de la spec 012):
// reasignar vehículo o tripulación mantiene la aprobación y la cita de la
// Solicitud de Descargue y solo actualiza su encabezado. Las UR finales no se tocan.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    $this->unloadRequest = UnloadRequest::query()->where('transport_route_id', $this->route->id)->where('is_active', true)->sole();
    $this->replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG']);
});

function rruForceStatus(UnloadRequest $unloadRequest, string $code): UnloadRequest
{
    $unloadRequest->forceFill([
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $code)->value('id'),
        'decided_by' => $unloadRequest->created_by,
        'decided_at' => now(),
    ])->save();

    return $unloadRequest->fresh();
}

function rruReassign($test, TransportRoute $route, array $payload)
{
    return $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->fresh()->version, ...$payload,
    ]);
}

test('aclaración 8: una UR APPROVED con cita queda APPROVED con su cita y el encabezado actualizado (CONF)', function () {
    $approved = rruForceStatus($this->unloadRequest, 'APPROVED');
    $schedule = PlantReceptionSchedule::factory()->create([
        'unload_request_id' => $approved->id, 'receiving_branch_id' => $this->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED, 'last_notified_at' => now(),
    ]);

    rruReassign($this, $this->route, [
        'vehicle_id' => $this->replacement->id, 'transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null,
    ])->assertOk();

    $fresh = $approved->fresh();
    expect($fresh->unloadRequestStatus->code)->toBe('APPROVED')
        ->and($fresh->decided_by)->toBe($approved->decided_by)
        ->and($fresh->decided_at?->toJSON())->toBe($approved->decided_at?->toJSON())
        ->and($fresh->vehicle_id)->toBe($this->replacement->id)
        ->and($fresh->transport_personnel_id)->toBe($this->s->otherDriver->id)
        ->and($fresh->assistant_personnel_id)->toBeNull()
        ->and($fresh->items()->where('is_active', true)->count())->toBe($approved->items()->where('is_active', true)->count());

    $schedule = PlantReceptionSchedule::query()->find($schedule->id);
    expect($schedule->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED)
        ->and($schedule->is_active)->toBeTrue();

    Notification::assertNotSentTo($this->s->generatorAUser, ReceptionScheduleNotification::class);
    Notification::assertSentTimes(ReceptionScheduleNotification::class, 0);
});

test('aclaración 8: en ruta, una UR APPROVED mantiene la aprobación y toma el conductor nuevo', function () {
    $approved = rruForceStatus($this->unloadRequest, 'APPROVED');
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/start", ['expected_version' => $this->route->fresh()->version])->assertOk();

    rruReassign($this, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => 'Ausencia'])->assertOk();

    expect($approved->fresh()->unloadRequestStatus->code)->toBe('APPROVED')
        ->and($approved->fresh()->transport_personnel_id)->toBe($this->s->otherDriver->id);
});

test('aclaración 8: una UR SUBMITTED se actualiza sin cambiar de estado', function () {
    rruReassign($this, $this->route, ['vehicle_id' => $this->replacement->id])->assertOk();

    expect($this->unloadRequest->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED')
        ->and($this->unloadRequest->fresh()->vehicle_id)->toBe($this->replacement->id);
});

test('R3: las UR finales no se tocan', function (string $code) {
    $final = rruForceStatus($this->unloadRequest, $code);

    rruReassign($this, $this->route, ['vehicle_id' => $this->replacement->id, 'transport_personnel_id' => $this->s->otherDriver->id])->assertOk();

    $fresh = $final->fresh();
    expect($fresh->unloadRequestStatus->code)->toBe($code)
        ->and($fresh->vehicle_id)->toBe($this->s->vehicle->id)
        ->and($fresh->transport_personnel_id)->toBe($this->s->driver->id)
        ->and($fresh->updated_at->toJSON())->toBe($final->updated_at->toJSON());
})->with(['REJECTED', 'EXTERNAL_CLOSED', 'RECEIVED', 'CANCELLED']);
