<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Waste;
use App\Models\WorkflowLog;
use Illuminate\Support\Facades\DB;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\ManifestStatusSeeder;
use Database\Seeders\MeasurementUnitSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;

// Fase 4 "Cita de Recepción en Planta (bilateral)" --
// PlantReceptionScheduleController + PlantReceptionScheduleService. Prefijo
// `prs` (Plant Reception Schedule) para no colisionar con `ur`/`ts`/`ml`.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(ServiceStatusSeeder::class);
    $this->seed(ServiceItemStatusSeeder::class);
    $this->seed(TransportStatusSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);
    $this->seed(ManifestStatusSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
});

/**
 * Reparto por lado (2026-10-12): el actor recibe el rol de sistema REAL que
 * cubre `$codes` -- LOGÍSTICA para el lado transportador, OPERACIONES para
 * el lado planta receptora (p. ej. `unload_requests.decide`). Ver
 * `seededTransportSideRoleCodesFor()` en `tests/Pest.php`.
 */
function prsActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    return actorWithSeededRoles($codes === [] ? [] : seededTransportSideRoleCodesFor($codes), $tenantOrganizationId);
}

/**
 * Mismo patrón que `tsPlatformStaffActor()` (TransportScheduleControllerTest)
 * -- actor cuyo `tenant_organization_id` es el tenant EcoLink
 * (`is_platform_tenant=true`, sembrado por `PlatformOrganizationSeeder`).
 */
function prsPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return prsActor($codes, $platform->id);
}

/**
 * Construye una `unload_request` manual, la envía y la APRUEBA (RN-RCP-015)
 * -- devuelve la solicitud aprobada + ambos actores (carrier/receiver).
 *
 * @return array{0: UnloadRequest, 1: Organization, 2: Organization, 3: User, 4: User}
 */
function prsApprovedRequestFixture(): array
{
    $carrier = Organization::factory()->create();
    $receiver = Organization::factory()->create();
    $receivingBranch = Branch::factory()->create(['organization_id' => $receiver->id]);
    $waste = Waste::factory()->create();

    $carrierActor = prsActor(['unload_requests.create', 'unload_requests.update', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $carrier->id);
    $receiverActor = prsActor(['unload_requests.decide', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $receiver->id);

    $response = test()->actingAs($carrierActor)->postJson('/api/admin/unload-requests', selfTransportUnloadRequestPayload(
        $carrier, $receivingBranch, $waste, selfTransportResources($carrier),
    ))->assertCreated();

    $unloadRequest = UnloadRequest::query()->findOrFail($response->json('unload_request.id'));

    test()->actingAs($carrierActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/submit")->assertOk();
    test()->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/approve")->assertOk();

    return [$unloadRequest->fresh(), $carrier, $receiver, $carrierActor, $receiverActor];
}

/**
 * Modalidad 1 (D-PRG-01) -- escenario MÁS COMÚN del negocio: el Gestor
 * recoge con su propia flota y entrega en su propia planta, así que
 * `carrier_organization_id` y la organización dueña de `receiving_branch_id`
 * son la MISMA (a diferencia de `prsApprovedRequestFixture()`, que siempre
 * usa 2 organizaciones distintas). Devuelve la solicitud aprobada + la
 * organización única + 2 actores DISTINTOS de esa misma organización
 * (segregación de funciones: uno envía, otro aprueba/confirma).
 *
 * @return array{0: UnloadRequest, 1: Organization, 2: User, 3: User}
 */
function prsSameOrganizationApprovedRequestFixture(): array
{
    $organization = Organization::factory()->create();
    $receivingBranch = Branch::factory()->create(['organization_id' => $organization->id]);
    $waste = Waste::factory()->create();

    $submitterActor = prsActor(['unload_requests.create', 'unload_requests.update', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $organization->id);
    $approverActor = prsActor(['unload_requests.decide', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $organization->id);

    // Spec 009 (R5): una solicitud de recolección (Modalidad 1) ya no se crea
    // a mano; nace Enviada al confirmar la programación (D-PRG-13). Se arma
    // igual que la automatización y se aprueba por la API, como antes.
    $unloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $organization->id,
        'carrier_organization_id' => $organization->id,
        'receiving_branch_id' => $receivingBranch->id,
        'service_modality' => UnloadRequest::MODALITY_COLLECTION,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id'),
    ]);
    UnloadRequestItem::query()->create([
        'tenant_organization_id' => $organization->id,
        'unload_request_id' => $unloadRequest->id,
        'waste_id' => $waste->id,
        'requested_quantity' => 100,
        'unit_of_measure' => 'KG',
        'line_number' => 1,
        'is_active' => true,
    ]);

    test()->actingAs($approverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/approve")->assertOk();

    return [$unloadRequest->fresh(), $organization, $submitterActor, $approverActor];
}

function prsSlotPayload(?int $dockLocationId = null): array
{
    return [
        'dock_location_id' => $dockLocationId,
        'scheduled_date' => now()->addDays(2)->toDateString(),
        'scheduled_start_at' => now()->addDays(2)->setTime(8, 0)->toIso8601String(),
        'scheduled_end_at' => now()->addDays(2)->setTime(10, 0)->toIso8601String(),
    ];
}

// ---- propose(): primera propuesta, solo sobre unload_request Aprobada ----

test('propose() crea la primera franja para una solicitud APROBADA', function () {
    [$unloadRequest, , $receiver, , $receiverActor] = prsApprovedRequestFixture();

    $response = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertCreated();

    $response->assertJsonPath('plant_reception_schedule.status', 'PROPOSED')
        ->assertJsonPath('plant_reception_schedule.proposed_by_role', 'RECEPTION_COORDINATOR')
        ->assertJsonPath('plant_reception_schedule.unload_request_id', $unloadRequest->id);

    $log = WorkflowLog::query()->where('process_type', 'PLANT_RECEPTION_SCHEDULE')->where('new_status', 'PROPOSED')->first();
    expect($log)->not->toBeNull();
});

test('propose() rechaza (422) sobre una unload_request que NO está Aprobada (RN-RCP-015)', function () {
    $carrier = Organization::factory()->create();
    $receiver = Organization::factory()->create();
    $receivingBranch = Branch::factory()->create(['organization_id' => $receiver->id]);
    $waste = Waste::factory()->create();

    $carrierActor = prsActor(['unload_requests.create', 'plant_reception_schedules.manage'], $carrier->id);

    $response = $this->actingAs($carrierActor)->postJson('/api/admin/unload-requests', selfTransportUnloadRequestPayload($carrier, $receivingBranch, $waste))->assertCreated();

    $unloadRequest = UnloadRequest::query()->findOrFail($response->json('unload_request.id'));

    // Todavía en DRAFT -- ni siquiera enviada.
    $this->actingAs($carrierActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('unload_request_id');
});

test('propose() rechaza (403) a una tercera organización ajena a ambos lados', function () {
    [$unloadRequest] = prsApprovedRequestFixture();
    $foreignActor = prsActor(['plant_reception_schedules.manage'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertForbidden();
});

test('propose() rechaza (422) una segunda propuesta mientras ya exista una franja vigente', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $this->actingAs($carrierActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('unload_request_id');
});

// ---- counterPropose(): la otra parte contrapropone ----

test('counterPropose() mueve la franja a COUNTER_PROPOSED', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $counterPayload = [
        'counter_proposed_date' => now()->addDays(3)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ];

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", $counterPayload)
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', 'COUNTER_PROPOSED');

    $log = WorkflowLog::query()->where('process_type', 'PLANT_RECEPTION_SCHEDULE')->where('new_status', 'COUNTER_PROPOSED')->first();
    expect($log)->not->toBeNull();
});

test('counterPropose() rechaza (403) a una organización ajena', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $foreignActor = prsActor(['plant_reception_schedules.manage'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", [
        'counter_proposed_date' => now()->addDays(3)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ])->assertForbidden();
});

// ---- confirm(): cualquiera de las 2 partes acepta la franja vigente ----

test('confirm() sobre una franja PROPOSED la marca CONFIRMED', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', 'CONFIRMED');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->confirmed_by)->toBe($carrierActor->id);
});

test('confirm() sobre una franja COUNTER_PROPOSED promueve la contrapropuesta a scheduled_*', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $counterDate = now()->addDays(3)->toDateString();

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", [
        'counter_proposed_date' => $counterDate,
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ])->assertOk();

    $this->actingAs($receiverActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', 'CONFIRMED');

    $schedule = PlantReceptionSchedule::query()->findOrFail($scheduleId);
    expect($schedule->scheduled_date->toDateString())->toBe($counterDate);
});

test('confirm() rechaza (422) una franja ya CONFIRMED', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")->assertOk();

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

// ---- confirm(): anti-auto-confirmación (hallazgo Alto, revisión de seguridad 2026-07-19) ----

test('confirm() rechaza (422) cuando el actor pertenece a la MISMA organización que hizo la última propuesta vigente', function () {
    [$unloadRequest, , $receiver, , $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    // Otro miembro del MISMO lado (receptor) que propuso -- no es el mismo
    // usuario, pero SÍ la misma organización, y por lo tanto no puede
    // confirmar unilateralmente su propia propuesta.
    $sameSideActor = prsActor(['plant_reception_schedules.manage'], $receiver->id);

    $this->actingAs($sameSideActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed_by');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe('PROPOSED');
});

test('confirm() rechaza (422) cuando el actor pertenece a la MISMA organización que hizo la última CONTRApropuesta vigente', function () {
    [$unloadRequest, $carrier, , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", [
        'counter_proposed_date' => now()->addDays(3)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ])->assertOk();

    // Otro miembro del lado transportador (que contrapropuso) intenta
    // confirmar su PROPIA contrapropuesta -- rechazado.
    $sameSideActor = prsActor(['plant_reception_schedules.manage'], $carrier->id);

    $this->actingAs($sameSideActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed_by');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe('COUNTER_PROPOSED');
});

test('confirm() permite a un actor de PLATFORM STAFF confirmar aunque sea "del mismo lado" (criterio documentado: override universal)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $platformActor = prsPlatformStaffActor(['plant_reception_schedules.manage']);

    $this->actingAs($platformActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', 'CONFIRMED');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->confirmed_by)->toBe($platformActor->id);
});

test('confirm() exitoso escribe un WorkflowLog cuya descripción refleja la organización que confirmó realmente (no "ambas partes")', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    // El carrier confirma la propuesta hecha por el receiver -- lado opuesto,
    // confirmación legítima.
    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")->assertOk();

    $log = WorkflowLog::query()
        ->where('process_type', 'PLANT_RECEPTION_SCHEDULE')
        ->where('process_id', $scheduleId)
        ->where('new_status', 'CONFIRMED')
        ->firstOrFail();

    expect($log->description)->not->toContain('ambas partes')
        ->and($log->description)->toContain($carrierActor->tenantOrganization->legal_name);
});

// ---- confirm(): Modalidad 1 (D-PRG-01), carrier_organization_id === organización receptora ----
// Bug crítico encontrado en la verificación E2E manual de esta sesión:
// `assertActorIsOppositeSideOfLastProposal()` comparaba por ORGANIZACIÓN, lo
// que en Modalidad 1 (única organización en ambos lados) producía un
// deadlock permanente -- NINGÚN usuario de esa organización podía confirmar
// jamás. Ver docblock de `PlantReceptionScheduleService::assertActorIsOppositeSideOfLastProposal()`.

test('confirm() rechaza (422) en Modalidad 1 cuando el actor es el MISMO usuario que hizo la última propuesta', function () {
    [$unloadRequest, , $submitterActor] = prsSameOrganizationApprovedRequestFixture();

    $proposeResponse = $this->actingAs($submitterActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($submitterActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed_by');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe('PROPOSED');
});

test('confirm() permite (200) en Modalidad 1 que un usuario DISTINTO de la MISMA organización confirme (fix del deadlock de la verificación E2E)', function () {
    [$unloadRequest, , $submitterActor, $approverActor] = prsSameOrganizationApprovedRequestFixture();

    $proposeResponse = $this->actingAs($submitterActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($approverActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', 'CONFIRMED');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->confirmed_by)->toBe($approverActor->id);
});

test('confirm() rechaza (422) en Modalidad 1 cuando el actor es el MISMO usuario que hizo la última CONTRApropuesta', function () {
    [$unloadRequest, , $submitterActor, $approverActor] = prsSameOrganizationApprovedRequestFixture();

    $proposeResponse = $this->actingAs($submitterActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($approverActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", [
        'counter_proposed_date' => now()->addDays(3)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ])->assertOk();

    $this->actingAs($approverActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")
        ->assertUnprocessable()->assertJsonValidationErrors('confirmed_by');

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe('COUNTER_PROPOSED');
});

// ---- reschedule(): solo sobre franja ya CONFIRMED ----

test('reschedule() apaga la franja anterior (SUPERSEDED) y crea una nueva PROPOSED con parent_schedule_id/version_number', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")->assertOk();

    // Panel de la cita (2026-11-07): la fecha debe ser el día de inicio; se
    // mueve la franja completa al día +5 (antes solo cambiaba la fecha).
    $newResponse = $this->actingAs($receiverActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/reschedule", [
        ...prsSlotPayload(),
        'scheduled_date' => now()->addDays(5)->toDateString(),
        'scheduled_start_at' => now()->addDays(5)->setTime(8, 0)->toIso8601String(),
        'scheduled_end_at' => now()->addDays(5)->setTime(10, 0)->toIso8601String(),
        'reschedule_reason' => 'Cambio de disponibilidad de planta',
    ])->assertCreated();

    $newResponse->assertJsonPath('plant_reception_schedule.status', 'PROPOSED')
        ->assertJsonPath('plant_reception_schedule.parent_schedule_id', $scheduleId)
        ->assertJsonPath('plant_reception_schedule.version_number', 2);

    $old = PlantReceptionSchedule::query()->findOrFail($scheduleId);
    expect($old->status)->toBe('SUPERSEDED')
        ->and($old->is_active)->toBeFalse();

    // Solo la fila NUEVA queda como "vigente" para la solicitud.
    expect($unloadRequest->fresh()->activeReceptionSchedule()->firstOrFail()->id)->toBe($newResponse->json('plant_reception_schedule.id'));
});

test('reschedule() rechaza (422) una franja que NO está CONFIRMED todavía', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/reschedule", [
        ...prsSlotPayload(),
        'reschedule_reason' => 'Intento prematuro',
    ])->assertUnprocessable()->assertJsonValidationErrors('status');
});

// ---- anti-IDOR de dock_location_id ----

test('propose() rechaza (422) un dock_location_id que NO pertenece a la sede receptora', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $foreignBranch = Branch::factory()->create();
    $foreignDock = BranchLocation::factory()->create(['branch_id' => $foreignBranch->id]);

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload($foreignDock->id))
        ->assertUnprocessable()->assertJsonValidationErrors('dock_location_id');
});

// ---- show(): aislamiento ----

test('show(): una organización ajena a ambos lados recibe 403 (IDOR)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $foreignActor = prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")->assertForbidden();
});

// ---- index(): agenda general por sede receptora ----

test('index() requiere receiving_branch_id (422 si falta)', function () {
    $actor = prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id);

    $this->actingAs($actor)->getJson('/api/admin/plant-reception-schedules')
        ->assertUnprocessable()->assertJsonValidationErrors('receiving_branch_id');
});

test('index() lista las franjas de la sede para el actor del lado RECEPTOR', function () {
    [$unloadRequest, , $receiver, , $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $response = $this->actingAs($receiverActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id)
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.unload_request_id'))->toBe($unloadRequest->id);
});

test('index() lista las franjas de la sede para el actor del lado TRANSPORTADOR (carrier)', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $this->actingAs($carrierActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id)
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

test('index() NO devuelve franjas de una tercera organización ajena a ambos lados (IDOR)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $foreignActor = prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('index() sin el permiso plant_reception_schedules.read recibe 403', function () {
    $actor = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);
    $branch = Branch::factory()->create();

    $this->actingAs($actor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$branch->id)
        ->assertForbidden();
});

test('index() filtra por rango de fechas sobre scheduled_date', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $inRangeFrom = now()->addDay()->toDateString();
    $inRangeTo = now()->addDays(3)->toDateString();
    $outOfRangeFrom = now()->addDays(10)->toDateString();
    $outOfRangeTo = now()->addDays(20)->toDateString();

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$unloadRequest->receiving_branch_id}&date_from={$inRangeFrom}&date_to={$inRangeTo}")
        ->assertOk()->assertJsonCount(1, 'data');

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$unloadRequest->receiving_branch_id}&date_from={$outOfRangeFrom}&date_to={$outOfRangeTo}")
        ->assertOk()->assertJsonCount(0, 'data');
});

test('index() filtra por status', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $this->actingAs($receiverActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id.'&status=PROPOSED')
        ->assertOk()->assertJsonCount(1, 'data');

    $this->actingAs($receiverActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id.'&status=CONFIRMED')
        ->assertOk()->assertJsonCount(0, 'data');
});

// ---- index(): anti-fuga cross-tenant, actor con tenant_organization_id=NULL (hallazgo ALTO, especialista-seguridad, 2026-07-20) ----

/**
 * `unload_requests.carrier_organization_id` es NULLABLE (D-PRG-02, caso
 * "anticipada"/autotransporte sin transportador asignado). Antes del fix,
 * `orWhereHas('unloadRequest', fn ($query) => $query->where('carrier_organization_id',
 * $actor->tenant_organization_id))` con `$actor->tenant_organization_id ===
 * null` se traducía a `carrier_organization_id IS NULL`, exponiendo franjas
 * de CUALQUIER organización cuya `unload_request` tuviera ese campo en NULL
 * a un actor sin tenant asignado (estado legítimo, ver
 * `ServiceRequestPolicy::view()`). El fix fuerza lista vacía en ese caso.
 */
test('index() devuelve lista VACÍA para un actor con tenant_organization_id=NULL, aunque exista una franja cuya unload_request tenga carrier_organization_id=NULL de OTRA organización', function () {
    $foreignReceiver = Organization::factory()->create();
    $foreignBranch = Branch::factory()->create(['organization_id' => $foreignReceiver->id]);

    $foreignUnloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $foreignReceiver->id,
        'receiving_branch_id' => $foreignBranch->id,
        'carrier_organization_id' => null,
    ]);

    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $foreignReceiver->id,
        'unload_request_id' => $foreignUnloadRequest->id,
        'receiving_branch_id' => $foreignBranch->id,
    ]);

    $actorWithoutTenant = prsActor(['plant_reception_schedules.read']);

    $response = $this->actingAs($actorWithoutTenant)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$foreignBranch->id)
        ->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

// ---- index(): gap de cobertura (especialista-seguridad, 2026-07-20) -- misma sede, 2 transportadores distintos ----

/**
 * Gap de cobertura señalado por `especialista-seguridad` (no una
 * vulnerabilidad -- el aislamiento por fila ya lo aplica el `whereHas`
 * existente): 2 `unload_requests` sobre la MISMA `receiving_branch_id` pero
 * con `carrier_organization_id` DISTINTOS (Transportador A y B). Un actor de
 * A debe ver SOLO su propia franja, nunca la de B, aunque ambas compartan
 * sede receptora.
 */
test('index() sobre la MISMA sede receptora: un actor del transportador A ve SOLO su franja, no la del transportador B', function () {
    $receiver = Organization::factory()->create();
    $receivingBranch = Branch::factory()->create(['organization_id' => $receiver->id]);
    $waste = Waste::factory()->create();

    $carrierA = Organization::factory()->create();
    $carrierB = Organization::factory()->create();

    $carrierAActor = prsActor(['unload_requests.create', 'unload_requests.update', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $carrierA->id);
    $carrierBActor = prsActor(['unload_requests.create', 'unload_requests.update', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $carrierB->id);
    $receiverActor = prsActor(['unload_requests.decide', 'plant_reception_schedules.manage'], $receiver->id);

    $responseA = test()->actingAs($carrierAActor)->postJson('/api/admin/unload-requests', selfTransportUnloadRequestPayload(
        $carrierA, $receivingBranch, $waste, selfTransportResources($carrierA),
    ))->assertCreated();
    $unloadRequestA = UnloadRequest::query()->findOrFail($responseA->json('unload_request.id'));
    test()->actingAs($carrierAActor)->postJson("/api/admin/unload-requests/{$unloadRequestA->id}/submit")->assertOk();
    test()->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequestA->id}/approve")->assertOk();
    test()->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequestA->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $responseB = test()->actingAs($carrierBActor)->postJson('/api/admin/unload-requests', selfTransportUnloadRequestPayload(
        $carrierB, $receivingBranch, Waste::factory()->create(), selfTransportResources($carrierB),
    ))->assertCreated();
    $unloadRequestB = UnloadRequest::query()->findOrFail($responseB->json('unload_request.id'));
    test()->actingAs($carrierBActor)->postJson("/api/admin/unload-requests/{$unloadRequestB->id}/submit")->assertOk();
    test()->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequestB->id}/approve")->assertOk();
    test()->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequestB->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $viewA = $this->actingAs($carrierAActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$receivingBranch->id)->assertOk();
    expect($viewA->json('data'))->toHaveCount(1)
        ->and($viewA->json('data.0.unload_request_id'))->toBe($unloadRequestA->id);

    $viewB = $this->actingAs($carrierBActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$receivingBranch->id)->assertOk();
    expect($viewB->json('data'))->toHaveCount(1)
        ->and($viewB->json('data.0.unload_request_id'))->toBe($unloadRequestB->id);
});

// Panel de la cita (Tier 1, 2026-11-07): ante otra organización ya no viaja
// el usuario que contrapropuso, sino de qué LADO viene y si fue el propio actor.
test('index() indica el lado de la contrapropuesta sin exponer al usuario de la otra organización', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();

    $proposeResponse = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();
    $scheduleId = $proposeResponse->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", prsCounterPayload())->assertOk();

    $response = $this->actingAs($receiverActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id.'&status=COUNTER_PROPOSED')
        ->assertOk()
        ->assertJsonPath('data.0.counter_proposed_by_side', 'requesting')
        ->assertJsonPath('data.0.counter_proposed_by_me', false)
        ->assertJsonPath('data.0.proposed_by_side', 'receiving')
        ->assertJsonPath('data.0.proposed_by_me', true);

    expect($response->json('data.0'))->not->toHaveKeys(['counter_proposed_by_user', 'counter_proposed_by', 'proposed_by_user_id'])
        ->and($response->getContent())->not->toContain($carrierActor->username);
});


function prsCounterPayload(): array
{
    return [
        'counter_proposed_date' => now()->addDays(3)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'counter_proposed_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ];
}

/** Hora local de Bogotá (-05:00) en ISO, `$daysAhead` días adelante. */
function prsBogota(int $daysAhead, int $hour): string
{
    return now()->addDays($daysAhead)->format('Y-m-d').sprintf('T%02d:00:00-05:00', $hour);
}

// ---- Panel de la cita (Tier 1, 2026-11-07): zona horaria ----

test('propose() guarda en UTC una franja con offset -05:00 y la devuelve en ISO con zona', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $start = prsBogota(2, 20);
    $end = prsBogota(2, 22);

    $response = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", [
        'scheduled_date' => substr($start, 0, 10),
        'scheduled_start_at' => $start,
        'scheduled_end_at' => $end,
    ])->assertCreated();

    $row = DB::table('plant_reception_schedules')->where('id', $response->json('plant_reception_schedule.id'))->first();

    expect(Carbon\Carbon::parse($row->scheduled_start_at)->equalTo(Carbon\Carbon::parse($start)))->toBeTrue()
        ->and(Carbon\Carbon::parse($row->scheduled_end_at)->equalTo(Carbon\Carbon::parse($end)))->toBeTrue()
        // 20:00 en Bogotá ya es el día siguiente en UTC: la fecha es el día LOCAL.
        ->and(substr((string) $row->scheduled_date, 0, 10))->toBe(substr($start, 0, 10))
        ->and(Carbon\Carbon::parse($response->json('plant_reception_schedule.scheduled_start_at'))->equalTo(Carbon\Carbon::parse($start)))->toBeTrue()
        ->and($response->json('plant_reception_schedule.scheduled_start_at'))->toMatch('/(Z|[+-]\\d{2}:\\d{2})$/');
});

test('counterPropose() guarda en UTC una contrapropuesta con offset -05:00', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->json('plant_reception_schedule.id');
    $start = prsBogota(3, 21);

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", [
        'counter_proposed_date' => substr($start, 0, 10),
        'counter_proposed_start_at' => $start,
        'counter_proposed_end_at' => prsBogota(3, 23),
    ])->assertOk();

    $row = DB::table('plant_reception_schedules')->where('id', $scheduleId)->first();

    expect(Carbon\Carbon::parse($row->counter_proposed_start_at)->equalTo(Carbon\Carbon::parse($start)))->toBeTrue()
        ->and(substr((string) $row->counter_proposed_date, 0, 10))->toBe(substr($start, 0, 10));
});

test('propose() rechaza (422) una fecha que no coincide con el día local de inicio', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $start = prsBogota(2, 20);

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", [
        'scheduled_date' => now()->addDays(3)->toDateString(),
        'scheduled_start_at' => $start,
        'scheduled_end_at' => prsBogota(2, 22),
    ])->assertUnprocessable()->assertJsonValidationErrors('scheduled_date');
});

// ---- Panel de la cita: bloqueo de la fila (concurrencia simulada) ----

/**
 * La primera lectura de la franja (route model binding) la ve como está; justo
 * después otra petición la cambia. La relectura con bloqueo debe verlo.
 */
function prsChangeBehindTheScenes(int $scheduleId, array $columns): void
{
    $reads = 0;

    PlantReceptionSchedule::retrieved(function (PlantReceptionSchedule $model) use (&$reads, $scheduleId, $columns) {
        if ($model->id === $scheduleId && ++$reads === 1) {
            DB::table('plant_reception_schedules')->where('id', $scheduleId)->update($columns);
        }
    });
}

test('confirm() responde 409 si la franja recibió una contrapropuesta mientras tanto', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->json('plant_reception_schedule.id');

    prsChangeBehindTheScenes($scheduleId, [
        'status' => PlantReceptionSchedule::STATUS_COUNTER_PROPOSED,
        'counter_proposed_date' => now()->addDays(4)->toDateString(),
        'counter_proposed_start_at' => now()->addDays(4)->setTime(9, 0),
        'counter_proposed_end_at' => now()->addDays(4)->setTime(11, 0),
        'counter_proposed_by' => $receiverActor->id,
        'counter_proposed_at' => now(),
    ]);

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")->assertStatus(409);

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe(PlantReceptionSchedule::STATUS_COUNTER_PROPOSED);
});

test('counterPropose() responde 409 si la franja se confirmó mientras tanto', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->json('plant_reception_schedule.id');

    prsChangeBehindTheScenes($scheduleId, ['status' => PlantReceptionSchedule::STATUS_CONFIRMED, 'confirmed_by' => $receiverActor->id, 'confirmed_at' => now()]);

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", prsCounterPayload())->assertStatus(409);

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe(PlantReceptionSchedule::STATUS_CONFIRMED);
});

test('reschedule() responde 409 si la franja ya fue reprogramada mientras tanto', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->json('plant_reception_schedule.id');
    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/confirm")->assertOk();

    prsChangeBehindTheScenes($scheduleId, ['status' => PlantReceptionSchedule::STATUS_SUPERSEDED, 'is_active' => false]);

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/reschedule", [...prsSlotPayload(), 'reschedule_reason' => 'Cambio'])
        ->assertStatus(409);

    expect(PlantReceptionSchedule::query()->where('unload_request_id', $unloadRequest->id)->count())->toBe(1);
});

// ---- Panel de la cita: lado y "lo propuse yo", sin usernames ajenos ----

test('show() expone el lado del proponente y si fue el propio usuario, sin ids ni usernames de usuario', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $asCarrier = $this->actingAs($carrierActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.proposed_by_side', 'receiving')
        ->assertJsonPath('plant_reception_schedule.proposed_by_me', false)
        ->assertJsonPath('plant_reception_schedule.counter_proposed_by_side', null)
        ->assertJsonPath('plant_reception_schedule.counter_proposed_by_me', false);

    expect($asCarrier->json('plant_reception_schedule'))->not->toHaveKeys(['proposed_by_user', 'proposed_by_user_id', 'counter_proposed_by', 'confirmed_by'])
        ->and($asCarrier->getContent())->not->toContain($receiverActor->username);

    $this->actingAs($receiverActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.proposed_by_me', true);
});

test('counterPropose() responde con el lado de quien contrapropuso y counter_proposed_by_role guardado', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->json('plant_reception_schedule.id');

    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", prsCounterPayload())
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.counter_proposed_by_side', 'requesting')
        ->assertJsonPath('plant_reception_schedule.counter_proposed_by_me', true);

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->counter_proposed_by_role)->not->toBeNull()
        ->and(PlantReceptionSchedule::query()->findOrFail($scheduleId)->counter_proposed_by_role)->not->toBe(PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR);
});

test('el personal de EcoLink sigue viendo los usuarios de la franja', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->assertCreated();

    $this->actingAs(prsPlatformStaffActor(['plant_reception_schedules.read']))
        ->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.proposed_by_user_id', $receiverActor->id)
        ->assertJsonPath('plant_reception_schedule.proposed_by_user.username', $receiverActor->username);
});

test('la migración completa counter_proposed_by_role de las filas existentes desde el usuario', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())->json('plant_reception_schedule.id');
    $this->actingAs($carrierActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/counter-propose", prsCounterPayload())->assertOk();
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update(['counter_proposed_by_role' => null]);

    $migration = require database_path('migrations/2026_11_08_000003_add_counter_proposed_by_role_to_plant_reception_schedules_table.php');
    $migration->backfill();

    expect(DB::table('plant_reception_schedules')->where('id', $scheduleId)->value('counter_proposed_by_role'))
        ->toBe(PlantReceptionSchedule::ROLE_GENERATOR);
});

// ---- Panel de la cita (2026-11-07): agenda por instante de inicio ----
// Filas viejas pueden tener `scheduled_date` con el día UTC. La agenda acepta
// `start_from`/`start_to` (ISO con zona) contra `scheduled_start_at`;
// `date_from`/`date_to` siguen funcionando como antes.

test('index() filtra por start_from/start_to contra la hora de inicio, aunque scheduled_date esté en el día UTC', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", [
        'scheduled_date' => substr(prsBogota(2, 21), 0, 10),
        'scheduled_start_at' => prsBogota(2, 21),
        'scheduled_end_at' => prsBogota(2, 23),
    ])->assertCreated()->json('plant_reception_schedule.id');

    // Fila "vieja": el día guardado es el de UTC (el siguiente).
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update(['scheduled_date' => now()->addDays(3)->toDateString()]);

    $dayStart = urlencode(prsBogota(2, 0));
    $dayEnd = urlencode(now()->addDays(2)->format('Y-m-d').'T23:59:59-05:00');
    $branch = $unloadRequest->receiving_branch_id;

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from={$dayStart}&start_to={$dayEnd}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduleId);

    $nextDay = urlencode(prsBogota(3, 0));
    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from={$nextDay}")
        ->assertOk()->assertJsonCount(0, 'data');

    // Compatibilidad: date_from/date_to siguen filtrando por scheduled_date.
    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&date_from=".now()->addDays(3)->toDateString())
        ->assertOk()->assertJsonCount(1, 'data');
});

test('index() valida start_from/start_to', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$unloadRequest->receiving_branch_id}&start_from=no-es-fecha")
        ->assertUnprocessable()->assertJsonValidationErrors('start_from');
});
