<?php

use App\Models\Branch;
use App\Models\File;
use App\Models\GenerationFrequency;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteCategory;
use App\Models\WasteStream;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;

// Núcleo del Módulo Residuos (declaración + clasificación). Acceso DUAL,
// mismo patrón exacto que Sedes/Vehículos/Tratamientos por Sede -- ver
// Waste::isAccessibleBy()/WastePolicy. SIN restricción de business_role
// (confirmado por el usuario: "cualquier rol de negocio puede registrar
// residuos").

function wasteActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    if ($codes !== []) {
        $role = Role::factory()->create();

        foreach ($codes as $code) {
            $permission = Permission::query()->firstOrCreate(['code' => $code], [
                'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
                'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
            ]);
            RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
        }

        UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);
    }

    return $actor;
}

function wastePlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return wasteActor($codes, $platform->id);
}

const WASTE_ALL_PERMISSIONS = ['wastes.read', 'wastes.create', 'wastes.update', 'wastes.activate', 'wastes.deactivate'];
const WASTE_WORKFLOW_PERMISSIONS = ['wastes.submit', 'wastes.review', 'wastes.classify', 'wastes.reject'];

// Defaults de aplicación de WasteController::store() (OPERATIONAL/KG/ACTIVE)
// -- necesarios en CUALQUIER test que llame a store() sin enviar
// waste_type_id/measurement_unit_id/operational_status_id explícitos.
// item 17/D-WF-02: RespelStatusSeeder (+ dependencias) necesario en CUALQUIER
// test que cree una WasteTreatmentApproval -- `technical_status`/
// `commercial_status` ya no son VARCHAR libres, resuelven su FK real
// (`technical_status_id`/`commercial_status_id`) contra este catálogo.
beforeEach(function () {
    \App\Models\WasteType::query()->firstOrCreate(['code' => 'OPERATIONAL'], ['name' => 'Operacional', 'is_system' => true, 'is_active' => true]);
    \App\Models\MeasurementUnit::query()->firstOrCreate(['code' => 'KG'], ['name' => 'Kilogramo', 'is_system' => true, 'is_active' => true]);
    \App\Models\WasteOperationalStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

// ---- Aislamiento tenant vs. platform staff ----

test('todos los endpoints devuelven 403 sin el permiso wastes.* correspondiente', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $actor = wasteActor([], $organization->id);

    $this->actingAs($actor)->getJson('/api/admin/wastes')->assertForbidden();
    $this->actingAs($actor)->postJson('/api/admin/wastes', [])->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/classify")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])->assertForbidden();
});

test('un admin de tenant con permiso NO puede ver/editar residuos de OTRA organización', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $foreignWaste = Waste::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = wasteActor(WASTE_ALL_PERMISSIONS, $ownOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$foreignWaste->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$foreignWaste->id}", ['name' => 'Hackeado'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$foreignWaste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$foreignWaste->id}/deactivate")->assertForbidden();
});

test('platform staff SÍ puede ver/editar residuos de CUALQUIER organización', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wastePlatformStaffActor(WASTE_ALL_PERMISSIONS);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['name' => 'Modificado'])->assertOk();
});

test('index acota el listado a la organización del actor cuando NO es platform staff, e ignora organization_id del query', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();

    $ownWaste = Waste::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignWaste = Waste::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.read'], $ownOrganization->id);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/wastes?organization_id={$otherOrganization->id}")
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($ownWaste->id)->not->toContain($foreignWaste->id);
});

// Gap de contrato encontrado por el agente de frontend (wizard de
// Solicitudes de Servicio, Paso 2): Waste::scopeWithViableTreatment() ya
// existía en el modelo, pero index() nunca lo exponía como filtro --
// obligaba a un workaround N+1 en el cliente. `with_viable_treatment=1`
// aplica el scope (ambos ejes de AL MENOS una aprobación activa en
// APPROVED); sin el filtro, el comportamiento es el mismo de siempre.
test('index filtra por with_viable_treatment cuando se pide, sin alterar el aislamiento de organización', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.read'], $organization->id);

    $wasteWithViableTreatment = Waste::factory()->create(['organization_id' => $organization->id]);
    WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $organization->id,
        'waste_id' => $wasteWithViableTreatment->id,
    ]);

    $wasteWithoutViableTreatment = Waste::factory()->create(['organization_id' => $organization->id]);
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $organization->id,
        'waste_id' => $wasteWithoutViableTreatment->id,
        'technical_status' => 'PENDING',
        'commercial_status' => 'DRAFT',
    ]);

    $withoutFilter = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    $idsWithoutFilter = collect($withoutFilter->json('data'))->pluck('id');
    expect($idsWithoutFilter)->toContain($wasteWithViableTreatment->id)->toContain($wasteWithoutViableTreatment->id);

    $withFilter = $this->actingAs($actor)->getJson('/api/admin/wastes?with_viable_treatment=1')->assertOk();
    $idsWithFilter = collect($withFilter->json('data'))->pluck('id');
    expect($idsWithFilter)->toContain($wasteWithViableTreatment->id)->not->toContain($wasteWithoutViableTreatment->id);
});

// ---- store(): defaults + anti-role-smuggling ----

test('store crea un residuo con los defaults correctos (waste_type OPERATIONAL, measurement_unit KG, operational_status ACTIVE, status BR)', function () {
    $this->seed(\Database\Seeders\WasteTypeSeeder::class);
    $this->seed(\Database\Seeders\MeasurementUnitSeeder::class);
    $this->seed(\Database\Seeders\WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo de Prueba',
    ])->assertCreated();

    $waste = Waste::query()->where('name', 'Residuo de Prueba')->firstOrFail();

    expect($waste->organization_id)->toBe($organization->id)
        ->and($waste->wasteType->code)->toBe('OPERATIONAL')
        ->and($waste->measurementUnit->code)->toBe('KG')
        ->and($waste->operationalStatus->code)->toBe('ACTIVE')
        ->and($waste->status)->toBe('BR')
        ->and($waste->is_active)->toBeTrue()
        ->and($waste->waste_danger)->toBeNull();

    expect(SecurityLog::query()->where('event_type', 'WASTE_CREATED')->exists())->toBeTrue();
});

test('store fuerza organization_id del actor para un admin de tenant, ignorando el payload (rechaza role-smuggling)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $ownOrganization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'organization_id' => $otherOrganization->id,
        'name' => 'Residuo Smuggled',
    ])->assertCreated();

    $response->assertJsonPath('waste.organization_id', $ownOrganization->id);
});

test('store con platform staff exige organization_id explícito (422 si falta)', function () {
    $actor = wastePlatformStaffActor(['wastes.create']);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo Sin Organización',
    ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

test('store ignora waste_danger/status enviados por el cliente', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo Blindado',
        'waste_danger' => 'TOXICO',
        'status' => 'CLS',
    ])->assertCreated();

    $response->assertJsonPath('waste.waste_danger', null)
        ->assertJsonPath('waste.status', 'BR');
});

test('branch_id que no pertenece a la organización es rechazado', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo Con Sede Ajena',
        'branch_id' => $foreignBranch->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_id');
});

// ---- update(): organization_id no editable ----

test('update ignora cambios a organization_id (no editable tras creación)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'organization_id' => $otherOrganization->id,
        'name' => 'Nombre Actualizado',
    ])->assertOk()->assertJsonPath('waste.name', 'Nombre Actualizado');

    expect($waste->fresh()->organization_id)->toBe($organization->id);
});

// ---- activate()/deactivate(): permiso específico ----

test('activate/deactivate exigen el permiso específico -- wastes.update en exclusiva NO basta', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertForbidden();
});

test('activate/deactivate togglean is_active', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'is_active' => true]);

    $actor = wasteActor(['wastes.update', 'wastes.activate', 'wastes.deactivate'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertOk()
        ->assertJsonPath('waste.is_active', false);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/activate")->assertOk()
        ->assertJsonPath('waste.is_active', true);
});

// ---- Workflow: submit()/startReview()/classify()/reject() ----

// Ficha de seguridad (SDS) vigente del residuo (FileController: categoría SDS,
// máx. 1 activa por residuo).
function wasteAttachSds(Waste $waste, bool $isActive = true): void
{
    File::factory()->create([
        'entity_type' => 'WASTE',
        'entity_id' => $waste->id,
        'file_category' => 'SDS',
        'file_extension' => 'pdf',
        'mime_type' => 'application/pdf',
        'is_active' => $isActive,
    ]);
}

test('submit rechaza sin al menos una corriente Y/A o código UN asignado', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 10,
        'generation_date' => now()->toDateString(),
    ]);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_stream_ids');

    expect($waste->fresh()->status)->toBe('BR');
});

test('submit rechaza si faltan campos requeridos del wizard', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => null,
    ]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quantity']);
});

test('submit transiciona BR->DEC cuando el residuo está completo', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 100,
        'generation_date' => now()->toDateString(),
    ]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);
    wasteAttachSds($waste); // corriente Y/A = peligroso: exige SDS al declarar

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()
        ->assertJsonPath('waste.status', 'DEC');

    expect(SecurityLog::query()->where('event_type', 'WASTE_SUBMITTED')->exists())->toBeTrue();
});

test('submit acepta un código UN como clasificación alternativa (sin corriente Y/A)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'quantity' => 100,
        'generation_date' => now()->toDateString(),
    ]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")->assertOk();
});

// Ficha de seguridad obligatoria para declarar un residuo PELIGROSO (decisión
// del usuario, 2026-11-03): peligroso = al menos una corriente Y/A o una
// característica de peligrosidad. Revierte en parte la decisión del
// 2026-08-13 (la SDS solo como exigencia del tratamiento): el Gestor puede
// seguir pidiéndola al evaluar (`waste_treatment_approvals.requires_sds`).
test('submit rechaza un residuo con corriente Y/A sin ficha de seguridad', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create(['tipo' => 'A'])->id,
    ]);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['sds' => 'La ficha de seguridad (SDS) es obligatoria para declarar un residuo peligroso (con corriente Y/A o característica de peligrosidad).']);

    expect($waste->fresh()->status)->toBe('BR');
});

test('submit rechaza un residuo con característica de peligrosidad sin ficha de seguridad, aunque solo tenga código UN', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);

    $this->actingAs(wasteActor(['wastes.submit'], $organization->id))->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()->assertJsonValidationErrors('sds');
});

test('submit acepta un residuo peligroso con su ficha de seguridad vigente, y no cuenta una ficha reemplazada', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'quantity' => 100]);
    $waste->wasteUnCodes()->create(['un_code_id' => UnCode::factory()->create()->id]);
    $waste->hazardCharacteristics()->attach(HazardCharacteristic::factory()->create()->id);
    wasteAttachSds($waste, isActive: false);
    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()->assertJsonValidationErrors('sds');

    wasteAttachSds($waste);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()->assertJsonPath('waste.status', 'DEC');
});

test('submit rechaza si el residuo NO está en Borrador', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'DEC']);

    $actor = wasteActor(['wastes.submit'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

// ---- business_role: SIN restricción -- cualquier rol de negocio declara y clasifica ----

test('una organización SUBGESTOR (transporta pero no trata residuos) declara y clasifica un residuo igual que cualquier otra', function () {
    $this->seed(\Database\Seeders\WasteTypeSeeder::class);
    $this->seed(\Database\Seeders\MeasurementUnitSeeder::class);
    $this->seed(\Database\Seeders\WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $subgestor = \App\Models\BusinessRole::factory()->create(['can_transport_waste' => true, 'can_treat_waste' => false]);
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $subgestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo declarado por Subgestor',
        'quantity' => 50,
        'generation_date' => now()->toDateString(),
        'waste_category_id' => WasteCategory::factory()->create()->id,
        'generation_frequency_id' => \App\Models\GenerationFrequency::factory()->create()->id,
    ])->assertCreated();

    $waste = Waste::query()->findOrFail($response->json('waste.id'));
    expect($waste->organization_id)->toBe($organization->id)->and($waste->status)->toBe('BR');

    $waste->wasteStreamAssignments()->create([
        'tenant_organization_id' => $waste->tenant_organization_id,
        'organization_id' => $waste->organization_id,
        'waste_stream_id' => WasteStream::factory()->create()->id,
    ]);
    wasteAttachSds($waste); // corriente Y/A = peligroso: exige SDS al declarar

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/submit")
        ->assertOk()->assertJsonPath('waste.status', 'DEC');
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")
        ->assertOk()->assertJsonPath('waste.status', 'REV');
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/classify")
        ->assertOk()->assertJsonPath('waste.status', 'CLS');
});

test('una organización COMERCIALIZADOR (sin ningún flag de capacidad) también puede declarar un residuo', function () {
    $this->seed(\Database\Seeders\WasteTypeSeeder::class);
    $this->seed(\Database\Seeders\MeasurementUnitSeeder::class);
    $this->seed(\Database\Seeders\WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $comercializador = \App\Models\BusinessRole::factory()->create([
        'can_generate_waste' => false, 'can_transport_waste' => false,
        'can_treat_waste' => false, 'can_approve_treatments' => false, 'can_issue_manifests' => false,
    ]);
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $comercializador->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo declarado por Comercializador',
    ])->assertCreated()->assertJsonPath('waste.organization_id', $organization->id);
});

// ---- Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders reales, 2026-08-09) ----

function wasteSubgestorRelationship(int $generatorOrganizationId, int $subgestorOrganizationId): void
{
    $subgestorBusinessRole = \App\Models\BusinessRole::factory()->create(['can_transport_waste' => true]);
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $subgestorOrganizationId,
        'business_role_id' => $subgestorBusinessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    \App\Models\GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganizationId,
        'subgestor_organization_id' => $subgestorOrganizationId,
        'authorized_at' => now(),
        'is_active' => true,
    ]);
}

test('un Subgestor con relación ACTIVA puede VER (show) el residuo de su Generador cliente', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    // 'status' => 'DEC': la visibilidad cruzada arranca en "Declarado", no
    // mientras el residuo sigue en Borrador (corrección 2026-08-12, ver
    // `Waste::isForwardableBySubgestor()`).
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
});

test('un Subgestor SIN relación activa NO puede ver el residuo de un Generador ajeno', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    // Sin wasteSubgestorRelationship() -- ninguna relación registrada.

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();
});

test('un Subgestor CON relación activa NO puede ver un residuo que sigue en Borrador (BR) -- la visibilidad cruzada arranca en Declarado', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'BR']);
    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('id'))->not->toContain($waste->id);
});

test('un Subgestor con relación activa NO puede editar/clasificar/rechazar el residuo de su Generador cliente -- solo VER', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $subgestorOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['name' => 'Editado por Subgestor'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])->assertForbidden();
});

test('index() de un Subgestor incluye los residuos de sus Generadores clientes, además de los suyos propios', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del Generador cliente', 'status' => 'DEC']);
    Waste::factory()->create(['organization_id' => $subgestorOrganization->id, 'name' => 'Residuo propio del Subgestor']);

    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $otherOrganization->id, 'name' => 'Residuo ajeno sin relación']);

    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Residuo del Generador cliente')
        ->toContain('Residuo propio del Subgestor')
        ->not->toContain('Residuo ajeno sin relación');
});

test('index() NO incluye residuos de un Generador cuya relación con el Subgestor fue REVOCADA', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);
    \App\Models\GeneratorSubgestorRelationship::query()
        ->where('generator_organization_id', $generatorOrganization->id)
        ->update(['is_active' => false]);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del ex-cliente']);

    $actor = wasteActor(['wastes.read'], $subgestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('name'))->not->toContain('Residuo del ex-cliente');
});

// Corrección del modelo de negocio, 2026-08-12: mismo bloque de arriba,
// espejado para Gestor (relación directa `generator_gestor_relationships`,
// SIN Subgestor de por medio) -- la declaración debe ser visible de
// inmediato, sin que nadie solicite evaluación primero.

function wasteGestorRelationship(int $generatorOrganizationId, int $gestorOrganizationId): void
{
    $gestorBusinessRole = \App\Models\BusinessRole::factory()->create(['can_treat_waste' => true]);
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $gestorOrganizationId,
        'business_role_id' => $gestorBusinessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    \App\Models\GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganizationId,
        'gestor_organization_id' => $gestorOrganizationId,
        'authorized_at' => now(),
        'is_active' => true,
    ]);
}

test('un Gestor con relación ACTIVA puede VER (show) el residuo de su Generador cliente, SIN que nadie haya solicitado evaluación', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    // 'status' => 'DEC': la visibilidad cruzada arranca en "Declarado", no
    // mientras el residuo sigue en Borrador (corrección 2026-08-12, ver
    // `Waste::isForwardableByGestor()`).
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();
});

test('un Gestor SIN relación activa NO puede ver el residuo de un Generador ajeno', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    // Sin wasteGestorRelationship() -- ninguna relación registrada.

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();
});

test('un Gestor CON relación activa NO puede ver un residuo que sigue en Borrador (BR) -- la visibilidad cruzada arranca en Declarado', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'BR']);
    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertForbidden();

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('id'))->not->toContain($waste->id);
});

test('un Gestor con relación activa NO puede editar/clasificar/rechazar el residuo de su Generador cliente -- solo VER/ofrecer tratamiento', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $actor = wasteActor([...WASTE_ALL_PERMISSIONS, ...WASTE_WORKFLOW_PERMISSIONS], $gestorOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['name' => 'Editado por Gestor'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])->assertForbidden();
});

test('index() de un Gestor incluye los residuos de sus Generadores clientes, además de los suyos propios', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del Generador cliente (Gestor)', 'status' => 'DEC']);
    Waste::factory()->create(['organization_id' => $gestorOrganization->id, 'name' => 'Residuo propio del Gestor']);

    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $otherOrganization->id, 'name' => 'Residuo ajeno sin relación (Gestor)']);

    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Residuo del Generador cliente (Gestor)')
        ->toContain('Residuo propio del Gestor')
        ->not->toContain('Residuo ajeno sin relación (Gestor)');
});

test('index() NO incluye residuos de un Generador cuya relación con el Gestor fue REVOCADA', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);
    \App\Models\GeneratorGestorRelationship::query()
        ->where('generator_organization_id', $generatorOrganization->id)
        ->update(['is_active' => false]);

    Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'name' => 'Residuo del ex-cliente (Gestor)']);

    $actor = wasteActor(['wastes.read'], $gestorOrganization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(collect($response->json('data'))->pluck('name'))->not->toContain('Residuo del ex-cliente (Gestor)');
});

test('index() con pending_evaluation=1 excluye residuos que YA tienen un tratamiento viable', function () {
    $organization = Organization::factory()->create();
    $wasteWithTreatment = Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Residuo con tratamiento viable']);
    Waste::factory()->create(['organization_id' => $organization->id, 'name' => 'Residuo pendiente']);

    \App\Models\WasteTreatmentApproval::factory()->create([
        'waste_id' => $wasteWithTreatment->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'APPROVED',
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=1')->assertOk();
    $names = collect($response->json('data'))->pluck('name');

    expect($names)->toContain('Residuo pendiente')->not->toContain('Residuo con tratamiento viable');
});

// Reporte del usuario (2026-08-13): "marco el check de pendientes de
// evaluación y no aparece ningún residuo; al avanzar a la segunda página sí
// aparecen". Sintoma de un filtro aplicado DESPUÉS de paginar (solo sobre la
// página en curso). El filtro debe aplicarse sobre el conjunto COMPLETO
// ANTES de paginar -- se cubre con más residuos que los que caben en una
// página, y con el mismo valor `true` que manda el cliente (no `1`).
test('pending_evaluation filtra sobre TODO el listado antes de paginar, no solo sobre la página en curso', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.read'], $organization->id);

    // 3 residuos YA evaluados, creados de ÚLTIMO para que caigan al principio
    // del orden por defecto (created_at desc) -- es decir, en la página 1.
    // Si el filtro se aplicara después de paginar, la página 1 saldría vacía.
    $pendingIds = collect(range(1, 17))
        ->map(fn ($i) => Waste::factory()->create([
            'organization_id' => $organization->id,
            'name' => "Pendiente {$i}",
            'created_at' => now()->subDays(20 - $i),
        ])->id);

    $evaluatedIds = collect(range(1, 3))->map(function ($i) use ($organization) {
        $waste = Waste::factory()->create([
            'organization_id' => $organization->id,
            'name' => "Ya evaluado {$i}",
            'created_at' => now(),
        ]);
        WasteTreatmentApproval::factory()->viable()->create([
            'organization_id' => $organization->id,
            'waste_id' => $waste->id,
        ]);

        return $waste->id;
    });

    $page1 = $this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=true&per_page=15&page=1')->assertOk();

    expect($page1->json('total'))->toBe(17)
        ->and($page1->json('last_page'))->toBe(2)
        ->and($page1->json('data'))->toHaveCount(15);

    $page2 = $this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=true&per_page=15&page=2')->assertOk();
    expect($page2->json('data'))->toHaveCount(2);

    // Ningún residuo ya evaluado aparece en NINGUNA página, y entre ambas
    // páginas se devuelven exactamente los 17 pendientes.
    $returnedIds = collect($page1->json('data'))->pluck('id')
        ->merge(collect($page2->json('data'))->pluck('id'));

    expect($returnedIds->sort()->values()->all())->toBe($pendingIds->sort()->values()->all())
        ->and($returnedIds->intersect($evaluatedIds))->toBeEmpty();
});

test('show expone treatment_approval_mode: owner para el dueño, forward para el Subgestor, offer para el Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);

    $owner = wasteActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generatorOrganization->id);
    $subgestor = wasteActor(['wastes.read', 'treatment_approvals.create'], $subgestorOrganization->id);
    $gestor = wasteActor(['wastes.read', 'treatment_approvals.create'], $gestorOrganization->id);

    $this->actingAs($owner)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', 'owner');
    $this->actingAs($subgestor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', 'forward');
    $this->actingAs($gestor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.treatment_approval_mode', 'offer');
});

// Un residuo retirado de circulacion no debe volver a ofrecerse a un Gestor.
// Un Aprobado si puede reenviarse: una evaluacion adicional no lo hace
// retroceder.
test('un residuo Suspendido ya no es reenviable, pero uno Aprobado si', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $subgestor = wasteActor(['wastes.read', 'treatment_approvals.create'], $subgestorOrganization->id);

    $approved = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);
    $suspended = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_SUSPENDED,
    ]);

    expect($approved->isForwardableBySubgestor($subgestor))->toBeTrue()
        ->and($suspended->isForwardableBySubgestor($subgestor))->toBeFalse();
});

test('startReview transiciona DEC->REV', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'DEC']);

    $actor = wasteActor(['wastes.review'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")
        ->assertOk()
        ->assertJsonPath('waste.status', 'REV');

    expect(SecurityLog::query()->where('event_type', 'WASTE_REVIEW_STARTED')->exists())->toBeTrue();
});

test('startReview rechaza si el residuo no está Declarado', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'BR']);

    $actor = wasteActor(['wastes.review'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

test('classify transiciona REV->CLS y fija last_classification_review_at', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'REV']);

    $actor = wasteActor(['wastes.classify'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/classify")
        ->assertOk()
        ->assertJsonPath('waste.status', 'CLS');

    expect($waste->fresh()->last_classification_review_at)->not->toBeNull();
    expect(SecurityLog::query()->where('event_type', 'WASTE_CLASSIFIED')->exists())->toBeTrue();
});

test('reject revierte DEC o REV a BR y guarda la razón en security_logs', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'REV']);

    $actor = wasteActor(['wastes.reject'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", [
        'reason' => 'Documentación incompleta',
    ])->assertOk()->assertJsonPath('waste.status', 'BR');

    $log = SecurityLog::query()->where('event_type', 'WASTE_REJECTED')->latest('id')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['reason'])->toBe('Documentación incompleta');
});

test('reject exige el motivo (reason)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => 'DEC']);

    $actor = wasteActor(['wastes.reject'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reject", [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');
});

test('workflow: submit/startReview/classify/reject NO requieren wastes.update, solo su propio permiso', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => 'DEC',
        'quantity' => 10,
        'generation_date' => now()->toDateString(),
    ]);

    $actor = wasteActor(['wastes.review'], $organization->id);

    // Sin wastes.update, SÍ puede iniciar revisión con solo wastes.review.
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/start-review")->assertOk();
});

// ---- Características especiales: las marca el Gestor, no el Generador ----
// Corrección del modelo de negocio (confirmada por el usuario, 2026-08-13):
// SDS, caracterización química, transporte especial y EPP son exigencias del
// TRATAMIENTO que asigna el Gestor al evaluar, no propiedades que declare el
// Generador. El endpoint de declaración dejó de aceptarlas.

test('store ignora las características especiales enviadas por el Generador', function () {
    $this->seed(\Database\Seeders\WasteTypeSeeder::class);
    $this->seed(\Database\Seeders\MeasurementUnitSeeder::class);
    $this->seed(\Database\Seeders\WasteOperationalStatusSeeder::class);

    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', [
        'name' => 'Residuo con especiales coladas',
        'requires_sds' => true,
        'requires_characterization' => true,
        'requires_special_transport' => true,
        'requires_special_ppe' => true,
    ])->assertCreated();

    $waste = Waste::query()->where('name', 'Residuo con especiales coladas')->firstOrFail();

    expect($waste->requires_sds)->toBeFalse()
        ->and($waste->requires_characterization)->toBeFalse()
        ->and($waste->requires_special_transport)->toBeFalse()
        ->and($waste->requires_special_ppe)->toBeFalse();
});

test('update tampoco permite al Generador cambiar las características especiales', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'requires_special_ppe' => false,
        'requires_special_transport' => false,
    ]);
    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => $waste->name,
        'requires_special_ppe' => true,
        'requires_special_transport' => true,
    ])->assertOk();

    expect($waste->fresh()->requires_special_ppe)->toBeFalse()
        ->and($waste->fresh()->requires_special_transport)->toBeFalse();
});

// ---- Clasificación N:M: syncWasteStreams/syncUnCodes/syncHazardCharacteristics ----

test('syncWasteStreams reemplaza la pivote completa', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $streamA = WasteStream::factory()->create();
    $streamB = WasteStream::factory()->create();

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", [
        'waste_stream_ids' => [$streamA->id, $streamB->id],
    ])->assertOk();

    expect($waste->wasteStreams()->count())->toBe(2);
});

test('syncUnCodes reemplaza la pivote completa', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $unCode = UnCode::factory()->create();

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/un-codes", [
        'un_code_ids' => [$unCode->id],
    ])->assertOk();

    expect($waste->wasteUnCodes()->count())->toBe(1);
});

test('syncHazardCharacteristics reemplaza la pivote Y recalcula waste_danger (mayor risk_level)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $low = HazardCharacteristic::factory()->create(['code' => 'IRRITANTE', 'risk_level' => 1]);
    $high = HazardCharacteristic::factory()->create(['code' => 'TOXICO', 'risk_level' => 7]);

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", [
        'hazard_characteristic_ids' => [$low->id, $high->id],
    ])->assertOk()->assertJsonPath('waste.waste_danger', 'TOXICO');

    expect($waste->fresh()->waste_danger)->toBe('TOXICO');
});

test('syncHazardCharacteristics con arreglo vacío deja waste_danger en NULL', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $characteristic = HazardCharacteristic::factory()->create(['risk_level' => 5]);
    $waste->hazardCharacteristics()->sync([$characteristic->id]);
    $waste->recalculateWasteDanger();
    expect($waste->fresh()->waste_danger)->not->toBeNull();

    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", [
        'hazard_characteristic_ids' => [],
    ])->assertOk()->assertJsonPath('waste.waste_danger', null);
});

// Pedido explícito del usuario: la peligrosidad debe leerse siempre con la
// palabra completa en la UI, no con el `code` corto cacheado en
// `waste_danger` -- ver Waste::wasteDangerCharacteristic().
test('index/show/syncHazardCharacteristics exponen waste_danger_characteristic.name (no solo el code corto)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $characteristic = HazardCharacteristic::factory()->create(['code' => 'TOX', 'name' => 'TOXICO', 'risk_level' => 7]);

    $actor = wasteActor(['wastes.update', 'wastes.read'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/hazard-characteristics", [
        'hazard_characteristic_ids' => [$characteristic->id],
    ])->assertOk()
        ->assertJsonPath('waste.waste_danger', 'TOX')
        ->assertJsonPath('waste.waste_danger_characteristic.name', 'TOXICO');

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.waste_danger_characteristic.name', 'TOXICO');

    $this->actingAs($actor)->getJson('/api/admin/wastes')
        ->assertOk()
        ->assertJsonPath('data.0.waste_danger_characteristic.name', 'TOXICO');
});

// ---- Hallazgo Baja (especialista-seguridad): cobertura de IDOR cross-tenant en syncWasteStreams/syncUnCodes ----
// La lógica de assertWasteStreamsAccessibleBy()/assertUnCodesAccessibleBy() ya existe y es
// correcta (replicada del fix aplicado en BranchTreatmentController) -- estos tests solo agregan
// la cobertura que faltaba. Mismo patrón exacto que BranchTreatmentControllerTest.

test('syncWasteStreams rechaza un waste_stream_id privado de OTRO tenant (IDOR)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignWasteStream = WasteStream::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.update'], $ownOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", [
        'waste_stream_ids' => [$foreignWasteStream->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('waste_stream_ids');

    expect($waste->wasteStreams()->count())->toBe(0);
});

test('syncUnCodes rechaza un un_code_id privado de OTRO tenant (IDOR)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignUnCode = UnCode::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $actor = wasteActor(['wastes.update'], $ownOrganization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/un-codes", [
        'un_code_ids' => [$foreignUnCode->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('un_code_ids');

    expect($waste->wasteUnCodes()->count())->toBe(0);
});

// ---- show(): eager-load de relaciones ----

test('show carga las relaciones esperadas', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")->assertOk();

    $response->assertJsonStructure([
        'waste' => [
            'id', 'organization', 'waste_type', 'measurement_unit', 'operational_status',
        ],
    ]);
});

// Gap de contrato de API (frontend Residuos): show() debe exponer
// has_viable_treatment (Waste::hasViableTreatment() ya existía como método
// del modelo, pero nunca se serializaba en la respuesta JSON).
test('show incluye has_viable_treatment: true solo cuando existe una aprobación con AMBOS ejes APPROVED', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.has_viable_treatment', false);

    WasteTreatmentApproval::factory()->viable()->create(['waste_id' => $waste->id]);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.has_viable_treatment', true);
});

// ---- activity() ----

// Reporte del usuario (2026-08-14): como Gestor evaluando un residuo, la
// pestaña Actividad devolvía "No tiene acceso a este residuo". `activity()`
// usaba `isAccessibleBy()` (dueño o platform staff) mientras `show()` usa
// `WastePolicy::view()`, que sí contempla al Gestor/Subgestor vinculado.
// Incoherente: si puede ver el residuo, puede ver su trazabilidad.

test('activity: un Gestor con relación ACTIVA hacia el Generador puede ver la trazabilidad', function () {
    $generatorOrganization = Organization::factory()->create();
    $gestorOrganization = Organization::factory()->create();
    wasteGestorRelationship($generatorOrganization->id, $gestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'CLS']);
    $actor = wasteActor(['audit.read'], $gestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();
});

test('activity: un Subgestor con relación ACTIVA también puede verla', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    wasteSubgestorRelationship($generatorOrganization->id, $subgestorOrganization->id);

    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'CLS']);
    $actor = wasteActor(['audit.read'], $subgestorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();
});

test('activity: sigue DENEGANDO a un actor sin relación con el Generador', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'CLS']);

    $actor = wasteActor(['audit.read'], Organization::factory()->create()->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertForbidden();
});

// Segunda mitad del mismo reporte: la evaluación ya resuelta (con tratamiento
// asignado) no dejaba rastro en la Actividad del residuo. Faltaban DOS cosas:
// los eventos no estaban en WASTE_EVENTS, y no llevaban `waste_id` en su
// metadata, así que tampoco habrían cruzado el filtro.
test('activity incluye los eventos de EVALUACIÓN del residuo, no solo los de declaración', function () {
    // El motor de Workflow gobierna las transiciones de la evaluación y
    // autoriza por ROL (`workflow_transition_roles`), no por permiso -- de ahí
    // el seed y el rol ADMINISTRADOR, misma equivalencia que documenta
    // `treatmentApprovalActor()` en WasteTreatmentApprovalControllerTest.
    $this->seed(\Database\Seeders\RoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(\Database\Seeders\WorkflowSeeder::class);

    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $organization->id,
        'waste_id' => $waste->id,
    ]);

    $actor = wasteActor(['audit.read', 'treatment_approvals.evaluate', 'treatment_approvals.update'], $organization->id);
    UserRole::query()->create([
        'user_id' => $actor->id,
        'role_id' => Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail()->id,
        'is_active' => true,
    ]);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();

    expect(collect($response->json('data'))->pluck('event_type'))
        ->toContain('WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED');
});

test('activity exige AMBOS: audit.read Y accesibilidad del residuo', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);

    $noAuditRead = wasteActor(['wastes.update', 'wastes.activate', 'wastes.deactivate'], $organization->id);
    $this->actingAs($noAuditRead)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertForbidden();

    $actor = wasteActor(['wastes.update', 'wastes.activate', 'wastes.deactivate', 'audit.read'], $organization->id);
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk();
    $events = collect($response->json('data'))->pluck('event_type');
    expect($events)->toContain('WASTE_DEACTIVATED');
});

// ---- Fase 1: suspender / reactivar (APR <-> SUS), exclusivo de EcoLink ----
//
// Un residuo Aprobado ya arrastra solicitudes, programaciones y certificados:
// no retrocede a Borrador ni lo edita libremente su dueño. Retirarlo de
// circulación conservando la trazabilidad es SUS, y solo lo hace EcoLink.

test('el staff de EcoLink suspende un residuo Aprobado y luego lo reactiva', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $actor = wastePlatformStaffActor(['wastes.suspend']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Licencia ambiental del Gestor vencida.',
    ])->assertOk()->assertJsonPath('waste.status', Waste::STATUS_SUSPENDED);

    // El motivo queda en la trazabilidad, no solo en la respuesta.
    $log = SecurityLog::query()->where('event_type', 'WASTE_SUSPENDED')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['waste_id'] ?? null)->toBe($waste->id)
        ->and($log->metadata['reason'] ?? null)->toContain('Licencia');

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/reactivate")
        ->assertOk()->assertJsonPath('waste.status', Waste::STATUS_APPROVED);
});

test('suspender exige un motivo', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $actor = wastePlatformStaffActor(['wastes.suspend']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend")
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('una organización cliente NO puede suspender, aunque tenga el permiso', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);

    // Doble barrera: el permiso solo no alcanza, hace falta ser staff de la
    // plataforma. Ni siquiera sobre un residuo propio.
    $actor = wasteActor(['wastes.suspend'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Ya no lo generamos.',
    ])->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('el staff de EcoLink sin el permiso wastes.suspend tampoco puede suspender', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    $actor = wastePlatformStaffActor(['wastes.read']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Motivo cualquiera.',
    ])->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('solo se suspende desde Aprobado: un residuo Clasificado no es suspendible', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_CLASSIFIED]);
    $actor = wastePlatformStaffActor(['wastes.suspend']);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/suspend", [
        'reason' => 'Motivo cualquiera.',
    ])->assertUnprocessable()->assertJsonValidationErrors('status');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

// ---- Fase 3: blindaje posterior a la aprobación (2026-08-15) ----
//
// Un residuo APROBADO o SUSPENDIDO ya arrastra solicitudes, programaciones y
// certificados: editarlo dejaría esos documentos describiendo algo distinto.
// El camino previsto es crear un residuo NUEVO; las correcciones puntuales las
// ejecuta EcoLink por soporte.

test('el dueño NO puede editar un residuo Aprobado', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
        'name' => 'Nombre original',
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre cambiado',
    ])->assertForbidden();

    expect($waste->fresh()->name)->toBe('Nombre original');
});

test('tampoco un residuo Suspendido', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_SUSPENDED,
        'name' => 'Nombre original',
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre cambiado',
    ])->assertForbidden();

    expect($waste->fresh()->name)->toBe('Nombre original');
});

// El camino de soporte: las correcciones puntuales las ejecuta EcoLink.
test('el staff de EcoLink SÍ puede corregir un residuo Aprobado', function () {
    $waste = Waste::factory()->create([
        'status' => Waste::STATUS_APPROVED,
        'name' => 'Nombre original',
    ]);

    $actor = wastePlatformStaffActor(['wastes.read', 'wastes.update']);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre corregido por soporte',
    ])->assertOk();

    expect($waste->fresh()->name)->toBe('Nombre corregido por soporte');
});

test('un residuo en Clasificado sigue siendo editable por su dueño', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_CLASSIFIED,
        'name' => 'Nombre original',
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", [
        'name' => 'Nombre cambiado',
    ])->assertOk();

    expect($waste->fresh()->name)->toBe('Nombre cambiado');
});

// Desactivar un residuo aprobado es "retirarlo de circulación" por otro
// nombre, y eso quedó reservado a EcoLink vía suspensión. El mismo gate
// `update` cubre `deactivate()`, así que la puerta es una sola.
test('el dueño NO puede desactivar un residuo Aprobado: eso es suspender, y es de EcoLink', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.deactivate', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/deactivate")->assertForbidden();

    expect($waste->fresh()->is_active)->toBeTrue();
});

test('tampoco puede cambiarle las corrientes asignadas', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);

    $actor = wasteActor(['wastes.read', 'wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}/waste-streams", [
        'waste_stream_ids' => [],
    ])->assertForbidden();
});

// Un residuo ya APROBADO no es trabajo pendiente. Antes se quedaba para
// siempre en la bandeja del Gestor como si nadie lo hubiera evaluado, porque
// el filtro solo miraba `withoutViableTreatment()` (decisión del usuario,
// 2026-08-18).
test('pendientes de evaluación excluye los residuos ya Aprobados o Suspendidos', function () {
    $organization = Organization::factory()->create();

    $pending = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);
    $approved = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_APPROVED,
    ]);
    $suspended = Waste::factory()->create([
        'organization_id' => $organization->id,
        'status' => Waste::STATUS_SUSPENDED,
    ]);

    $actor = wasteActor(['wastes.read'], $organization->id);

    $ids = collect($this->actingAs($actor)->getJson('/api/admin/wastes?pending_evaluation=1')
        ->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain($pending->id)
        ->and($ids)->not->toContain($approved->id)
        ->and($ids)->not->toContain($suspended->id);

    // Y siguen siendo consultables aparte, por estado -- no desaparecen.
    $approvedIds = collect($this->actingAs($actor)->getJson('/api/admin/wastes?status=APR')
        ->assertOk()->json('data'))->pluck('id');

    expect($approvedIds)->toContain($approved->id);
});

// Fichas de un clic del listado (pedido del usuario, 2026-11-03): un conteo
// por estado del flujo y otro de "Pendientes de evaluación", con la MISMA
// visibilidad que el listado y la MISMA regla que el filtro pending_evaluation.
test('index() cuenta los residuos por estado del flujo y los pendientes de evaluación', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();

    Waste::factory()->count(2)->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_DECLARED]);
    Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $evaluated = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_CLASSIFIED]);
    Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_APPROVED]);
    Waste::factory()->count(4)->create(['organization_id' => $otherOrganization->id, 'status' => Waste::STATUS_DECLARED]);

    \App\Models\WasteTreatmentApproval::factory()->create([
        'waste_id' => $evaluated->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'APPROVED',
        'is_active' => true,
    ]);

    $actor = wasteActor(['wastes.read'], $organization->id);
    $kpis = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk()->json('kpis');

    expect($kpis['total'])->toBe(5)
        ->and($kpis['by_status'])->toBe(['BR' => 0, 'DEC' => 2, 'REV' => 1, 'CLS' => 1, 'APR' => 1, 'SUS' => 0])
        // DEC x2 + REV: el CLS ya tiene tratamiento viable y el APR no es trabajo pendiente.
        ->and($kpis['pending_evaluation'])->toBe(3);
});

// RN-047 ("todo residuo deberá poseer un código interno único") -- el
// sistema PROPONE un consecutivo RES-0001 por organización y el usuario
// puede cambiarlo (decisión del usuario, 2026-11-03, opción 3).

test('store sin código asigna el consecutivo RES-0001 de la organización (RN-047)', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Primero'])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0001');
    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Segundo', 'code' => ''])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0002');
});

test('el consecutivo sigue al mayor RES-NNNN de la organización e ignora otros formatos y otras organizaciones (RN-047)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-0007']);
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'LOTE-9999']);
    Waste::factory()->create(['organization_id' => $otherOrganization->id, 'code' => 'RES-0050']);
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Siguiente'])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0008');
});

test('el consecutivo no reutiliza el número de un residuo eliminado (RN-047)', function () {
    $organization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-0003'])->delete();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Tras eliminado'])
        ->assertCreated()->assertJsonPath('waste.code', 'RES-0004');
});

test('store respeta el código que el usuario escribe en vez del propuesto (RN-047)', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/wastes', ['name' => 'Propio', 'code' => 'ACEITE-01'])
        ->assertCreated()->assertJsonPath('waste.code', 'ACEITE-01');
});

test('update no permite dejar el residuo sin código (RN-047)', function () {
    $organization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $organization->id]);
    $actor = wasteActor(['wastes.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['code' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    $this->actingAs($actor)->putJson("/api/admin/wastes/{$waste->id}", ['code' => 'NUEVO-1'])
        ->assertOk()->assertJsonPath('waste.code', 'NUEVO-1');
});

test('next-code propone el siguiente código de la organización del tenant, ignorando organization_id ajeno (RN-047)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    Waste::factory()->create(['organization_id' => $organization->id, 'code' => 'RES-0002']);
    $actor = wasteActor(['wastes.create'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/next-code?organization_id={$otherOrganization->id}")
        ->assertOk()->assertExactJson(['code' => 'RES-0003']);
});

test('next-code con platform staff exige organization_id (RN-047)', function () {
    $organization = Organization::factory()->create();
    $actor = wastePlatformStaffActor(['wastes.create']);

    $this->actingAs($actor)->getJson('/api/admin/wastes/next-code')
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');
    $this->actingAs($actor)->getJson("/api/admin/wastes/next-code?organization_id={$organization->id}")
        ->assertOk()->assertExactJson(['code' => 'RES-0001']);
});

test('next-code exige permiso de crear residuos', function () {
    $organization = Organization::factory()->create();
    $actor = wasteActor(['wastes.read'], $organization->id);

    $this->actingAs($actor)->getJson('/api/admin/wastes/next-code')->assertForbidden();
});
