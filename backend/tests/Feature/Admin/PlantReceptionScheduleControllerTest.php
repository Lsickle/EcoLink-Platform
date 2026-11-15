<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Waste;
use App\Models\WorkflowLog;
use Carbon\Carbon;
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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

// Spec 010 -- cita de recepción en planta programada SOLO por la planta
// receptora (decisión 1). Este archivo se reescribió: el flujo bilateral
// (propose / counterPropose / confirm / reschedule) dejó de existir.
// PlantReceptionScheduleController + PlantReceptionScheduleService. Prefijo
// `prs` (Plant Reception Schedule) para no colisionar con `ur`/`ts`/`ml`.
// La notificación por correo se prueba en ReceptionScheduleNotificationTest.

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
 * el lado planta receptora. Ver `seededTransportSideRoleCodesFor()` en
 * `tests/Pest.php`.
 */
function prsActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    return actorWithSeededRoles($codes === [] ? [] : seededTransportSideRoleCodesFor($codes), $tenantOrganizationId);
}

/** Actor del tenant EcoLink (`is_platform_tenant=true`). */
function prsPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return prsActor($codes, $platform->id);
}

/**
 * Solicitud de autotransporte enviada y APROBADA (RN-RCP-015) por la API.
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
 * Modalidad 1 (D-PRG-01): el Gestor recoge con su flota y entrega en su
 * planta; transportador y receptora son la MISMA organización.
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

/** Franja de 2 horas, dos días adelante, en UTC. */
function prsSlotPayload(int $daysAhead = 2, int $hour = 8, int $minutes = 120): array
{
    $start = now()->addDays($daysAhead)->setTime($hour, 0);

    return [
        'scheduled_date' => $start->toDateString(),
        'scheduled_start_at' => $start->toIso8601String(),
        'scheduled_end_at' => $start->copy()->addMinutes($minutes)->toIso8601String(),
    ];
}

/** Hora local de Bogotá (-05:00) en ISO, `$daysAhead` días adelante. */
function prsBogota(int $daysAhead, int $hour, int $minute = 0): string
{
    return now()->addDays($daysAhead)->format('Y-m-d').sprintf('T%02d:%02d:00-05:00', $hour, $minute);
}

/** Crea la cita en Borrador como la planta y devuelve su id. */
function prsCreateDraft(UnloadRequest $unloadRequest, User $receiverActor, ?array $payload = null): int
{
    return test()->actingAs($receiverActor)
        ->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", $payload ?? prsSlotPayload())
        ->assertCreated()
        ->json('plant_reception_schedule.id');
}

/**
 * Deja la cita Programada sin pasar por el correo (la notificación se prueba
 * en ReceptionScheduleNotificationTest).
 */
function prsMarkScheduled(int $scheduleId): void
{
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update([
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
        'last_notified_at' => now(),
        'last_notified_start_at' => DB::raw('scheduled_start_at'),
        'last_notified_end_at' => DB::raw('scheduled_end_at'),
    ]);
}

/**
 * La primera lectura de la cita (route model binding) la ve como está; justo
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

// =====================================================================
// T007 -- Policy y visibilidad (FR-002, FR-003, FR-024)
// =====================================================================

test('spec 010 FR-002: la planta receptora crea la cita', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    prsCreateDraft($unloadRequest, $receiverActor);
});

test('spec 010 FR-002, FR-024: el lado que pide (transportador / Generador) recibe 403 al crear la cita', function () {
    [$unloadRequest, , , $carrierActor] = prsApprovedRequestFixture();

    $this->actingAs($carrierActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertForbidden();

    expect(PlantReceptionSchedule::query()->where('unload_request_id', $unloadRequest->id)->count())->toBe(0);
});

test('spec 010 FR-002: una tercera organización recibe 403 al crear la cita', function () {
    [$unloadRequest] = prsApprovedRequestFixture();
    $foreignActor = prsActor(['plant_reception_schedules.manage'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertForbidden();
});

test('spec 010 FR-002: sin el permiso plant_reception_schedules.manage la planta recibe 403', function () {
    [$unloadRequest, , $receiver] = prsApprovedRequestFixture();
    // Los roles sembrados que leen la cita también la gestionan: un usuario
    // de la planta sin roles no tiene el permiso.
    $withoutPermission = User::factory()->create(['tenant_organization_id' => $receiver->id]);

    $this->actingAs($withoutPermission)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertForbidden();
});

test('spec 010: el personal de EcoLink puede operar como la planta', function () {
    [$unloadRequest] = prsApprovedRequestFixture();
    $staff = prsPlatformStaffActor(['plant_reception_schedules.manage', 'plant_reception_schedules.read']);

    $scheduleId = prsCreateDraft($unloadRequest, $staff);

    $this->actingAs($staff)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", prsSlotPayload(3))->assertOk();
});

test('spec 010 FR-002, FR-024: el lado que pide recibe 403 al mover o quitar la cita', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    prsMarkScheduled($scheduleId);

    $this->actingAs($carrierActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", prsSlotPayload(3))->assertForbidden();
    $this->actingAs($carrierActor)->deleteJson("/api/admin/plant-reception-schedules/{$scheduleId}")->assertForbidden();

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->status)->toBe(PlantReceptionSchedule::STATUS_SCHEDULED);
});

test('spec 010 FR-002: en Modalidad 1 (D-PRG-01) la misma organización programa la cita', function () {
    [$unloadRequest, , $submitterActor] = prsSameOrganizationApprovedRequestFixture();

    prsCreateDraft($unloadRequest, $submitterActor);
});

test('spec 010 FR-003: el lado que pide no ve un Borrador, ni en el calendario ni en el detalle', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    prsCreateDraft($unloadRequest, $receiverActor);
    $branch = $unloadRequest->receiving_branch_id;

    $this->actingAs($carrierActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($carrierActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&status=DRAFT")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($carrierActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule', null);

    // La planta sí lo ve.
    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', PlantReceptionSchedule::STATUS_DRAFT);
    $this->actingAs($receiverActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_DRAFT);
});

test('spec 010 FR-003: el lado que pide ve la cita Programada en el calendario y en el detalle', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    prsMarkScheduled($scheduleId);

    $this->actingAs($carrierActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$unloadRequest->receiving_branch_id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduleId);
    $this->actingAs($carrierActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule.id', $scheduleId)
        ->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_SCHEDULED);
});

test('spec 010 FR-003: el lado que pide ve sus citas canceladas solo si las pide (status=CANCELLED)', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update([
        'status' => PlantReceptionSchedule::STATUS_CANCELLED, 'is_active' => false, 'cancelled_at' => now(),
    ]);
    $branch = $unloadRequest->receiving_branch_id;

    // FR-010: las canceladas no se muestran por defecto.
    $this->actingAs($carrierActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}")
        ->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($carrierActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&status=CANCELLED")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', PlantReceptionSchedule::STATUS_CANCELLED);
});

test('spec 010: show() a una organización ajena responde 403 (IDOR)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    prsCreateDraft($unloadRequest, $receiverActor);
    $foreignActor = prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")->assertForbidden();
});

// ---- index(): calendario por sede receptora ----

test('index() requiere receiving_branch_id (422 si falta)', function () {
    $actor = prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id);

    $this->actingAs($actor)->getJson('/api/admin/plant-reception-schedules')
        ->assertUnprocessable()->assertJsonValidationErrors('receiving_branch_id');
});

test('index() sin el permiso plant_reception_schedules.read recibe 403', function () {
    $actor = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);
    $branch = Branch::factory()->create();

    $this->actingAs($actor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$branch->id)
        ->assertForbidden();
});

test('index() NO devuelve citas a una tercera organización (IDOR)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    prsMarkScheduled(prsCreateDraft($unloadRequest, $receiverActor));
    $foreignActor = prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id);

    $this->actingAs($foreignActor)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$unloadRequest->receiving_branch_id)
        ->assertOk()->assertJsonCount(0, 'data');
});

/**
 * Hallazgo ALTO (especialista-seguridad, 2026-07-20): un actor sin tenant no
 * debe ver citas cuya solicitud tenga `carrier_organization_id=NULL`.
 */
test('index() devuelve lista VACÍA para un actor con tenant_organization_id=NULL', function () {
    $foreignReceiver = Organization::factory()->create();
    $foreignBranch = Branch::factory()->create(['organization_id' => $foreignReceiver->id]);
    $foreignUnloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $foreignReceiver->id,
        'receiving_branch_id' => $foreignBranch->id,
        'carrier_organization_id' => null,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
    ]);
    PlantReceptionSchedule::factory()->scheduled()->create([
        'tenant_organization_id' => $foreignReceiver->id,
        'unload_request_id' => $foreignUnloadRequest->id,
        'receiving_branch_id' => $foreignBranch->id,
    ]);

    $this->actingAs(prsActor(['plant_reception_schedules.read']))
        ->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$foreignBranch->id)
        ->assertOk()->assertJsonCount(0, 'data');
});

test('index() sobre la MISMA sede: el transportador A ve solo su cita, no la del transportador B', function () {
    $receiver = Organization::factory()->create();
    $receivingBranch = Branch::factory()->create(['organization_id' => $receiver->id]);
    $receiverActor = prsActor(['unload_requests.decide', 'plant_reception_schedules.manage', 'plant_reception_schedules.read'], $receiver->id);

    $build = function () use ($receivingBranch, $receiverActor) {
        $carrier = Organization::factory()->create();
        $carrierActor = prsActor(['unload_requests.create', 'unload_requests.update', 'plant_reception_schedules.read'], $carrier->id);
        $id = test()->actingAs($carrierActor)->postJson('/api/admin/unload-requests', selfTransportUnloadRequestPayload(
            $carrier, $receivingBranch, Waste::factory()->create(), selfTransportResources($carrier),
        ))->assertCreated()->json('unload_request.id');
        test()->actingAs($carrierActor)->postJson("/api/admin/unload-requests/{$id}/submit")->assertOk();
        test()->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$id}/approve")->assertOk();
        prsMarkScheduled(prsCreateDraft(UnloadRequest::query()->findOrFail($id), $receiverActor));

        return [$id, $carrierActor];
    };

    [$idA, $actorA] = $build();
    [$idB, $actorB] = $build();

    $this->actingAs($actorA)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$receivingBranch->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.unload_request_id', $idA);
    $this->actingAs($actorB)->getJson('/api/admin/plant-reception-schedules?receiving_branch_id='.$receivingBranch->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.unload_request_id', $idB);
});

test('spec 010 FR-010: index() filtra por start_from/start_to contra la hora de inicio', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor, [
        'scheduled_date' => substr(prsBogota(2, 21), 0, 10),
        'scheduled_start_at' => prsBogota(2, 21),
        'scheduled_end_at' => prsBogota(2, 23),
    ]);
    $branch = $unloadRequest->receiving_branch_id;

    $dayStart = urlencode(prsBogota(2, 0));
    $dayEnd = urlencode(now()->addDays(2)->format('Y-m-d').'T23:59:59-05:00');

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from={$dayStart}&start_to={$dayEnd}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduleId);

    $nextDay = urlencode(prsBogota(3, 0));
    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from={$nextDay}")
        ->assertOk()->assertJsonCount(0, 'data');
});

test('index() valida start_from/start_to y status', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $branch = $unloadRequest->receiving_branch_id;

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from=no-es-fecha")
        ->assertUnprocessable()->assertJsonValidationErrors('start_from');
    // Spec 010 (FR-001): los estados del flujo bilateral ya no existen.
    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&status=PROPOSED")
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('spec 010 edge case: si la solicitud se elimina, su cita deja de mostrarse en el calendario', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    prsCreateDraft($unloadRequest, $receiverActor);
    $unloadRequest->delete();

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$unloadRequest->receiving_branch_id}")
        ->assertOk()->assertJsonCount(0, 'data');
});

test('spec 015 T038a, aclaración 17: la cita de una solicitud que pasó a RECEIVED sigue en el calendario como histórica', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    prsMarkScheduled($scheduleId);
    DB::table('unload_requests')->where('id', $unloadRequest->id)->update([
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'RECEIVED')->value('id'),
    ]);
    $branch = $unloadRequest->receiving_branch_id;

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduleId);
    $this->actingAs($carrierActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduleId);
});

test('spec 015 T038a: la cita de una solicitud en otro estado (p. ej. REJECTED) sigue fuera del calendario', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    prsMarkScheduled($scheduleId);
    DB::table('unload_requests')->where('id', $unloadRequest->id)->update([
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'REJECTED')->value('id'),
    ]);

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$unloadRequest->receiving_branch_id}")
        ->assertOk()->assertJsonCount(0, 'data');
});

// ---- Representación (contracts/api.md) ----

test('spec 010 contracts/api.md: la cita se presenta con la solicitud y el Generador, sin campos del flujo bilateral ni ids de usuario', function () {
    [$unloadRequest, $carrier, , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    prsMarkScheduled($scheduleId);

    foreach ([$receiverActor, $carrierActor] as $actor) {
        $schedule = $this->actingAs($actor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
            ->assertOk()->json('plant_reception_schedule');

        expect($schedule)->toHaveKeys([
            'id', 'unload_request_id', 'receiving_branch_id', 'status', 'scheduled_date', 'scheduled_start_at',
            'scheduled_end_at', 'has_unnotified_changes', 'last_notified_at', 'last_notified_start_at',
            'last_notified_end_at', 'is_active', 'unload_request',
        ])
            ->and($schedule)->not->toHaveKeys([
                'proposed_by_role', 'proposed_by_user_id', 'counter_proposed_start_at', 'counter_proposed_by',
                'confirmed_by', 'confirmed_at', 'created_by', 'updated_by', 'last_notified_by',
            ])
            ->and($schedule['unload_request']['request_number'])->toBe($unloadRequest->request_number)
            ->and($schedule['unload_request']['service_modality'])->toBe(UnloadRequest::MODALITY_SELF_TRANSPORT)
            ->and($schedule['unload_request']['generator_organization']['id'])->toBe($carrier->id)
            ->and($schedule['scheduled_start_at'])->toEndWith('Z');
    }
});

test('spec 010: el personal de EcoLink ve quién notificó la cita', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update(['last_notified_by' => $receiverActor->id]);
    $staff = prsPlatformStaffActor(['plant_reception_schedules.read']);

    $this->actingAs($staff)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule.last_notified_by', $receiverActor->id)
        ->assertJsonPath('plant_reception_schedule.created_by', $receiverActor->id);
});

// =====================================================================
// T009 -- crear, mover y quitar un Borrador (US1)
// =====================================================================

test('spec 010 FR-009: crear la cita la deja en Borrador, con RECEPTION_COORDINATOR y el actor, y la audita (FR-023)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $response = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertCreated()
        ->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_DRAFT)
        ->assertJsonPath('plant_reception_schedule.has_unnotified_changes', false)
        ->assertJsonPath('plant_reception_schedule.last_notified_at', null)
        ->assertJsonPath('plant_reception_schedule.unload_request_id', $unloadRequest->id);

    $schedule = PlantReceptionSchedule::query()->findOrFail($response->json('plant_reception_schedule.id'));

    expect($schedule->proposed_by_role)->toBe(PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR)
        ->and($schedule->proposed_by_user_id)->toBe($receiverActor->id)
        ->and($schedule->is_active)->toBeTrue()
        ->and(WorkflowLog::query()->where('process_type', 'PLANT_RECEPTION_SCHEDULE')->where('process_id', $schedule->id)
            ->where('new_status', PlantReceptionSchedule::STATUS_DRAFT)->exists())->toBeTrue();
});

test('spec 010 RN-RCP-015: no se crea la cita sobre una solicitud que no está Aprobada', function () {
    $carrier = Organization::factory()->create();
    $receiver = Organization::factory()->create();
    $receivingBranch = Branch::factory()->create(['organization_id' => $receiver->id]);
    $carrierActor = prsActor(['unload_requests.create', 'unload_requests.update'], $carrier->id);
    $receiverActor = prsActor(['unload_requests.decide', 'plant_reception_schedules.manage'], $receiver->id);

    $id = $this->actingAs($carrierActor)->postJson('/api/admin/unload-requests', selfTransportUnloadRequestPayload(
        $carrier, $receivingBranch, Waste::factory()->create(), selfTransportResources($carrier),
    ))->assertCreated()->json('unload_request.id');
    $this->actingAs($carrierActor)->postJson("/api/admin/unload-requests/{$id}/submit")->assertOk();

    // Enviada, todavía sin aprobar.
    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$id}/reception-schedule", prsSlotPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('unload_request_id');
});

test('spec 010: no se crea una segunda cita mientras exista una vigente (409)', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    prsCreateDraft($unloadRequest, $receiverActor);

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload(3))
        ->assertStatus(409);

    expect(PlantReceptionSchedule::query()->where('unload_request_id', $unloadRequest->id)->count())->toBe(1);
});

dataset('franjas no válidas', [
    'en el pasado' => [fn () => [
        'scheduled_date' => now()->subDay()->toDateString(),
        'scheduled_start_at' => now()->subDay()->setTime(8, 0)->toIso8601String(),
        'scheduled_end_at' => now()->subDay()->setTime(9, 0)->toIso8601String(),
    ], 'scheduled_start_at'],
    'menos de 15 minutos' => [fn () => prsSlotPayload(2, 8, 10), 'scheduled_end_at'],
    'más de 24 horas' => [fn () => prsSlotPayload(2, 8, 24 * 60 + 15), 'scheduled_end_at'],
    'duración que no es múltiplo de 15 minutos' => [fn () => prsSlotPayload(2, 8, 50), 'scheduled_end_at'],
    'fin antes del inicio' => [fn () => [...prsSlotPayload(), 'scheduled_end_at' => now()->addDays(2)->setTime(7, 0)->toIso8601String()], 'scheduled_end_at'],
    'fecha distinta del día local de inicio' => [fn () => [
        'scheduled_date' => now()->addDays(3)->toDateString(),
        'scheduled_start_at' => prsBogota(2, 20),
        'scheduled_end_at' => prsBogota(2, 21),
    ], 'scheduled_date'],
]);

test('spec 010 FR-009, R6: crear rechaza (422) una franja no válida', function (Closure $payload, string $field) {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", $payload())
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with('franjas no válidas');

test('spec 010 FR-009: mover la cita rechaza (422) una franja no válida', function (Closure $payload, string $field) {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $payload())
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with('franjas no válidas');

test('spec 010 FR-009: se aceptan los límites de 15 minutos y 24 horas', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor, prsSlotPayload(2, 8, 15));

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", prsSlotPayload(2, 8, 24 * 60))->assertOk();
});

test('spec 010 FR-019: guarda en UTC una franja con offset -05:00; la fecha es el día local de inicio', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $start = prsBogota(2, 20);
    $end = prsBogota(2, 21, 15);

    $response = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", [
        'scheduled_date' => substr($start, 0, 10),
        'scheduled_start_at' => $start,
        'scheduled_end_at' => $end,
    ])->assertCreated();

    $row = DB::table('plant_reception_schedules')->where('id', $response->json('plant_reception_schedule.id'))->first();

    expect(Carbon::parse($row->scheduled_start_at)->equalTo(Carbon::parse($start)))->toBeTrue()
        ->and(Carbon::parse($row->scheduled_end_at)->equalTo(Carbon::parse($end)))->toBeTrue()
        // 20:00 en Bogotá ya es el día siguiente en UTC: la fecha es el día LOCAL.
        ->and(substr((string) $row->scheduled_date, 0, 10))->toBe(substr($start, 0, 10))
        ->and(Carbon::parse($response->json('plant_reception_schedule.scheduled_start_at'))->equalTo(Carbon::parse($start)))->toBeTrue();
});

test('spec 010 FR-004, FR-009: mover un Borrador lo actualiza en la misma fila y guarda el horario anterior en el historial', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $original = prsSlotPayload();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor, $original);
    $moved = prsSlotPayload(3, 10, 45);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $moved)
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.id', $scheduleId)
        ->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_DRAFT)
        ->assertJsonPath('plant_reception_schedule.has_unnotified_changes', false);

    $schedule = PlantReceptionSchedule::query()->findOrFail($scheduleId);
    $log = WorkflowLog::query()->where('process_type', 'PLANT_RECEPTION_SCHEDULE')->where('process_id', $scheduleId)
        ->where('event_code', 'PLANT_RECEPTION_SCHEDULE_MOVED')->firstOrFail();

    expect(PlantReceptionSchedule::query()->where('unload_request_id', $unloadRequest->id)->count())->toBe(1)
        ->and($schedule->scheduled_start_at->equalTo(Carbon::parse($moved['scheduled_start_at'])))->toBeTrue()
        ->and($schedule->scheduled_end_at->equalTo(Carbon::parse($moved['scheduled_end_at'])))->toBeTrue()
        ->and($schedule->scheduled_date->toDateString())->toBe($moved['scheduled_date'])
        ->and($log->previous_status)->toBe(PlantReceptionSchedule::STATUS_DRAFT)
        ->and(Carbon::parse($log->metadata['from']['start'])->equalTo(Carbon::parse($original['scheduled_start_at'])))->toBeTrue()
        ->and(Carbon::parse($log->metadata['to']['start'])->equalTo(Carbon::parse($moved['scheduled_start_at'])))->toBeTrue();
});

test('spec 010 FR-005: mover una cita Programada la marca con cambios sin notificar y el lado que pide ve la hora nueva', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    prsMarkScheduled($scheduleId);
    $moved = prsSlotPayload(4, 9);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $moved)
        ->assertOk()
        ->assertJsonPath('plant_reception_schedule.status', PlantReceptionSchedule::STATUS_SCHEDULED)
        ->assertJsonPath('plant_reception_schedule.has_unnotified_changes', true);

    $seen = $this->actingAs($carrierActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule")
        ->assertOk()->json('plant_reception_schedule.scheduled_start_at');

    expect(Carbon::parse($seen)->equalTo(Carbon::parse($moved['scheduled_start_at'])))->toBeTrue();
});

test('spec 010 FR-020: mover responde 409 si la cita cambió mientras tanto', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    $other = now()->addDays(5)->setTime(7, 0);

    prsChangeBehindTheScenes($scheduleId, ['scheduled_start_at' => $other, 'scheduled_end_at' => $other->copy()->addHour()]);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", prsSlotPayload(3))->assertStatus(409);

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId)->scheduled_start_at->equalTo($other))->toBeTrue();
});

test('spec 010: mover una cita cancelada responde 422', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update(['status' => PlantReceptionSchedule::STATUS_CANCELLED, 'is_active' => false]);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", prsSlotPayload(3))
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('spec 010 edge case: quitar un Borrador lo borra (lógico) y la solicitud vuelve a quedar sin cita', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);

    $this->actingAs($receiverActor)->deleteJson("/api/admin/plant-reception-schedules/{$scheduleId}")->assertNoContent();

    $row = DB::table('plant_reception_schedules')->where('id', $scheduleId)->first();

    expect($row->deleted_at)->not->toBeNull()
        ->and($row->is_active)->toBeFalse()
        ->and($unloadRequest->fresh()->activeReceptionSchedule)->toBeNull()
        ->and(WorkflowLog::query()->where('process_id', $scheduleId)->where('event_code', 'PLANT_RECEPTION_SCHEDULE_REMOVED')->exists())->toBeTrue();

    // Se puede volver a programar.
    prsCreateDraft($unloadRequest, $receiverActor);
});

test('spec 010 FR-020: quitar responde 409 si la cita cambió mientras tanto', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);

    prsChangeBehindTheScenes($scheduleId, ['status' => PlantReceptionSchedule::STATUS_SCHEDULED, 'last_notified_at' => now()]);

    $this->actingAs($receiverActor)->deleteJson("/api/admin/plant-reception-schedules/{$scheduleId}")->assertStatus(409);

    expect(PlantReceptionSchedule::query()->find($scheduleId))->not->toBeNull();
});

test('spec 010 R6: las rutas del flujo bilateral ya no existen', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);

    foreach (['counter-propose', 'confirm', 'reschedule'] as $action) {
        $this->actingAs($receiverActor)->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/{$action}")->assertNotFound();
    }
});

// =====================================================================
// T028 -- el detalle de la solicitud presenta la cita (R7)
// =====================================================================

test('spec 010 R7: el detalle de la solicitud presenta la cita con el mismo presentador, sin ids de usuario', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);

    $schedule = $this->actingAs($receiverActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")
        ->assertOk()->json('unload_request.active_reception_schedule');

    expect($schedule['id'])->toBe($scheduleId)
        ->and($schedule['status'])->toBe(PlantReceptionSchedule::STATUS_DRAFT)
        ->and($schedule)->toHaveKeys(['has_unnotified_changes', 'last_notified_at', 'unload_request'])
        ->and($schedule)->not->toHaveKeys(['proposed_by_user_id', 'proposed_by_role', 'counter_proposed_by', 'confirmed_by', 'created_by', 'updated_by']);
});

test('spec 010 FR-003, R7: en el detalle de la solicitud el lado que pide recibe null mientras la cita está en Borrador', function () {
    [$unloadRequest, , , $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);

    $this->actingAs($carrierActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")
        ->assertOk()->assertJsonPath('unload_request.active_reception_schedule', null);

    prsMarkScheduled($scheduleId);

    $schedule = $this->actingAs($carrierActor)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")
        ->assertOk()->json('unload_request.active_reception_schedule');

    expect($schedule['id'])->toBe($scheduleId)
        ->and($schedule['status'])->toBe(PlantReceptionSchedule::STATUS_SCHEDULED)
        ->and($schedule)->not->toHaveKeys(['proposed_by_user_id', 'created_by', 'last_notified_by']);
});

test('spec 010 R7: en el detalle de la solicitud el personal de EcoLink ve los ids de usuario de la cita', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    prsCreateDraft($unloadRequest, $receiverActor);
    $staff = prsPlatformStaffActor(['unload_requests.read', 'plant_reception_schedules.read']);

    $this->actingAs($staff)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")
        ->assertOk()->assertJsonPath('unload_request.active_reception_schedule.created_by', $receiverActor->id);
});

// =====================================================================
// /code-review (2026-11-07)
// =====================================================================

// ---- 1. El día de la cita es el día local de la PLANTA, no el del offset ----

test('spec 010 FR-019 (code-review 1): una franja de las 19:00 en Bogotá enviada en Z (T00:00:00Z) se acepta con el día local', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $utcDay = now()->addDays(3)->format('Y-m-d');
    $localDay = now()->addDays(2)->format('Y-m-d');
    $payload = fn (string $date) => [
        'scheduled_date' => $date,
        'scheduled_start_at' => "{$utcDay}T00:00:00Z",
        'scheduled_end_at' => "{$utcDay}T01:00:00Z",
    ];

    // El día UTC no es el día de la cita en Bogotá.
    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", $payload($utcDay))
        ->assertUnprocessable()->assertJsonValidationErrors('scheduled_date');

    $id = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", $payload($localDay))
        ->assertCreated()->assertJsonPath('plant_reception_schedule.scheduled_date', $localDay)->json('plant_reception_schedule.id');

    // Y con el offset local también.
    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$id}", [
        'scheduled_date' => $localDay,
        'scheduled_start_at' => "{$localDay}T19:15:00-05:00",
        'scheduled_end_at' => "{$localDay}T20:15:00-05:00",
    ])->assertOk()->assertJsonPath('plant_reception_schedule.scheduled_date', $localDay);
});

test('spec 010 FR-019 (code-review 1): con otra zona horaria de la planta cambia el día válido', function () {
    [$unloadRequest, , $receiver, , $receiverActor] = prsApprovedRequestFixture();
    $receiver->forceFill(['timezone' => 'Asia/Tokyo'])->save();
    $utcDay = now()->addDays(3)->format('Y-m-d');
    $payload = fn (string $date) => [
        'scheduled_date' => $date,
        'scheduled_start_at' => "{$utcDay}T20:00:00Z",
        'scheduled_end_at' => "{$utcDay}T21:00:00Z",
    ];

    // 20:00Z es el día siguiente en Tokio (+09:00).
    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", $payload($utcDay))
        ->assertUnprocessable()->assertJsonValidationErrors('scheduled_date');
    $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", $payload(now()->addDays(4)->format('Y-m-d')))
        ->assertCreated();
});

// ---- 2. Concurrencia optimista con expected_updated_at ----

test('spec 010 FR-020 (code-review 2): PATCH, notify y DELETE responden 409 si expected_updated_at no es el vigente', function () {
    Notification::fake();
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $created = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertCreated()->json('plant_reception_schedule');
    $stale = $created['updated_at'];

    // Otra persona mueve la cita (sin expected_updated_at: compatibilidad).
    $fresh = $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$created['id']}", prsSlotPayload(3))
        ->assertOk()->json('plant_reception_schedule.updated_at');

    expect($fresh)->not->toBe($stale);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$created['id']}", [...prsSlotPayload(4), 'expected_updated_at' => $stale])
        ->assertStatus(409);
    $this->actingAs($receiverActor)->postJson("/api/admin/plant-reception-schedules/{$created['id']}/notify", ['expected_updated_at' => $stale])
        ->assertStatus(409);
    $this->actingAs($receiverActor)->deleteJson("/api/admin/plant-reception-schedules/{$created['id']}", ['expected_updated_at' => $stale])
        ->assertStatus(409);

    $schedule = PlantReceptionSchedule::query()->findOrFail($created['id']);
    expect($schedule->status)->toBe(PlantReceptionSchedule::STATUS_DRAFT)
        ->and($schedule->scheduled_date->toDateString())->toBe(prsSlotPayload(3)['scheduled_date']);

    // Con el valor vigente, pasa.
    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$created['id']}", [...prsSlotPayload(4), 'expected_updated_at' => $fresh])
        ->assertOk();
});

test('spec 010 FR-020 (code-review 2): updated_at se expone con microsegundos', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();

    $updatedAt = $this->actingAs($receiverActor)->postJson("/api/admin/unload-requests/{$unloadRequest->id}/reception-schedule", prsSlotPayload())
        ->assertCreated()->json('plant_reception_schedule.updated_at');

    expect($updatedAt)->toMatch('/T\d{2}:\d{2}:\d{2}\.\d{6}Z$/');
});

// ---- 3. El calendario filtra por solapamiento ----

test('spec 010 FR-010 (code-review 3): una franja que empieza antes del rango y termina dentro aparece en el calendario', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $id = prsCreateDraft($unloadRequest, $receiverActor, [
        'scheduled_date' => substr(prsBogota(2, 23), 0, 10),
        'scheduled_start_at' => prsBogota(2, 23),
        'scheduled_end_at' => now()->addDays(3)->format('Y-m-d').'T01:00:00-05:00',
    ]);
    $branch = $unloadRequest->receiving_branch_id;
    $from = urlencode(prsBogota(3, 0));
    $to = urlencode(prsBogota(4, 0));

    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from={$from}&start_to={$to}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $id);

    // Termina justo al inicio del rango: no se solapa.
    $fromAtEnd = urlencode(now()->addDays(3)->format('Y-m-d').'T01:00:00-05:00');
    $this->actingAs($receiverActor)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$branch}&start_from={$fromAtEnd}&start_to={$to}")
        ->assertOk()->assertJsonCount(0, 'data');
});

// ---- 4. Editar una cita en curso ----

test('spec 010 FR-009 (code-review 4): una cita en curso se puede alargar si el inicio no cambia; el fin debe ser futuro', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor);
    $start = now()->subHour()->startOfHour();
    DB::table('plant_reception_schedules')->where('id', $scheduleId)->update([
        'scheduled_date' => $start->copy()->setTimezone('America/Bogota')->toDateString(),
        'scheduled_start_at' => $start, 'scheduled_end_at' => $start->copy()->addHours(2),
    ]);
    $slot = fn (Carbon $from, Carbon $to) => [
        'scheduled_date' => $from->copy()->setTimezone('America/Bogota')->toDateString(),
        'scheduled_start_at' => $from->toIso8601String(),
        'scheduled_end_at' => $to->toIso8601String(),
    ];

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $slot($start, $start->copy()->addHours(3)))
        ->assertOk();

    // El fin ya pasó.
    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $slot($start, $start->copy()->addMinutes(15)))
        ->assertUnprocessable()->assertJsonValidationErrors('scheduled_end_at');

    // Un inicio NUEVO en el pasado sigue sin poder guardarse.
    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $slot($start->copy()->addMinutes(15), $start->copy()->addHours(3)))
        ->assertUnprocessable()->assertJsonValidationErrors('scheduled_start_at');
});

// ---- 6. La marca de cambios sin notificar compara con lo notificado ----

test('spec 010 FR-005 (code-review 6): devolver una Programada a su horario notificado deja la marca en false', function () {
    [$unloadRequest, , , , $receiverActor] = prsApprovedRequestFixture();
    $original = prsSlotPayload();
    $scheduleId = prsCreateDraft($unloadRequest, $receiverActor, $original);
    prsMarkScheduled($scheduleId);

    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", prsSlotPayload(3))
        ->assertOk()->assertJsonPath('plant_reception_schedule.has_unnotified_changes', true);
    $this->actingAs($receiverActor)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", $original)
        ->assertOk()->assertJsonPath('plant_reception_schedule.has_unnotified_changes', false);
});

// ---- 10. Sedes del selector del calendario ----

/** Rol de negocio activo (GESTOR, SUBGESTOR, GENERATOR…) para la organización. */
function prsGrantBusinessRole(Organization $organization, string $code): void
{
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', $code)->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
}

test('spec 010 (code-review 10): GET plant-reception-schedules/branches da a la planta sus sedes y al lado que pide las receptoras de sus solicitudes Aprobadas', function () {
    [$unloadRequest, $carrier, $receiver, $carrierActor, $receiverActor] = prsApprovedRequestFixture();
    prsGrantBusinessRole($receiver, 'GESTOR');
    $otherOwnBranch = Branch::factory()->create(['organization_id' => $receiver->id]);
    // Una segunda solicitud Aprobada a la misma sede: la sede sale una vez.
    $second = $unloadRequest->replicate(['uuid', 'request_number']);
    $second->forceFill(['request_number' => 'SOL-DUP-'.$unloadRequest->id])->save();
    // Una solicitud Enviada (no Aprobada) a otra sede no cuenta.
    $pendingBranch = Branch::factory()->create();
    UnloadRequest::factory()->create([
        'carrier_organization_id' => $carrier->id, 'receiving_branch_id' => $pendingBranch->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id'),
    ]);

    $plantBranches = collect($this->actingAs($receiverActor)->getJson('/api/admin/plant-reception-schedules/branches')->assertOk()->json('branches'));

    expect($plantBranches->pluck('id')->sort()->values()->all())->toBe(collect([$unloadRequest->receiving_branch_id, $otherOwnBranch->id])->sort()->values()->all())
        ->and($plantBranches->pluck('own')->unique()->all())->toBe([true])
        ->and($plantBranches->first()['organization'])->toBe(['id' => $receiver->id, 'legal_name' => $receiver->legal_name]);

    $carrierBranches = $this->actingAs($carrierActor)->getJson('/api/admin/plant-reception-schedules/branches')->assertOk()->json('branches');

    expect($carrierBranches)->toHaveCount(1)
        ->and($carrierBranches[0]['id'])->toBe($unloadRequest->receiving_branch_id)
        ->and($carrierBranches[0]['own'])->toBeFalse()
        ->and($carrierBranches[0])->toHaveKeys(['id', 'name', 'organization', 'own']);
});

test('spec 010 (code-review 10): un tercero y un usuario sin tenant no reciben sedes ajenas; sin permiso, 403', function () {
    [$unloadRequest] = prsApprovedRequestFixture();

    $this->actingAs(prsActor(['plant_reception_schedules.read'], Organization::factory()->create()->id))
        ->getJson('/api/admin/plant-reception-schedules/branches')->assertOk()->assertJsonCount(0, 'branches');
    $this->actingAs(prsActor(['plant_reception_schedules.read']))
        ->getJson('/api/admin/plant-reception-schedules/branches')->assertOk()->assertJsonCount(0, 'branches');
    $this->actingAs(User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]))
        ->getJson('/api/admin/plant-reception-schedules/branches')->assertForbidden();
});

test('spec 010 (code-review 10): el personal de EcoLink recibe las sedes de la organización que escoge', function () {
    [$unloadRequest, $carrier, $receiver] = prsApprovedRequestFixture();
    prsGrantBusinessRole($receiver, 'GESTOR');
    $staff = prsPlatformStaffActor(['plant_reception_schedules.read']);

    $this->actingAs($staff)->getJson("/api/admin/plant-reception-schedules/branches?organization_id={$receiver->id}")
        ->assertOk()->assertJsonCount(1, 'branches')
        ->assertJsonPath('branches.0.id', $unloadRequest->receiving_branch_id)
        ->assertJsonPath('branches.0.own', true);
    // Un Generador puro no tiene sedes receptoras, aunque lo escoja el personal de EcoLink.
    $this->actingAs($staff)->getJson("/api/admin/plant-reception-schedules/branches?organization_id={$carrier->id}")
        ->assertOk()->assertJsonCount(0, 'branches');
    $this->actingAs($staff)->getJson('/api/admin/plant-reception-schedules/branches')
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

dataset('organizaciones que pueden recibir', ['Gestor' => ['GESTOR'], 'Subgestor' => ['SUBGESTOR']]);

test('spec 010 (code-review 10): una planta nueva (Gestor o Subgestor) sin solicitudes ve sus sedes como propias', function (string $role) {
    $plant = Organization::factory()->create();
    prsGrantBusinessRole($plant, $role);
    $branch = Branch::factory()->create(['organization_id' => $plant->id]);
    Branch::factory()->create(['organization_id' => $plant->id, 'is_active' => false]);

    $this->actingAs(prsActor(['plant_reception_schedules.read'], $plant->id))
        ->getJson('/api/admin/plant-reception-schedules/branches')
        ->assertOk()->assertJsonCount(1, 'branches')
        ->assertJsonPath('branches.0.id', $branch->id)
        ->assertJsonPath('branches.0.own', true);
})->with('organizaciones que pueden recibir');

test('spec 010 (code-review 10): un Generador puro no ve sus propias sedes como receptoras', function () {
    $generator = Organization::factory()->create();
    prsGrantBusinessRole($generator, 'GENERATOR');
    Branch::factory()->create(['organization_id' => $generator->id]);

    $this->actingAs(prsActor(['plant_reception_schedules.read'], $generator->id))
        ->getJson('/api/admin/plant-reception-schedules/branches')
        ->assertOk()->assertJsonCount(0, 'branches');
});
