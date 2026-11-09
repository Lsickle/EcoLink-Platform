<?php

use App\Models\PlantReceptionSchedule;
use App\Models\TransportSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Notifications\CollectionScheduleNotification;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US5 (FR-024, D5, T047): cancelar un recorrido.

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
});

function ccCancel($test, array $body = [])
{
    return $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$test->route->id}/cancel", [
        'expected_version' => $test->route->fresh()->version, ...$body,
    ]);
}

test('FR-024: el motivo es obligatorio', function () {
    ccCancel($this)->assertUnprocessable()->assertJsonValidationErrors('reason');
});

test('FR-024: desde Borrador -> Cancelado, residuos a pendientes y sin correo', function () {
    ccCancel($this, ['reason' => 'Vehículo varado.'])->assertOk()->assertJsonPath('collection_route.status.code', 'CANC')
        ->assertJsonPath('collection_route.cancellation_reason', 'Vehículo varado.');

    $schedule = TransportSchedule::query()->whereIn('id', $this->route->stops()->pluck('transport_schedule_id')->filter())->sole();
    expect($schedule->transportStatus->code)->toBe('CANC')
        ->and($schedule->items()->where('is_active', true)->count())->toBe(0);

    Notification::assertNothingSent();

    // Los residuos vuelven a estar disponibles.
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));
});

test('FR-024/D5: desde Confirmado cancela la UR y anula su cita; avisa al Generador con el motivo', function () {
    $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $this->route->id)->sole();
    $unloadRequest->forceFill(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')])->save();
    $schedule = PlantReceptionSchedule::factory()->create([
        'unload_request_id' => $unloadRequest->id, 'receiving_branch_id' => $this->s->plant1->id,
        'status' => PlantReceptionSchedule::STATUS_DRAFT, 'is_active' => true,
    ]);

    ccCancel($this, ['reason' => 'Vehículo varado.'])->assertOk();

    $unloadRequest->refresh();
    expect($unloadRequest->unloadRequestStatus->code)->toBe('CANCELLED')
        ->and($unloadRequest->is_active)->toBeFalse()
        ->and(PlantReceptionSchedule::withTrashed()->find($schedule->id)->is_active)->toBeFalse();

    Notification::assertSentTo(
        $this->s->generatorAUser,
        CollectionScheduleNotification::class,
        fn (CollectionScheduleNotification $notification) => $notification->event === 'CANCELLED' && $notification->details['reason'] === 'Vehículo varado.',
    );
});

test('desde En ruta no se cancela (422)', function () {
    $route = $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->version])->assertOk();

    ccCancel($this, ['reason' => 'Ya no.'])->assertUnprocessable()->assertJsonValidationErrors('status');
});

// Spec 012 (decisión del usuario: programan "Logística o Administrador",
// FR-013): el ADMINISTRADOR de la organización que programa también cancela
// un recorrido Confirmado (antes 403: BOR/CONF->CANC solo para LOGÍSTICA).
test('FR-013/FR-024: el ADMINISTRADOR de la organización que programa cancela un recorrido Confirmado', function () {
    $this->s->confirmRoute($this, $this->s->gestorUser, $this->route);
    $admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);

    $this->actingAs($admin)->postJson("/api/admin/collection-routes/{$this->route->id}/cancel", [
        'expected_version' => $this->route->fresh()->version, 'reason' => 'Cierre de vía.',
    ])->assertOk()->assertJsonPath('collection_route.status.code', 'CANC');

    $schedule = TransportSchedule::query()->whereIn('id', $this->route->stops()->pluck('transport_schedule_id')->filter())->sole();
    expect($schedule->transportStatus->code)->toBe('CANC');
});
