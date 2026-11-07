<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Waste;
use App\Policies\PlantReceptionSchedulePolicy;
use App\Policies\UnloadRequestPolicy;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\MeasurementUnitSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;
use Illuminate\Support\Facades\DB;

// Spec 010 (decisión 16, T033f, revisión de seguridad B4): en una solicitud
// de RECOLECCIÓN, el Generador dueño de la sede de origen ve en solo lectura
// la solicitud de descargue y su cita Programada -- como el lado que pide en
// autotransporte --, sin Borradores ni acciones. Prefijo `ucg`.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
});

/**
 * Recolección (Modalidad 1, D-PRG-01): el Gestor recoge con su flota en la
 * sede del Generador y entrega en su propia planta.
 *
 * @return array{request: UnloadRequest, generator: Organization, gestor: Organization, generatorUser: User, plant: User}
 */
function ucgScenario(string $status = 'APPROVED'): array
{
    $generator = Organization::factory()->create();
    $gestor = Organization::factory()->create();
    $request = UnloadRequest::factory()->create([
        'tenant_organization_id' => $gestor->id,
        'carrier_organization_id' => $gestor->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'receiving_branch_id' => Branch::factory()->create(['organization_id' => $gestor->id])->id,
        'service_modality' => UnloadRequest::MODALITY_COLLECTION,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);
    UnloadRequestItem::query()->create([
        'tenant_organization_id' => $gestor->id, 'unload_request_id' => $request->id,
        'waste_id' => Waste::factory()->create()->id, 'requested_quantity' => 10,
        'unit_of_measure' => 'KG', 'line_number' => 1, 'is_active' => true,
    ]);

    // El Generador con todos los roles que podrían darle alguna acción.
    $generatorUser = actorWithSeededRoles(['LOGÍSTICA', 'OPERACIONES', 'ADMINISTRADOR'], $generator->id);

    return [
        'request' => $request->fresh(), 'generator' => $generator, 'gestor' => $gestor,
        'generatorUser' => $generatorUser, 'plant' => actorWithSeededRoles(['OPERACIONES'], $gestor->id),
    ];
}

function ucgSchedule(UnloadRequest $request, bool $scheduled): PlantReceptionSchedule
{
    $factory = PlantReceptionSchedule::factory();

    return ($scheduled ? $factory->scheduled() : $factory)->create([
        'tenant_organization_id' => $request->tenant_organization_id,
        'unload_request_id' => $request->id,
        'receiving_branch_id' => $request->receiving_branch_id,
    ]);
}

test('spec 010 decisión 16: el Generador de una recolección ve la solicitud en index y show', function () {
    ['request' => $request, 'generatorUser' => $user] = ucgScenario();

    $this->actingAs($user)->getJson('/api/admin/unload-requests')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $request->id);
    // El selector de sede del calendario se arma con las solicitudes Aprobadas.
    $this->actingAs($user)->getJson('/api/admin/unload-requests?status=APPROVED')
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.receiving_branch_id', $request->receiving_branch_id);
    $this->actingAs($user)->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()->assertJsonPath('unload_request.id', $request->id);
});

test('spec 010 decisión 16: el Generador ve la cita Programada en el detalle, en la cita y en la agenda', function () {
    ['request' => $request, 'generatorUser' => $user] = ucgScenario();
    $schedule = ucgSchedule($request, scheduled: true);

    $this->actingAs($user)->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()->assertJsonPath('unload_request.active_reception_schedule.id', $schedule->id);
    $this->actingAs($user)->getJson("/api/admin/unload-requests/{$request->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule.id', $schedule->id);
    $this->actingAs($user)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$request->receiving_branch_id}")
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $schedule->id);
});

test('spec 010 decisión 16, FR-003: el Generador no ve el Borrador de una recolección', function () {
    ['request' => $request, 'generatorUser' => $user] = ucgScenario();
    ucgSchedule($request, scheduled: false);

    $this->actingAs($user)->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()->assertJsonPath('unload_request.active_reception_schedule', null);
    $this->actingAs($user)->getJson("/api/admin/unload-requests/{$request->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule', null);
    $this->actingAs($user)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$request->receiving_branch_id}")
        ->assertOk()->assertJsonCount(0, 'data');
    // T033e: el filtro del panel tampoco delata el Borrador.
    $this->actingAs($user)->getJson('/api/admin/unload-requests?without_reception_schedule=1')
        ->assertOk()->assertJsonCount(1, 'data');
});

test('spec 010 decisión 16: el Generador no tiene acciones sobre la solicitud ni sobre la cita', function () {
    ['request' => $request, 'generatorUser' => $user] = ucgScenario('SUBMITTED');
    $requestPolicy = new UnloadRequestPolicy;

    expect($requestPolicy->manage($user, $request))->toBeFalse()
        ->and($requestPolicy->decide($user, $request))->toBeFalse();

    $this->actingAs($user)->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertForbidden();
    $this->actingAs($user)->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'No'])->assertForbidden();

    DB::table('unload_requests')->where('id', $request->id)
        ->update(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id')]);
    $request = $request->fresh();
    $schedule = ucgSchedule($request, scheduled: true);
    $schedulePolicy = new PlantReceptionSchedulePolicy;
    $slot = [
        'scheduled_date' => now()->addDays(3)->toDateString(),
        'scheduled_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'scheduled_end_at' => now()->addDays(3)->setTime(10, 0)->toIso8601String(),
    ];

    expect($schedulePolicy->proposeOn($user, $request))->toBeFalse()
        ->and($schedulePolicy->manage($user, $schedule))->toBeFalse()
        ->and($schedulePolicy->viewNotifications($user, $schedule))->toBeFalse();

    $this->actingAs($user)->patchJson("/api/admin/plant-reception-schedules/{$schedule->id}", $slot)->assertForbidden();
    $this->actingAs($user)->postJson("/api/admin/plant-reception-schedules/{$schedule->id}/notify")->assertForbidden();
    $this->actingAs($user)->deleteJson("/api/admin/plant-reception-schedules/{$schedule->id}")->assertForbidden();
    $this->actingAs($user)->getJson("/api/admin/plant-reception-schedules/{$schedule->id}/notifications")->assertForbidden();
});

test('spec 010 decisión 16: la solicitud de recolección todavía en Borrador no la ve el Generador', function () {
    ['request' => $request, 'generatorUser' => $user] = ucgScenario('DRAFT');

    $this->actingAs($user)->getJson('/api/admin/unload-requests')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($user)->getJson("/api/admin/unload-requests/{$request->id}")->assertForbidden();
});

test('spec 010 decisión 16: otra organización ajena sigue sin ver la recolección', function () {
    ['request' => $request] = ucgScenario();
    ucgSchedule($request, scheduled: true);
    $outsider = actorWithSeededRoles(['LOGÍSTICA', 'OPERACIONES'], Organization::factory()->create()->id);

    $this->actingAs($outsider)->getJson('/api/admin/unload-requests')->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($outsider)->getJson("/api/admin/unload-requests/{$request->id}")->assertForbidden();
    $this->actingAs($outsider)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$request->receiving_branch_id}")
        ->assertOk()->assertJsonCount(0, 'data');
});
