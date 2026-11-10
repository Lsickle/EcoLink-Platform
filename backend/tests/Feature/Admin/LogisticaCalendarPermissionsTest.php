<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Role;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Database\Seeders\TransportStatusSeeder;

/*
 * Decisión del usuario (2026-11-09): LOGÍSTICA recibe los `.read` que
 * necesitan el Calendario viejo de Programación Logística
 * (`service_requests.read`, `branches.read`) y el mapa "Programación por
 * Localidad" (`geography.read`). Antes, el Calendario salía vacío sin aviso
 * porque esos endpoints respondían 403. Se usa el rol LOGÍSTICA REAL
 * sembrado por `RolePermissionSeeder`, sin permisos fabricados a mano.
 */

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
});

function lcpOrganization(string $businessRoleCode): Organization
{
    $organization = Organization::factory()->create();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', $businessRoleCode)->value('id'),
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

function lcpLogisticaActor(Organization $organization): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $organization->id]);

    UserRole::query()->create([
        'user_id' => $actor->id,
        'role_id' => Role::query()->where('code', 'LOGÍSTICA')->value('id'),
        'is_active' => true,
    ]);

    return $actor;
}

/**
 * Solicitud APROBADA del Generador con un ítem ACEPTADO evaluado por el
 * Gestor -- lo que el panel de pendientes del Calendario ofrece programar.
 */
function lcpApprovedRequest(Organization $generator, Organization $gestor): WasteServiceRequest
{
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $branch->id,
        'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'APPROVED')->value('id'),
    ]);

    WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
        'item_status_id' => ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id'),
    ]);

    return $serviceRequest;
}

test('LOGÍSTICA obtiene 200 en todos los endpoints del Calendario, el Tablero de Despacho y el mapa por localidad', function (string $uri) {
    $gestor = lcpOrganization('GESTOR');
    $actor = lcpLogisticaActor($gestor);

    expect($actor->hasRole('ADMINISTRADOR'))->toBeFalse();

    $this->actingAs($actor)->getJson($uri)->assertOk();
})->with([
    // Calendario viejo (useTransportScheduleCalendarState).
    'pendientes' => '/api/admin/service-requests?per_page=50&schedulable=1',
    'vehículos' => '/api/admin/vehicles?per_page=100&operational_status=ACTIVE',
    'conductores' => '/api/admin/transport-personnel?per_page=100&is_active=1',
    'sedes' => '/api/admin/branches?per_page=100',
    // Tablero de Despacho.
    'rutas' => '/api/admin/transport-routes?per_page=100&is_active=1',
    'programaciones' => '/api/admin/transport-schedules?per_page=100',
    // Programación por Localidad.
    'localidades' => '/api/admin/localities?per_page=100',
    'resumen por localidad' => '/api/admin/transport-schedules/locality-summary?date=2026-11-09',
]);

test('LOGÍSTICA ve en el Calendario las solicitudes que su organización programa y no las de otra organización', function () {
    $generator = lcpOrganization('GENERATOR');
    $gestor = lcpOrganization('GESTOR');
    $ownRequest = lcpApprovedRequest($generator, $gestor);

    $otherGenerator = lcpOrganization('GENERATOR');
    $otherGestor = lcpOrganization('GESTOR');
    $foreignRequest = lcpApprovedRequest($otherGenerator, $otherGestor);

    $actor = lcpLogisticaActor($gestor);

    foreach (['/api/admin/service-requests', '/api/admin/service-requests?schedulable=1'] as $uri) {
        $ids = collect($this->actingAs($actor)->getJson($uri)->assertOk()->json('data'))->pluck('id');

        expect($ids)->toContain($ownRequest->id)
            ->not->toContain($foreignRequest->id);
    }

    $this->actingAs($actor)->getJson("/api/admin/service-requests/{$ownRequest->id}")->assertOk();
    $this->actingAs($actor)->getJson("/api/admin/service-requests/{$foreignRequest->id}")->assertForbidden();
});

test('LOGÍSTICA solo ve las sedes de su organización, aunque pida otra con organization_id', function () {
    $gestor = lcpOrganization('GESTOR');
    $ownBranch = Branch::factory()->create(['organization_id' => $gestor->id]);

    $other = lcpOrganization('GESTOR');
    $foreignBranch = Branch::factory()->create(['organization_id' => $other->id]);

    $actor = lcpLogisticaActor($gestor);

    foreach (['/api/admin/branches?per_page=100', "/api/admin/branches?per_page=100&organization_id={$other->id}"] as $uri) {
        $ids = collect($this->actingAs($actor)->getJson($uri)->assertOk()->json('data'))->pluck('id');

        expect($ids)->toContain($ownBranch->id)
            ->not->toContain($foreignBranch->id);
    }

    $this->actingAs($actor)->getJson("/api/admin/branches/{$ownBranch->id}")->assertOk();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$foreignBranch->id}")->assertForbidden();
});

test('LOGÍSTICA sigue sin gestionar sedes ni solicitudes: solo recibe los .read', function () {
    $actor = lcpLogisticaActor(lcpOrganization('GESTOR'));

    expect($actor->hasPermission('service_requests.read'))->toBeTrue()
        ->and($actor->hasPermission('branches.read'))->toBeTrue()
        ->and($actor->hasPermission('geography.read'))->toBeTrue();

    foreach (['branches.create', 'branches.update', 'branches.activate', 'branches.deactivate', 'service_requests.create', 'service_requests.update', 'service_requests.cancel', 'service_requests.evaluate', 'geography.manage'] as $code) {
        expect($actor->hasPermission($code))->toBeFalse();
    }
});
