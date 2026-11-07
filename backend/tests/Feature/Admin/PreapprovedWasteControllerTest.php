<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\File;
use App\Models\GeneratorGestorRelationship;
use App\Models\HazardCharacteristic;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteOperationalStatus;
use App\Models\WasteStream;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;

// "Residuos Preaprobados" -- residuos de referencia
// (waste_type_id=PREAPPROVED) propiedad de una organización GESTOR
// (can_treat_waste=true), con una WasteTreatmentApproval auto-aprobada
// (ambos ejes) desde su creación. Acceso DUAL, mismo criterio que el resto
// del proyecto -- ver Waste::isAccessibleBy()/PreapprovedWastePolicy
// (invocada explícitamente, NO vía Gate::authorize(), porque WastePolicy ya
// ocupa la ranura auto-descubierta de Waste).

function preapprovedWasteActor(array $codes = [], ?int $tenantOrganizationId = null): User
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

function preapprovedWastePlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return preapprovedWasteActor($codes, $platform->id);
}

/**
 * Organización con business_role GESTOR activo (can_treat_waste=true) --
 * requisito de negocio para poder declarar residuos preaprobados, mismo
 * helper conceptual que `organizationThatCanTreatWaste()` de
 * BranchTreatmentControllerTest (nombre distinto para evitar colisión de
 * función global entre archivos de test).
 */
function gestorOrganizationForPreapproved(): Organization
{
    $organization = Organization::factory()->create();
    $gestor = BusinessRole::factory()->create(['can_treat_waste' => true]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $gestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

function preapprovedWasteType(): WasteType
{
    return WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
}

/**
 * Crea un Waste PREAPPROVED "manual" (sin pasar por el controller) para los
 * tests de show()/update()/activate()/deactivate() -- misma organización
 * GESTOR que ya tiene branch_treatments.
 */
function makePreapprovedWaste(Organization $organization, ?WasteTreatmentApproval $approval = null): Waste
{
    $waste = Waste::factory()->create([
        'organization_id' => $organization->id,
        'waste_type_id' => preapprovedWasteType()->id,
        'status' => 'CLS',
    ]);

    if ($approval) {
        $approval->update(['waste_id' => $waste->id, 'organization_id' => $organization->id]);
    }

    return $waste->fresh();
}

const PREAPPROVED_WASTE_ALL_PERMISSIONS = ['preapproved_wastes.read', 'preapproved_wastes.manage'];

// item 17/D-WF-02: RespelStatusSeeder (+ dependencias) necesario para
// cualquier WasteTreatmentApproval creada en esta suite -- ver mismo
// comentario en WasteControllerTest.
beforeEach(function () {
    MeasurementUnit::query()->firstOrCreate(['code' => 'KG'], ['name' => 'Kilogramo', 'is_system' => true, 'is_active' => true]);
    WasteOperationalStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo', 'is_system' => true, 'is_active' => true]);
    preapprovedWasteType();
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

// ---- Aislamiento tenant vs. platform staff ----

test('todos los endpoints devuelven 403 sin el permiso preapproved_wastes.* correspondiente', function () {
    $organization = gestorOrganizationForPreapproved();
    $waste = makePreapprovedWaste($organization);
    $actor = preapprovedWasteActor([], $organization->id);

    $this->actingAs($actor)->getJson('/api/admin/preapproved-wastes')->assertForbidden();
    $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [])->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$waste->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/preapproved-wastes/{$waste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/preapproved-wastes/{$waste->id}/deactivate")->assertForbidden();
});

test('un admin de tenant con permiso NO puede ver/editar preaprobados de OTRA organización', function () {
    $ownOrganization = gestorOrganizationForPreapproved();
    $otherOrganization = gestorOrganizationForPreapproved();
    $foreignWaste = makePreapprovedWaste($otherOrganization);

    $actor = preapprovedWasteActor(PREAPPROVED_WASTE_ALL_PERMISSIONS, $ownOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$foreignWaste->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$foreignWaste->id}", ['name' => 'Hackeado'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/preapproved-wastes/{$foreignWaste->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/preapproved-wastes/{$foreignWaste->id}/deactivate")->assertForbidden();
});

test('platform staff SÍ puede ver/editar preaprobados de CUALQUIER organización (cross-tenant por diseño)', function () {
    $organization = gestorOrganizationForPreapproved();
    $waste = makePreapprovedWaste($organization);

    $actor = preapprovedWastePlatformStaffActor(PREAPPROVED_WASTE_ALL_PERMISSIONS);

    $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$waste->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", ['name' => 'Modificado'])->assertOk();
});

// ---- index(): acceso dual + capacidad can_treat_waste ----

test('index acota el listado a la organización del actor cuando NO es platform staff, e ignora organization_id del query', function () {
    $ownOrganization = gestorOrganizationForPreapproved();
    $otherOrganization = gestorOrganizationForPreapproved();

    $ownWaste = makePreapprovedWaste($ownOrganization);
    $foreignWaste = makePreapprovedWaste($otherOrganization);

    $actor = preapprovedWasteActor(['preapproved_wastes.read'], $ownOrganization->id);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/preapproved-wastes?organization_id={$otherOrganization->id}")
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($ownWaste->id)->not->toContain($foreignWaste->id);
});

test('index SOLO devuelve residuos de tipo PREAPPROVED, nunca residuos normales de la misma organización', function () {
    $organization = gestorOrganizationForPreapproved();
    $preapprovedWaste = makePreapprovedWaste($organization);
    $normalWaste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = preapprovedWasteActor(['preapproved_wastes.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/preapproved-wastes')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($preapprovedWaste->id)->not->toContain($normalWaste->id);
});

test('index para platform staff sin organization_id devuelve TODAS las organizaciones y eager-carga organization', function () {
    $organizationA = gestorOrganizationForPreapproved();
    $organizationB = gestorOrganizationForPreapproved();
    $wasteA = makePreapprovedWaste($organizationA);
    $wasteB = makePreapprovedWaste($organizationB);

    $actor = preapprovedWastePlatformStaffActor(['preapproved_wastes.read']);

    $response = $this->actingAs($actor)->getJson('/api/admin/preapproved-wastes')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($wasteA->id)->toContain($wasteB->id);
    expect($response->json('data.0.organization'))->not->toBeNull();
});

test('index devuelve lista VACÍA (no 403) cuando la organización del actor NO tiene capacidad can_treat_waste', function () {
    $organizationWithoutCapability = Organization::factory()->create();
    $actor = preapprovedWasteActor(['preapproved_wastes.read'], $organizationWithoutCapability->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/preapproved-wastes')->assertOk();

    expect($response->json('data'))->toBe([]);
});

// ---- store(): auto-aprobación + restricciones de negocio ----

test('store rechaza con 422 si la organización NO tiene business_role GESTOR (can_treat_waste)', function () {
    $organization = Organization::factory()->create(); // sin business_role GESTOR
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado de prueba',
        'waste_stream_ids' => [$wasteStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertUnprocessable();

    $response->assertJsonValidationErrors('organization_id');
});

test('store crea el residuo preaprobado Y su WasteTreatmentApproval auto-aprobada (ambos ejes) cuando la organización SÍ es GESTOR', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Aceites usados aptos para coprocesamiento',
        'waste_stream_ids' => [$wasteStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertCreated();

    $response->assertJsonPath('waste.organization_id', $organization->id)
        ->assertJsonPath('waste.status', 'CLS')
        ->assertJsonPath('waste.is_active', true);

    $waste = Waste::findOrFail($response->json('waste.id'));
    expect($waste->waste_type_id)->toBe(preapprovedWasteType()->id);

    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->firstOrFail();
    // El eje COMERCIAL ya NO se auto-aprueba (Fase 3, 2026-08-15): se resuelve
    // fuera de la plataforma. Auto-aprobarlo simulaba un acuerdo que nadie
    // tomó aquí. El TÉCNICO sí, que es lo que el Gestor está declarando.
    expect($approval->technical_status)->toBe('APPROVED')
        ->and($approval->commercial_status)->toBe('DRAFT')
        ->and($approval->organization_id)->toBe($organization->id)
        ->and($approval->branch_treatment_id)->toBe($branchTreatment->id)
        ->and($approval->technical_approved_at)->not->toBeNull()
        ->and($approval->commercial_approved_at)->toBeNull();

    expect(SecurityLog::query()->where('event_type', 'PREAPPROVED_WASTE_CREATED')->exists())->toBeTrue();
});

test('store fuerza organization_id del actor para un admin de tenant, ignorando el payload (rechaza role-smuggling)', function () {
    $ownOrganization = gestorOrganizationForPreapproved();
    $otherOrganization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $ownOrganization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $ownOrganization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $ownOrganization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'organization_id' => $otherOrganization->id,
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$wasteStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertCreated();

    $response->assertJsonPath('waste.organization_id', $ownOrganization->id);
});

test('store con platform staff exige organization_id explícito (422 si falta)', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();

    $actor = preapprovedWastePlatformStaffActor(['preapproved_wastes.manage']);

    $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$wasteStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

test('store rechaza un branch_treatment_id que pertenece a OTRA organización (422)', function () {
    $organization = gestorOrganizationForPreapproved();
    $otherOrganization = gestorOrganizationForPreapproved();
    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);
    $foreignBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $otherOrganization->id, 'branch_id' => $foreignBranch->id]);
    $wasteStream = WasteStream::factory()->create();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$wasteStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $foreignBranchTreatment->id],
    ])->assertUnprocessable();

    $response->assertJsonValidationErrors('approval.branch_treatment_id');
});

// RN-041/D-R01 (corrección 2026-11-05) y RN-044: el preaprobado se alinea con
// la declaración (decisión del usuario, 2026-11-03). Reemplaza al test
// anterior "store rechaza si no se envía NINGUNA corriente Y/A ni código UN".
test('RN-041/D-R01 (corrección 2026-11-05): store acepta un preaprobado no peligroso sin corrientes, sin códigos UN y sin características', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);

    $this->actingAs(preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id))->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Cartón limpio',
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertCreated();
});

test('RN-041/D-R01 R1: store rechaza un preaprobado con característica de peligrosidad y sin corriente ni código UN', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);

    $this->actingAs(preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id))->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Peligroso sin corriente',
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['waste_stream_ids' => 'Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.']);

    expect(Waste::query()->where('name', 'Peligroso sin corriente')->exists())->toBeFalse();
});

test('RN-044 R2: store rechaza un preaprobado con corriente Y/A y sin características de peligrosidad', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);

    $this->actingAs(preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id))->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Corriente sin peligrosidad',
        'waste_stream_ids' => [WasteStream::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['hazard_characteristic_ids' => 'Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).']);

    expect(Waste::query()->where('name', 'Corriente sin peligrosidad')->exists())->toBeFalse();
});

test('store rechaza un waste_stream_id privado de OTRO tenant (IDOR)', function () {
    $organization = gestorOrganizationForPreapproved();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $foreignWasteStream = WasteStream::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$foreignWasteStream->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('waste_stream_ids');
});

// Decisión del usuario (2026-11-03): el formulario de CREAR preaprobado se
// alinea con el asistente de declaración (los preaprobados son la base para
// que el Generador declare). Al crear, el backend deja de aceptar estos
// campos -- mismo criterio que 813761e: sin puerta trasera al dato que se
// quitó de la pantalla. update() NO cambia en este pase.
test('store ignora los campos retirados del residuo y de la aprobación: quedan con su default/null', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$wasteStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'average_weight' => 120,
        'requires_special_transport' => true,
        'requires_special_ppe' => true,
        'requires_characterization' => true,
        'requires_sds' => true,
        'approval' => [
            'branch_treatment_id' => $branchTreatment->id,
            'unit_price' => 850,
            'currency' => 'USD',
            'billing_unit' => 'TON',
            'minimum_quantity' => 50,
            'maximum_quantity' => 5000,
            'requires_lab_analysis' => true,
            'requires_sds' => true,
            'requires_special_transport' => true,
            'requires_special_ppe' => true,
            'restrictions' => 'Solo en horario diurno',
            'valid_from' => '2026-11-01',
            'valid_until' => '2027-11-01',
        ],
    ])->assertCreated();

    $waste = Waste::findOrFail($response->json('waste.id'));
    expect($waste->average_weight)->toBeNull()
        ->and($waste->requires_special_transport)->toBeFalse()
        ->and($waste->requires_special_ppe)->toBeFalse()
        ->and($waste->requires_characterization)->toBeFalse()
        ->and($waste->requires_sds)->toBeFalse();

    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->firstOrFail();
    expect($approval->unit_price)->toBeNull()
        ->and($approval->currency)->toBe('COP')
        ->and($approval->billing_unit)->toBe('KG')
        ->and($approval->minimum_quantity)->toBeNull()
        ->and($approval->maximum_quantity)->toBeNull()
        ->and($approval->requires_lab_analysis)->toBeFalse()
        ->and($approval->requires_sds)->toBeFalse()
        ->and($approval->requires_special_transport)->toBeFalse()
        ->and($approval->requires_special_ppe)->toBeFalse()
        ->and($approval->restrictions)->toBeNull()
        ->and($approval->valid_from)->toBeNull()
        ->and($approval->valid_until)->toBeNull()
        ->and($approval->branch_treatment_id)->toBe($branchTreatment->id);
});

test('store guarda hazard_characteristic_ids, recalcula waste_danger y devuelve las características', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();
    $low = HazardCharacteristic::factory()->create(['risk_level' => 2]);
    $high = HazardCharacteristic::factory()->create(['risk_level' => 8]);

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$wasteStream->id],
        'hazard_characteristic_ids' => [$low->id, $high->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertCreated();

    $waste = Waste::findOrFail($response->json('waste.id'));
    expect($waste->hazardCharacteristics()->pluck('hazard_characteristics.id')->sort()->values()->all())
        ->toBe(collect([$low->id, $high->id])->sort()->values()->all())
        ->and($waste->waste_danger)->toBe($high->code)
        ->and($waste->wasteHazardCharacteristics()->first()->created_by)->toBe($actor->id);

    expect(collect($response->json('waste.waste_hazard_characteristics'))->pluck('hazard_characteristic.id')->all())
        ->toContain($low->id)->toContain($high->id);
    expect($response->json('waste.waste_danger_characteristic.code'))->toBe($high->code);
});

test('store rechaza un hazard_characteristic_id inexistente o inactivo (422)', function (string $case) {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $wasteStream = WasteStream::factory()->create();

    $hazardId = $case === 'inexistente'
        ? 999999
        : HazardCharacteristic::factory()->create(['is_active' => false])->id;

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado',
        'waste_stream_ids' => [$wasteStream->id],
        'hazard_characteristic_ids' => [$hazardId],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('hazard_characteristic_ids.0');

    expect(Waste::query()->where('organization_id', $organization->id)->exists())->toBeFalse();
})->with(['inexistente', 'inactivo']);

// ---- show(): 404 si no es PREAPPROVED ----

test('show incluye las características de peligrosidad y la peligrosidad cacheada del residuo', function () {
    $organization = gestorOrganizationForPreapproved();
    $waste = makePreapprovedWaste($organization);
    $actor = preapprovedWasteActor(['preapproved_wastes.read'], $organization->id);

    $hazard = HazardCharacteristic::factory()->create();
    $waste->hazardCharacteristics()->sync([$hazard->id => ['created_by' => $actor->id]]);
    $waste->recalculateWasteDanger();

    $response = $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$waste->id}")->assertOk();

    expect(collect($response->json('waste.waste_hazard_characteristics'))->pluck('hazard_characteristic.id')->all())->toBe([$hazard->id]);
    expect($response->json('waste.waste_danger_characteristic.code'))->toBe($hazard->code);
});

// Spec 004, FR-016b / contracts/api.md: la SDS opcional del preaprobado.
test('FR-016b: show incluye sds_file con la SDS activa, o null si no tiene', function () {
    $organization = gestorOrganizationForPreapproved();
    $waste = makePreapprovedWaste($organization);
    $actor = preapprovedWasteActor(['preapproved_wastes.read'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.sds_file', null);

    File::factory()->create(['entity_type' => 'WASTE', 'entity_id' => $waste->id, 'file_category' => 'SDS', 'is_active' => false, 'original_filename' => 'vieja.pdf']);
    $sds = File::factory()->create([
        'entity_type' => 'WASTE', 'entity_id' => $waste->id, 'file_category' => 'SDS',
        'file_extension' => 'pdf', 'mime_type' => 'application/pdf', 'original_filename' => 'ficha.pdf',
    ]);

    $response = $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$waste->id}")
        ->assertOk()
        ->assertJsonPath('waste.sds_file.id', $sds->id)
        ->assertJsonPath('waste.sds_file.original_filename', 'ficha.pdf');

    expect(array_keys($response->json('waste.sds_file')))->toEqualCanonicalizing(['id', 'original_filename', 'uploaded_at'])
        ->and($response->json('waste.sds_file.uploaded_at'))->not->toBeNull();
});

test('show devuelve 404 si el residuo NO es de tipo PREAPPROVED', function () {
    $organization = gestorOrganizationForPreapproved();
    $normalWaste = Waste::factory()->create(['organization_id' => $organization->id]);

    $actor = preapprovedWasteActor(['preapproved_wastes.read'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/preapproved-wastes/{$normalWaste->id}")->assertNotFound();
});

/**
 * Hallazgo Medio de `especialista-seguridad`: antes del fix, `show()`/
 * `update()`/`activate()`/`deactivate()` corrían `assertIsPreapprovedWaste()`
 * (404 si el tipo no es PREAPPROVED) ANTES que la Policy -- eso permitía a
 * un actor SIN NINGÚN permiso `preapproved_wastes.*` distinguir, por el
 * código de respuesta, un ID que no es un residuo preaprobado (404) de un ID
 * que SÍ lo es pero de otra organización (403). Oráculo de enumeración por
 * ID, sin exponer datos pero sí existencia/tipo. Con la Policy corriendo
 * primero, ambos casos deben responder EXACTAMENTE igual (403) para un
 * actor sin permiso.
 */
test('show/update/activate/deactivate responden IGUAL (403) para un actor sin permiso, sea el ID un Waste normal inexistente-como-preaprobado o un PREAPPROVED real de otra organización', function (string $method, callable $url) {
    $actorOrganization = gestorOrganizationForPreapproved();
    $otherOrganization = gestorOrganizationForPreapproved();

    // (a) Waste normal (no PREAPPROVED), no existe como preaprobado.
    $normalWaste = Waste::factory()->create(['organization_id' => $actorOrganization->id]);

    // (b) PREAPPROVED real, pero de OTRA organización.
    $foreignPreapprovedWaste = makePreapprovedWaste($otherOrganization);

    $actor = preapprovedWasteActor([], $actorOrganization->id);

    $responseA = $this->actingAs($actor)->json($method, $url($normalWaste->id));
    $responseB = $this->actingAs($actor)->json($method, $url($foreignPreapprovedWaste->id));

    expect($responseA->status())->toBe($responseB->status())->toBe(403);
})->with([
    'show' => ['GET', fn (int $id) => "/api/admin/preapproved-wastes/{$id}"],
    'update' => ['PUT', fn (int $id) => "/api/admin/preapproved-wastes/{$id}"],
    'activate' => ['POST', fn (int $id) => "/api/admin/preapproved-wastes/{$id}/activate"],
    'deactivate' => ['POST', fn (int $id) => "/api/admin/preapproved-wastes/{$id}/deactivate"],
]);

// ---- update(): clasificación + tratamiento de la aprobación ----

/**
 * Prepara un preaprobado con su aprobación para los tests de update().
 *
 * @return array{organization: Organization, branch: Branch, approval: WasteTreatmentApproval, waste: Waste, actor: User}
 */
function preapprovedWasteForUpdate(): array
{
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $organization->id,
        'branch_treatment_id' => $branchTreatment->id,
    ]);
    $waste = makePreapprovedWaste($organization, $approval);
    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    return compact('organization', 'branch', 'approval', 'waste', 'actor');
}

// Decisión del usuario (2026-11-03): la EDICIÓN se alinea con la creación --
// la aprobación solo admite `branch_treatment_id` (antes este test editaba
// `approval.unit_price`, campo ya retirado).
test('update permite editar la clasificación (corrientes Y/A) y el tratamiento de sede de la aprobación', function () {
    ['organization' => $organization, 'branch' => $branch, 'approval' => $approval, 'waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $newStream = WasteStream::factory()->create();
    $newBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'name' => 'Nombre actualizado',
        'waste_stream_ids' => [$newStream->id],
        // RN-044 (regla del 2026-11-05, también al editar): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $newBranchTreatment->id],
    ])->assertOk()->assertJsonPath('waste.name', 'Nombre actualizado');

    expect($waste->wasteStreams()->pluck('waste_streams.id')->all())->toBe([$newStream->id]);
    expect($approval->fresh()->branch_treatment_id)->toBe($newBranchTreatment->id);
});

// Convertido (decisión 2026-11-03): antes verificaba que update() SÍ
// aceptaba estos campos; ahora se ignoran igual que en store().
test('update ignora los campos retirados del residuo y de la aprobación: conservan su valor anterior', function () {
    ['approval' => $approval, 'waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $wasteFields = ['average_weight', 'requires_special_transport', 'requires_special_ppe', 'requires_characterization', 'requires_sds'];
    $approvalFields = [
        'unit_price', 'currency', 'billing_unit', 'minimum_quantity', 'maximum_quantity',
        'requires_lab_analysis', 'requires_sds', 'requires_special_transport', 'requires_special_ppe',
        'restrictions', 'valid_from', 'valid_until',
    ];
    $wasteBefore = $waste->fresh()->only($wasteFields);
    $approvalBefore = $approval->fresh()->only($approvalFields);

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'name' => 'Nombre actualizado',
        'average_weight' => 75.5,
        'requires_special_transport' => true,
        'requires_special_ppe' => true,
        'requires_characterization' => true,
        'requires_sds' => true,
        'approval' => [
            'unit_price' => 850,
            'currency' => 'USD',
            'billing_unit' => 'TON',
            'minimum_quantity' => 50,
            'maximum_quantity' => 5000,
            'requires_lab_analysis' => true,
            'requires_sds' => true,
            'requires_special_transport' => true,
            'requires_special_ppe' => true,
            'restrictions' => 'Solo en horario diurno',
            'valid_from' => '2026-11-01',
            'valid_until' => '2027-11-01',
        ],
    ])->assertOk();

    expect($waste->fresh()->name)->toBe('Nombre actualizado')
        ->and($waste->fresh()->only($wasteFields))->toEqual($wasteBefore)
        ->and($approval->fresh()->only($approvalFields))->toEqual($approvalBefore);
});

// Convertido (decisión 2026-11-03): la vigencia ya no se acepta en update(),
// así que una vigencia "invertida" no es 422 -- simplemente se ignora.
test('update ya no valida la vigencia: valid_until anterior a valid_from se ignora (200) sin tocar la aprobación', function () {
    ['approval' => $approval, 'waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $before = $approval->fresh()->only(['valid_from', 'valid_until']);

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'approval' => ['valid_from' => '2027-01-01', 'valid_until' => '2026-01-01'],
    ])->assertOk();

    expect($approval->fresh()->only(['valid_from', 'valid_until']))->toEqual($before);
});

test('update reemplaza hazard_characteristic_ids completos, recalcula waste_danger y devuelve las características', function () {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $old = HazardCharacteristic::factory()->create(['risk_level' => 9]);
    $keep = HazardCharacteristic::factory()->create(['risk_level' => 3]);
    $new = HazardCharacteristic::factory()->create(['risk_level' => 5]);
    $waste->hazardCharacteristics()->sync([$old->id => ['created_by' => $actor->id], $keep->id => ['created_by' => $actor->id]]);
    $waste->recalculateWasteDanger();
    // RN-041/D-R01 R1 (regla del 2026-11-05, también al editar): con
    // características, el residuo necesita una corriente Y/A o un código UN.
    $waste->unCodes()->sync([UnCode::factory()->create()->id]);
    expect($waste->fresh()->waste_danger)->toBe($old->code);

    $response = $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'hazard_characteristic_ids' => [$keep->id, $new->id],
    ])->assertOk();

    $waste->refresh();
    expect($waste->hazardCharacteristics()->pluck('hazard_characteristics.id')->sort()->values()->all())
        ->toBe(collect([$keep->id, $new->id])->sort()->values()->all())
        ->and($waste->waste_danger)->toBe($new->code)
        ->and($waste->wasteHazardCharacteristics()->where('hazard_characteristic_id', $new->id)->first()->created_by)->toBe($actor->id);

    expect(collect($response->json('waste.waste_hazard_characteristics'))->pluck('hazard_characteristic.id')->all())
        ->toContain($keep->id)->toContain($new->id)->not->toContain($old->id);
    expect($response->json('waste.waste_danger_characteristic.code'))->toBe($new->code);
});

test('update con hazard_characteristic_ids vacío quita todas las características y deja waste_danger en null', function () {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $hazard = HazardCharacteristic::factory()->create();
    $waste->hazardCharacteristics()->sync([$hazard->id => ['created_by' => $actor->id]]);
    $waste->recalculateWasteDanger();

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'hazard_characteristic_ids' => [],
    ])->assertOk();

    expect($waste->hazardCharacteristics()->count())->toBe(0)
        ->and($waste->fresh()->waste_danger)->toBeNull();
});

test('update sin hazard_characteristic_ids NO toca las características ni waste_danger', function () {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $hazard = HazardCharacteristic::factory()->create();
    $waste->hazardCharacteristics()->sync([$hazard->id => ['created_by' => $actor->id]]);
    $waste->recalculateWasteDanger();

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'name' => 'Solo cambio de nombre',
    ])->assertOk();

    expect($waste->hazardCharacteristics()->pluck('hazard_characteristics.id')->all())->toBe([$hazard->id])
        ->and($waste->fresh()->waste_danger)->toBe($hazard->code);
});

test('update rechaza un hazard_characteristic_id inexistente o inactivo (422) sin tocar las características', function (string $case) {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $hazard = HazardCharacteristic::factory()->create();
    $waste->hazardCharacteristics()->sync([$hazard->id => ['created_by' => $actor->id]]);

    $invalidId = $case === 'inexistente'
        ? 999999
        : HazardCharacteristic::factory()->create(['is_active' => false])->id;

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'hazard_characteristic_ids' => [$invalidId],
    ])->assertUnprocessable()->assertJsonValidationErrors('hazard_characteristic_ids.0');

    expect($waste->hazardCharacteristics()->pluck('hazard_characteristics.id')->all())->toBe([$hazard->id]);
})->with(['inexistente', 'inactivo']);

// RN-041/D-R01 (corrección 2026-11-05) y RN-044 al EDITAR: el preaprobado no
// tiene paso de declarar, así que la regla se evalúa sobre el estado
// resultante (lo guardado + los ejes que llegan en el payload) y un 422 no
// deja cambios a medias.
test('RN-044 R2: update que quita las características dejando una corriente Y/A responde 422 y no guarda nada', function () {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();
    $stream = WasteStream::factory()->create();
    $hazard = HazardCharacteristic::factory()->create();
    $waste->wasteStreams()->sync([$stream->id => ['organization_id' => $waste->organization_id]]);
    $waste->hazardCharacteristics()->sync([$hazard->id => ['created_by' => $actor->id]]);
    $nameBefore = $waste->name;

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'name' => 'No debe guardarse',
        'hazard_characteristic_ids' => [],
    ])->assertUnprocessable()->assertJsonValidationErrors(['hazard_characteristic_ids' => 'Un residuo con corriente Y/A es peligroso: debe registrar al menos una característica de peligrosidad (RN-044).']);

    expect($waste->fresh()->name)->toBe($nameBefore)
        ->and($waste->hazardCharacteristics()->pluck('hazard_characteristics.id')->all())->toBe([$hazard->id]);
});

test('RN-041/D-R01 R1: update que agrega una característica sin corrientes ni códigos UN responde 422 y no guarda nada', function () {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['waste_stream_ids' => 'Un residuo con características de peligrosidad debe tener al menos una corriente Y/A o un código UN.']);

    expect($waste->hazardCharacteristics()->count())->toBe(0);
});

test('RN-041/RN-044: update válido que agrega una corriente Y/A junto a su característica pasa, combinando con lo guardado', function () {
    ['waste' => $waste, 'actor' => $actor] = preapprovedWasteForUpdate();
    $hazard = HazardCharacteristic::factory()->create();
    $waste->hazardCharacteristics()->sync([$hazard->id => ['created_by' => $actor->id]]);
    $waste->unCodes()->sync([UnCode::factory()->create()->id]);
    $stream = WasteStream::factory()->create();

    // Solo llega el eje de corrientes: las características guardadas cumplen R2.
    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'waste_stream_ids' => [$stream->id],
    ])->assertOk();

    expect($waste->wasteStreams()->pluck('waste_streams.id')->all())->toBe([$stream->id]);
});

test('update rechaza un approval.branch_treatment_id que pertenece a OTRA organización (422)', function () {
    $organization = gestorOrganizationForPreapproved();
    $otherOrganization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $organization->id,
        'branch_treatment_id' => $branchTreatment->id,
    ]);
    $waste = makePreapprovedWaste($organization, $approval);

    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);
    $foreignBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $otherOrganization->id, 'branch_id' => $foreignBranch->id]);

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$waste->id}", [
        'approval' => ['branch_treatment_id' => $foreignBranchTreatment->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('approval.branch_treatment_id');
});

// ---- activate()/deactivate(): cascada a la WasteTreatmentApproval ----

test('deactivate inactiva el residuo Y, en cascada, su(s) WasteTreatmentApproval asociada(s)', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $organization->id,
        'branch_treatment_id' => $branchTreatment->id,
        'is_active' => true,
    ]);
    $waste = makePreapprovedWaste($organization, $approval);

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/preapproved-wastes/{$waste->id}/deactivate")->assertOk();

    expect($waste->fresh()->is_active)->toBeFalse()
        ->and($approval->fresh()->is_active)->toBeFalse();
});

test('activate reactiva el residuo Y, en cascada, su(s) WasteTreatmentApproval asociada(s)', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $organization->id,
        'branch_treatment_id' => $branchTreatment->id,
        'is_active' => false,
    ]);
    $waste = makePreapprovedWaste($organization, $approval);
    $waste->forceFill(['is_active' => false])->save();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/preapproved-wastes/{$waste->id}/activate")->assertOk();

    expect($waste->fresh()->is_active)->toBeTrue()
        ->and($approval->fresh()->is_active)->toBeTrue();
});

// ---- Consistencia con el matching dinámico ya existente ----

test('un residuo preaprobado creado por store() SÍ aparece en preapprovedMatches() de otro residuo con corriente compatible', function () {
    $gestorOrganization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $gestorOrganization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestorOrganization->id, 'branch_id' => $branch->id]);
    $sharedStream = WasteStream::factory()->create();

    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $gestorOrganization->id);

    $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Residuo preaprobado de referencia',
        'waste_stream_ids' => [$sharedStream->id],
        // RN-044 (regla del 2026-11-05): una corriente Y/A exige característica.
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertCreated();

    $generatorOrganization = Organization::factory()->create();
    // Spec 004 (FR-001): la sugerencia solo ofrece preaprobados de Gestores
    // con relación comercial activa; se crea para conservar el sentido.
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generatorOrganization->id,
        'gestor_organization_id' => $gestorOrganization->id,
    ]);
    $generatorWaste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $generatorWaste->wasteStreams()->sync([$sharedStream->id => ['organization_id' => $generatorOrganization->id]]);

    // Hallazgo A1 (2026-11-04): la sugerencia exige poder editar el residuo y
    // proyecta la forma del catálogo (`branch_treatment.id`).
    $generatorActor = preapprovedWasteActor(['wastes.read', 'wastes.update'], $generatorOrganization->id);

    $response = $this->actingAs($generatorActor)
        ->getJson("/api/admin/wastes/{$generatorWaste->id}/preapproved-matches")
        ->assertOk();

    expect(collect($response->json('matches'))->pluck('branch_treatment.id'))->toContain($branchTreatment->id);
});

// ---- ECO-416 (decisión del usuario 2026-11-06): `wastes.branch_id` se elimina ----

test('ECO-416: store y update de un preaprobado ignoran branch_id, aunque sea de otra organización', function () {
    $organization = gestorOrganizationForPreapproved();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $organization->id, 'branch_id' => $branch->id]);
    $foreignBranch = Branch::factory()->create();
    $actor = preapprovedWasteActor(['preapproved_wastes.manage'], $organization->id);

    $id = $this->actingAs($actor)->postJson('/api/admin/preapproved-wastes', [
        'name' => 'Preaprobado con sede ajena',
        'branch_id' => $foreignBranch->id,
        'waste_stream_ids' => [WasteStream::factory()->create()->id],
        'hazard_characteristic_ids' => [HazardCharacteristic::factory()->create()->id],
        'approval' => ['branch_treatment_id' => $branchTreatment->id],
    ])->assertCreated()->json('waste.id');

    $this->actingAs($actor)->putJson("/api/admin/preapproved-wastes/{$id}", [
        'name' => 'Preaprobado renombrado',
        'branch_id' => $foreignBranch->id,
    ])->assertOk();

    expect(Waste::query()->find($id)->name)->toBe('Preaprobado renombrado');
});
