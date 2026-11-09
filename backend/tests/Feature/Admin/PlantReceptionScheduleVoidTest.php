<?php

use App\Models\Branch;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\WorkflowLog;
use App\Notifications\ReceptionScheduleNotification;
use App\Services\PlantReceptionScheduleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 (research R17, decisión del usuario D5, T049): anular la cita de
// una Solicitud de Descargue que vuelve a Enviada o se cancela.

beforeEach(function () {
    Notification::fake();
    CollectionRouteScenario::seedCatalogs($this);

    $generator = CollectionRouteScenario::organization('GENERATOR');
    $this->generatorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $generator->id);
    $this->carrierUser = actorWithSeededRoles(['LOGÍSTICA'], CollectionRouteScenario::organization('GESTOR')->id);
    $this->unloadRequest = UnloadRequest::factory()->create([
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'carrier_organization_id' => $this->carrierUser->tenant_organization_id,
    ]);
});

test('sin cita vigente no hace nada', function () {
    expect(PlantReceptionScheduleService::voidForUnloadRequestReset($this->unloadRequest, $this->carrierUser, 'x'))->toBeNull();
});

test('cita en Borrador: se anula sin correo y queda en el historial', function () {
    $schedule = PlantReceptionSchedule::factory()->create(['unload_request_id' => $this->unloadRequest->id, 'receiving_branch_id' => $this->unloadRequest->receiving_branch_id]);

    DB::transaction(fn () => PlantReceptionScheduleService::voidForUnloadRequestReset($this->unloadRequest, $this->carrierUser, 'Reprogramado.'));

    $voided = PlantReceptionSchedule::withTrashed()->find($schedule->id);
    expect($voided->is_active)->toBeFalse()
        ->and($voided->trashed())->toBeTrue()
        ->and(WorkflowLog::query()->where('process_type', 'PLANT_RECEPTION_SCHEDULE')->where('event_code', 'PLANT_RECEPTION_SCHEDULE_VOIDED')->exists())->toBeTrue();
    Notification::assertNothingSent();
});

test('cita Programada: CANCELLED, envío de cita cancelada y correos después del commit', function () {
    $schedule = PlantReceptionSchedule::factory()->create([
        'unload_request_id' => $this->unloadRequest->id, 'receiving_branch_id' => $this->unloadRequest->receiving_branch_id,
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED, 'last_notified_at' => now(),
    ]);

    DB::transaction(function () {
        PlantReceptionScheduleService::voidForUnloadRequestReset($this->unloadRequest, $this->carrierUser, 'Reprogramado.');
        Notification::assertNothingSent();
    });

    $schedule->refresh();
    expect($schedule->status)->toBe(PlantReceptionSchedule::STATUS_CANCELLED)
        ->and($schedule->is_active)->toBeFalse()
        ->and($schedule->cancelled_by)->toBe($this->carrierUser->id)
        ->and($schedule->notifications()->sole()->kind)->toBe('CANCELLED');

    Notification::assertSentOnDemand(ReceptionScheduleNotification::class);
});
