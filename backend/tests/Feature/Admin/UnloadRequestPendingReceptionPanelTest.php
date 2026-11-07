<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\Vehicle;
use App\Models\Waste;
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

// Spec 010 (FR-008, decisión 5, contracts/api.md): panel de pendientes del
// calendario -- `GET unload-requests` con `service_modality=SELF_TRANSPORT` y
// `without_reception_schedule=1`, y los campos de la tarjeta. Prefijo `urp`.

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
 * Solicitud Aprobada en la sede `$receivingBranch`, armada directo en BD.
 */
function urpRequest(Branch $receivingBranch, string $modality = UnloadRequest::MODALITY_SELF_TRANSPORT, array $quantities = [100], string $status = 'APPROVED'): UnloadRequest
{
    $generator = Organization::factory()->create(['legal_name' => 'Generador '.fake()->unique()->numerify('###')]);
    $vehicle = Vehicle::factory()->create(['organization_id' => $generator->id]);

    $request = UnloadRequest::factory()->create([
        'tenant_organization_id' => $generator->id,
        'carrier_organization_id' => $generator->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'receiving_branch_id' => $receivingBranch->id,
        'service_modality' => $modality,
        'vehicle_id' => $vehicle->id,
        'estimated_arrival_at' => now()->addDays(2)->setTime(13, 30),
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);

    foreach (array_values($quantities) as $index => $quantity) {
        UnloadRequestItem::query()->create([
            'tenant_organization_id' => $generator->id,
            'unload_request_id' => $request->id,
            'waste_id' => Waste::factory()->create()->id,
            'requested_quantity' => $quantity,
            'unit_of_measure' => 'KG',
            'line_number' => $index + 1,
            'is_active' => true,
        ]);
    }

    return $request->fresh();
}

function urpPlant(): array
{
    $receiver = Organization::factory()->create();

    return [Branch::factory()->create(['organization_id' => $receiver->id]), actorWithSeededRoles(['OPERACIONES'], $receiver->id)];
}

function urpPanelUrl(Branch $branch): string
{
    return "/api/admin/unload-requests?receiving_branch_id={$branch->id}&status=APPROVED&service_modality=SELF_TRANSPORT&without_reception_schedule=1";
}

test('spec 010 FR-008, decisión 5: el panel lista solo autotransporte Aprobado sin cita vigente', function () {
    [$branch, $plant] = urpPlant();
    $pending = urpRequest($branch);
    urpRequest($branch, UnloadRequest::MODALITY_COLLECTION);
    urpRequest($branch, status: 'SUBMITTED');
    $withDraft = urpRequest($branch);
    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $withDraft->tenant_organization_id,
        'unload_request_id' => $withDraft->id, 'receiving_branch_id' => $branch->id,
    ]);
    $withScheduled = urpRequest($branch);
    PlantReceptionSchedule::factory()->scheduled()->create([
        'tenant_organization_id' => $withScheduled->tenant_organization_id,
        'unload_request_id' => $withScheduled->id, 'receiving_branch_id' => $branch->id,
    ]);

    $this->actingAs($plant)->getJson(urpPanelUrl($branch))
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pending->id);
});

test('spec 010 decisión 13: una solicitud con su cita cancelada o un Borrador quitado vuelve al panel', function () {
    [$branch, $plant] = urpPlant();
    $cancelled = urpRequest($branch);
    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $cancelled->tenant_organization_id,
        'unload_request_id' => $cancelled->id, 'receiving_branch_id' => $branch->id,
        'status' => PlantReceptionSchedule::STATUS_CANCELLED, 'is_active' => false,
    ]);
    $removed = urpRequest($branch);
    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $removed->tenant_organization_id,
        'unload_request_id' => $removed->id, 'receiving_branch_id' => $branch->id,
        'is_active' => false,
    ])->delete();

    $ids = collect($this->actingAs($plant)->getJson(urpPanelUrl($branch))->assertOk()->json('data'))->pluck('id')->sort()->values()->all();

    expect($ids)->toBe(collect([$cancelled->id, $removed->id])->sort()->values()->all());
});

test('spec 010 FR-008, contracts/api.md: la tarjeta trae fecha deseada, cantidad total con su unidad, vehículo y organización de origen', function () {
    [$branch, $plant] = urpPlant();
    $request = urpRequest($branch, quantities: [100, 20.5]);

    $row = $this->actingAs($plant)->getJson(urpPanelUrl($branch))->assertOk()->json('data.0');

    expect((float) $row['total_quantity'])->toBe(120.5)
        ->and($row['unit_of_measure'])->toBe('KG')
        ->and($row['vehicle'])->toBe(['id' => $request->vehicle_id, 'plate_number' => $request->vehicle->plate_number])
        ->and($row['origin_organization'])->toBe(['id' => $request->tenant_organization_id, 'legal_name' => $request->tenantOrganization->legal_name])
        ->and($row['estimated_arrival_at'])->not->toBeNull();
});

test('spec 010 contracts/api.md: con unidades distintas la unidad de la cantidad total va en null', function () {
    [$branch, $plant] = urpPlant();
    $request = urpRequest($branch, quantities: [100, 5]);
    DB::table('unload_request_items')->where('unload_request_id', $request->id)->where('line_number', 2)->update(['unit_of_measure' => 'L']);

    $row = $this->actingAs($plant)->getJson(urpPanelUrl($branch))->assertOk()->json('data.0');

    expect($row['unit_of_measure'])->toBeNull();
});

test('spec 010: los filtros nuevos validan sus valores', function () {
    [$branch, $plant] = urpPlant();

    $this->actingAs($plant)->getJson('/api/admin/unload-requests?service_modality=OTRA&without_reception_schedule=quizas')
        ->assertUnprocessable()->assertJsonValidationErrors(['service_modality', 'without_reception_schedule']);
});

test('spec 010 FR-008: un tercero no ve las solicitudes de otra sede en el panel', function () {
    [$branch] = urpPlant();
    urpRequest($branch);
    $outsider = actorWithSeededRoles(['OPERACIONES'], Organization::factory()->create()->id);

    $this->actingAs($outsider)->getJson(urpPanelUrl($branch))->assertOk()->assertJsonCount(0, 'data');
});

test('spec 010: sin los filtros nuevos el listado sigue incluyendo recolección y solicitudes con cita', function () {
    [$branch, $plant] = urpPlant();
    urpRequest($branch, UnloadRequest::MODALITY_COLLECTION);
    $withDraft = urpRequest($branch);
    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $withDraft->tenant_organization_id,
        'unload_request_id' => $withDraft->id, 'receiving_branch_id' => $branch->id,
    ]);

    $this->actingAs($plant)->getJson("/api/admin/unload-requests?receiving_branch_id={$branch->id}")
        ->assertOk()->assertJsonCount(2, 'data');
});

// ---- T033e (B1): el filtro no revela Borradores fuera de la planta ----

test('spec 010 T033e (B1): para el lado que pide, without_reception_schedule solo descarta citas Programadas (no revela un Borrador)', function () {
    [$branch] = urpPlant();
    $withDraft = urpRequest($branch);
    PlantReceptionSchedule::factory()->create([
        'tenant_organization_id' => $withDraft->tenant_organization_id,
        'unload_request_id' => $withDraft->id, 'receiving_branch_id' => $branch->id,
    ]);
    $carrierActor = actorWithSeededRoles(['LOGÍSTICA'], $withDraft->carrier_organization_id);

    $this->actingAs($carrierActor)->getJson('/api/admin/unload-requests?without_reception_schedule=1')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $withDraft->id);

    PlantReceptionSchedule::query()->where('unload_request_id', $withDraft->id)->update(['status' => PlantReceptionSchedule::STATUS_SCHEDULED]);

    $this->actingAs($carrierActor)->getJson('/api/admin/unload-requests?without_reception_schedule=1')
        ->assertOk()->assertJsonCount(0, 'data');
});
