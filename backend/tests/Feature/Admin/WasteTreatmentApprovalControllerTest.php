<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\HazardCharacteristic;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\SubgestorGestorRelationship;
use App\Models\Treatment;
use App\Models\UnCode;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteStream;
use App\Models\WasteStreamAssignment;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use App\Models\Workflow;
use App\Models\WorkflowLog;
use App\Models\WorkflowServiceBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Models\WorkflowVersion;
use App\Notifications\WasteIntermediaryTechnicalPendingNotification;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkflowSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// "Evaluación del Gestor" (waste_treatment_approvals). Mecanismo de
// invitación simple: el Generador (dueño del residuo) elige un
// branch_treatment_id de un Gestor concreto y crea la solicitud -- esa
// elección ES la invitación. Acceso CRUZADO controlado: organization_id de
// la fila es SIEMPRE el Gestor evaluador, waste_id puede pertenecer a
// CUALQUIER otra organización (el Generador) -- ver
// WasteTreatmentApproval::isAccessibleBy()/isEditableBy().
//
// item 17/D-WF-02: cada transición (approveTechnical/rejectTechnical/
// approveCommercial/rejectCommercial/quote/negotiate/cancel) resuelve el
// workflow BASE "RESPEL" (WorkflowSeeder) -- de ahí la seeding chain
// (RoleSeeder/RespelStatusSeeder/WorkflowSeeder).
//
// Antes `treatmentApprovalActor()` otorgaba TAMBIÉN el rol literal
// `ADMINISTRADOR` junto al permiso, porque el motor autorizaba por ROL
// (`workflow_transition_roles`) y sin ese rol toda transición daba 403.
// Ese andamio se retiró (2026-08-14) junto con las filas de rol del
// seeder: la autorización la decide el PERMISO. Gracias a eso, cada test
// de evaluación de este archivo prueba ahora que basta el permiso, sin
// necesidad de un rol concreto -- que es justo el bug que sufría
// TECNICO_AMBIENTAL en producción.
beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(WorkflowSeeder::class);
});

function treatmentApprovalActor(array $codes = [], ?int $tenantOrganizationId = null): User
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

function treatmentApprovalPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return treatmentApprovalActor($codes, $platform->id);
}

/**
 * Organización con business_role GESTOR activo (can_treat_waste=true).
 */
function gestorOrganization(): Organization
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

// ---- storeForWaste(): spec 006 (research R3) -- solo queda "Ofrecer mi tratamiento" del Gestor ----
//
// Antes estos tests usaban al Generador dueño, que elegía el tratamiento. Desde
// la spec 006 el dueño pide la evaluación SIN tratamiento
// (`WasteEvaluationRequestController`, FR-002) y quien ofrece por esta vía es
// el Gestor vinculado; los casos de validación se conservan con ese actor.

test('storeForWaste crea la evaluación con organization_id del GESTOR, nunca el del Generador', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);

    $gestor = gestorOrganizationForRelationship($generatorOrganization->id);
    $branch = Branch::factory()->create(['organization_id' => $gestor->id]);
    $branchTreatment = BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => $branch->id,
        'treatment_id' => Treatment::factory()->create()->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $gestor->id);

    $response = $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertCreated();

    $response->assertJsonPath('treatment_approval.organization_id', $gestor->id)
        ->assertJsonPath('treatment_approval.waste_id', $waste->id)
        ->assertJsonPath('treatment_approval.branch_treatment_id', $branchTreatment->id)
        ->assertJsonPath('treatment_approval.technical_status', 'PENDING')
        ->assertJsonPath('treatment_approval.commercial_status', 'DRAFT');

    expect($response->json('treatment_approval.organization_id'))->not->toBe($generatorOrganization->id);
    expect(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_CREATED')->exists())->toBeTrue();
});

test('storeForWaste rechaza un branch_treatment_id de una organización que NO es GESTOR', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);

    // Vinculada como Gestor pero sin capacidad de tratar: ofrece su propio tratamiento.
    $nonGestorOrganization = Organization::factory()->create();
    GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganization->id, 'gestor_organization_id' => $nonGestorOrganization->id,
        'authorized_at' => now(), 'is_active' => true,
    ]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $nonGestorOrganization->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $nonGestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');
});

test('storeForWaste rechaza un branch_treatment_id de una organización SUBGESTOR (transporta pero no trata residuos)', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);

    $subgestorOrganization = Organization::factory()->create();
    $subgestor = BusinessRole::factory()->create(['can_transport_waste' => true, 'can_treat_waste' => false]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $subgestorOrganization->id,
        'business_role_id' => $subgestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $subgestorOrganization->id]);
    GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganization->id, 'gestor_organization_id' => $subgestorOrganization->id,
        'authorized_at' => now(), 'is_active' => true,
    ]);
    $waste->forceFill(['status' => Waste::STATUS_DECLARED])->save();

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $subgestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');
});

// Reemplaza "storeForWaste exige wastes.update (dueño del residuo) Y
// treatment_approvals.create" y "storeForWaste directo (dueño del residuo)
// deja forwarded_by_organization_id en NULL": el modo dueño se retiró.
test('spec 006 R3: el dueño del residuo ya no crea evaluaciones por storeForWaste (403), aunque tenga todos los permisos', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);
    $gestor = gestorOrganizationForRelationship($generatorOrganization->id);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $owner = treatmentApprovalActor(['wastes.update', 'treatment_approvals.create'], $generatorOrganization->id);
    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertForbidden();

    $staff = treatmentApprovalPlatformStaffActor(['wastes.update', 'treatment_approvals.create']);
    $this->actingAs($staff)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertForbidden();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('storeForWaste rechaza si el actor NO es dueño del residuo (IDOR)', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $otherOrganization = Organization::factory()->create();
    $foreignActor = treatmentApprovalActor(['wastes.update', 'treatment_approvals.create'], $otherOrganization->id);

    $this->actingAs($foreignActor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertForbidden();
});

test('storeForWaste rechaza una segunda solicitud activa duplicada (mismo waste_id + branch_treatment_id)', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);
    $gestor = gestorOrganizationForRelationship($generatorOrganization->id);
    $branch = Branch::factory()->create(['organization_id' => $gestor->id]);
    $branchTreatment = BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => $branch->id,
        'treatment_id' => Treatment::factory()->create()->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertCreated();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');

    expect(WasteTreatmentApproval::query()
        ->where('waste_id', $waste->id)
        ->where('branch_treatment_id', $branchTreatment->id)
        ->count())->toBe(1);
});

// ---- Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders reales, 2026-08-09) ----

function subgestorOrganizationForRelationship(int $generatorOrganizationId): Organization
{
    $subgestor = Organization::factory()->create();
    $subgestorBusinessRole = BusinessRole::factory()->create(['can_transport_waste' => true]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $subgestor->id,
        'business_role_id' => $subgestorBusinessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganizationId,
        'subgestor_organization_id' => $subgestor->id,
        'authorized_at' => now(),
        'is_active' => true,
    ]);

    return $subgestor->fresh();
}

// Antes: "un Subgestor con relación activa reenvía el residuo de su
// Generador cliente SIN necesitar wastes.update" (elegía el tratamiento). Spec
// 006 FR-010: el Subgestor reenvía la SOLICITUD eligiendo solo el Gestor.
test('spec 006 R3/FR-010: un Subgestor con relación activa ya no reenvía por storeForWaste (403)', function () {
    $generatorOrganization = Organization::factory()->create();
    // 'status' => 'DEC': la visibilidad/reenvío cruzado arranca en
    // "Declarado" (corrección 2026-08-12, ver `Waste::isForwardableBySubgestor()`).
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $subgestorOrganization = subgestorOrganizationForRelationship($generatorOrganization->id);

    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $subgestorActor = treatmentApprovalActor(['treatment_approvals.create'], $subgestorOrganization->id);

    $this->actingAs($subgestorActor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertForbidden();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
});

test('storeForWaste: un Subgestor SIN relación activa NO puede reenviar el residuo de un Generador ajeno', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);

    $unrelatedSubgestor = Organization::factory()->create();
    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $unrelatedSubgestor->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertForbidden();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
});

// ---- Corrección del modelo de negocio, 2026-08-12: el Gestor ofrece su propio tratamiento directo ----

/**
 * Organización GESTOR (can_treat_waste=true) con relación
 * `generator_gestor_relationships` ACTIVA hacia el Generador dado -- mismo
 * patrón que `subgestorOrganizationForRelationship()`, pero para el vínculo
 * directo Generador<->Gestor (sin intermediario).
 */
function gestorOrganizationForRelationship(int $generatorOrganizationId): Organization
{
    $gestor = gestorOrganization();

    GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganizationId,
        'gestor_organization_id' => $gestor->id,
        'authorized_at' => now(),
        'is_active' => true,
    ]);

    return $gestor->fresh();
}

test('storeForWaste: un Gestor con relación activa OFRECE su propio tratamiento SIN necesitar wastes.update, y forwarded_by_organization_id queda NULL', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $gestor = gestorOrganizationForRelationship($generatorOrganization->id);
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    // Deliberadamente SOLO treatment_approvals.create, SIN wastes.update --
    // el Gestor nunca edita el residuo del Generador (ver WastePolicy::requestEvaluation()).
    $gestorActor = treatmentApprovalActor(['treatment_approvals.create'], $gestor->id);

    $response = $this->actingAs($gestorActor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertCreated();

    $response->assertJsonPath('treatment_approval.organization_id', $gestor->id);

    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->firstOrFail();
    expect($approval->forwarded_by_organization_id)->toBeNull();
});

test('storeForWaste: un Gestor con relación activa NO puede ofrecer el tratamiento de OTRO Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $gestor = gestorOrganizationForRelationship($generatorOrganization->id);

    $otherGestor = gestorOrganization();
    $foreignBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $otherGestor->id]);

    $gestorActor = treatmentApprovalActor(['treatment_approvals.create'], $gestor->id);

    $this->actingAs($gestorActor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $foreignBranchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
});

test('storeForWaste: un Gestor SIN relación activa sigue sin poder solicitar evaluación (403, comportamiento sin cambios)', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);

    $unrelatedGestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $unrelatedGestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $unrelatedGestor->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertForbidden();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
});

test('show(): el Gestor evaluador NO ve waste.organization cuando la ruta fue INDIRECTA (vía Subgestor)', function () {
    $generatorOrganization = Organization::factory()->create(['legal_name' => 'Generador Secreto S.A.S.']);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $subgestorOrganization = subgestorOrganizationForRelationship($generatorOrganization->id);
    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    // Evaluación reenviada por el Subgestor (fixture directo: desde la spec 006
    // el reenvío ocurre sobre la solicitud, no por storeForWaste).
    $approvalId = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id, 'waste_id' => $waste->id, 'branch_treatment_id' => $branchTreatment->id,
        'forwarded_by_organization_id' => $subgestorOrganization->id,
    ])->id;

    $gestorActor = treatmentApprovalActor(['treatment_approvals.read', 'treatment_approvals.evaluate'], $gestor->id);
    $response = $this->actingAs($gestorActor)->getJson("/api/admin/treatment-approvals/{$approvalId}")->assertOk();

    expect($response->json('treatment_approval.waste.organization'))->toBeNull()
        ->and($response->json('treatment_approval.forwarded_by_organization.id'))->toBe($subgestorOrganization->id);
});

test('show(): el Gestor evaluador SÍ ve waste.organization cuando la ruta fue DIRECTA (sin Subgestor)', function () {
    $generatorOrganization = Organization::factory()->create(['legal_name' => 'Generador Directo S.A.S.']);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    // Evaluación directa (sin intermediario), fixture directo.
    $approvalId = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id, 'waste_id' => $waste->id, 'branch_treatment_id' => $branchTreatment->id,
    ])->id;

    $gestorActor = treatmentApprovalActor(['treatment_approvals.read', 'treatment_approvals.evaluate'], $gestor->id);
    $response = $this->actingAs($gestorActor)->getJson("/api/admin/treatment-approvals/{$approvalId}")->assertOk();

    expect($response->json('treatment_approval.waste.organization.legal_name'))->toBe('Generador Directo S.A.S.');
});

test('show(): el DUEÑO del residuo y el Subgestor que reenvió SIGUEN viendo waste.organization normalmente (el ocultamiento es SOLO para el Gestor)', function () {
    $generatorOrganization = Organization::factory()->create(['legal_name' => 'Generador Visible Para Sí Mismo S.A.S.']);
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $subgestorOrganization = subgestorOrganizationForRelationship($generatorOrganization->id);
    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $subgestorActor = treatmentApprovalActor(['treatment_approvals.create', 'treatment_approvals.read'], $subgestorOrganization->id);
    $approvalId = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id, 'waste_id' => $waste->id, 'branch_treatment_id' => $branchTreatment->id,
        'forwarded_by_organization_id' => $subgestorOrganization->id,
    ])->id;

    // El propio Subgestor que reenvió (acceso de solo lectura vía isAccessibleBy()).
    $this->actingAs($subgestorActor)->getJson("/api/admin/treatment-approvals/{$approvalId}")
        ->assertOk()
        ->assertJsonPath('treatment_approval.waste.organization.legal_name', 'Generador Visible Para Sí Mismo S.A.S.');

    // El dueño del residuo.
    $ownerActor = treatmentApprovalActor(['treatment_approvals.read'], $generatorOrganization->id);
    $this->actingAs($ownerActor)->getJson("/api/admin/treatment-approvals/{$approvalId}")
        ->assertOk()
        ->assertJsonPath('treatment_approval.waste.organization.legal_name', 'Generador Visible Para Sí Mismo S.A.S.');
});

test('index(): el Subgestor que reenvió conserva acceso de SOLO LECTURA a la evaluación (no puede evaluar)', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $subgestorOrganization = subgestorOrganizationForRelationship($generatorOrganization->id);
    $gestor = gestorOrganization();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $approvalId = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id, 'waste_id' => $waste->id, 'branch_treatment_id' => $branchTreatment->id,
        'forwarded_by_organization_id' => $subgestorOrganization->id,
    ])->id;

    $readOnlySubgestorActor = treatmentApprovalActor(['treatment_approvals.read'], $subgestorOrganization->id);
    $this->actingAs($readOnlySubgestorActor)->getJson("/api/admin/treatment-approvals/{$approvalId}")->assertOk();
    $this->actingAs($readOnlySubgestorActor)->postJson("/api/admin/treatment-approvals/{$approvalId}/approve-technical")->assertForbidden();
});

test('indexForWaste: el Subgestor ve SOLO las evaluaciones que él mismo reenvió, no las que el Generador pidió directamente a otro Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => 'DEC']);
    $subgestorOrganization = subgestorOrganizationForRelationship($generatorOrganization->id);

    $gestorA = gestorOrganization();
    $branchTreatmentA = BranchTreatment::factory()->create(['organization_id' => $gestorA->id]);
    $gestorB = gestorOrganization();
    $branchTreatmentB = BranchTreatment::factory()->create(['organization_id' => $gestorB->id]);

    // El Subgestor reenvió a Gestor A (fixture directo, spec 006).
    $subgestorActor = treatmentApprovalActor(['treatment_approvals.create', 'treatment_approvals.read'], $subgestorOrganization->id);
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestorA->id, 'waste_id' => $waste->id, 'branch_treatment_id' => $branchTreatmentA->id,
        'forwarded_by_organization_id' => $subgestorOrganization->id,
    ]);

    // Evaluación directa de Gestor B (sin pasar por el Subgestor).
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestorB->id, 'waste_id' => $waste->id, 'branch_treatment_id' => $branchTreatmentB->id,
    ]);

    $response = $this->actingAs($subgestorActor)->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertOk();

    expect($response->json('total'))->toBe(1)
        ->and($response->json('data.0.organization_id'))->toBe($gestorA->id);
});

// ---- Acceso CRUZADO: view (ambos lados) vs. edit (solo el Gestor) ----

// Spec 008 (R4): los términos comerciales se editan con el permiso de aprobar (antes `update`).
test('un Gestor ajeno a la fila NO puede verla ni editarla (IDOR)', function () {
    $waste = Waste::factory()->create();
    $ownGestor = gestorOrganization();
    $otherGestor = gestorOrganization();

    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $ownGestor->id,
        'waste_id' => $waste->id,
    ]);

    $foreignActor = treatmentApprovalActor(['treatment_approvals.read', 'treatment_approvals.approve'], $otherGestor->id);

    $this->actingAs($foreignActor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertForbidden();
    $this->actingAs($foreignActor)->putJson("/api/admin/treatment-approvals/{$approval->id}", ['unit_price' => 100])->assertForbidden();
});

// Spec 008 (R4): los términos comerciales se editan con el permiso de aprobar (antes `update`).
test('el dueño del residuo puede VER pero NO EDITAR una fila de un Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $gestor = gestorOrganization();

    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.read', 'treatment_approvals.approve'], $generatorOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/treatment-approvals/{$approval->id}", ['unit_price' => 100])->assertForbidden();

    expect($approval->fresh()->unit_price)->toBeNull();
});

// Spec 008 (R4): los términos comerciales se editan con el permiso de aprobar (antes `update`).
test('el Gestor dueño de la fila SÍ puede verla y editarla', function () {
    $waste = Waste::factory()->create();
    $gestor = gestorOrganization();

    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.read', 'treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/treatment-approvals/{$approval->id}", [
        'unit_price' => 150.50,
        'currency' => 'USD',
    ])->assertOk()->assertJsonPath('treatment_approval.currency', 'USD');

    expect((float) $approval->fresh()->unit_price)->toBe(150.50);
});

// Gap de contrato de API (frontend Residuos): el Gestor evaluador no tiene
// acceso directo a GET /admin/wastes/{id} (WastePolicy::view() lo bloquea,
// correctamente, para quien no es dueño del residuo/platform staff) -- la
// única vía autorizada para que vea QUÉ está evaluando (corrientes/UN/
// características de peligrosidad) es a través de esta relación ya
// autorizada. show() debe eager-cargar esas 3 relaciones anidadas sobre
// `waste`.
test('el Gestor dueño de la fila recibe las corrientes/UN/características del residuo evaluado', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $stream = WasteStream::factory()->create();
    WasteStreamAssignment::factory()->create(['waste_id' => $waste->id, 'waste_stream_id' => $stream->id]);
    $unCode = UnCode::factory()->create();
    $waste->wasteUnCodes()->create(['un_code_id' => $unCode->id]);
    $hazardCharacteristic = HazardCharacteristic::factory()->create();
    $waste->hazardCharacteristics()->sync([$hazardCharacteristic->id]);

    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.read'], $gestor->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();

    $response->assertJsonPath('treatment_approval.waste.waste_stream_assignments.0.waste_stream.id', $stream->id)
        ->assertJsonPath('treatment_approval.waste.waste_un_codes.0.un_code.id', $unCode->id)
        ->assertJsonPath('treatment_approval.waste.waste_hazard_characteristics.0.hazard_characteristic.id', $hazardCharacteristic->id);
});

// Spec 008 (R4): los términos comerciales se editan con el permiso de aprobar (antes `update`).
test('platform staff SÍ puede ver/editar CUALQUIER evaluación', function () {
    $waste = Waste::factory()->create();
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'waste_id' => $waste->id]);

    $actor = treatmentApprovalPlatformStaffActor(['treatment_approvals.read', 'treatment_approvals.approve']);

    $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/treatment-approvals/{$approval->id}", ['unit_price' => 200])->assertOk();
});

// ---- indexForWaste(): dueño ve todas, Gestor solo la suya ----

test('indexForWaste: el dueño del residuo ve TODAS las evaluaciones de CUALQUIER Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $gestorA = gestorOrganization();
    $gestorB = gestorOrganization();

    $approvalA = WasteTreatmentApproval::factory()->create(['organization_id' => $gestorA->id, 'waste_id' => $waste->id]);
    $approvalB = WasteTreatmentApproval::factory()->create(['organization_id' => $gestorB->id, 'waste_id' => $waste->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.read'], $generatorOrganization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($approvalA->id)->toContain($approvalB->id);
});

test('indexForWaste: un Gestor NO dueño del residuo solo ve SU PROPIA evaluación', function () {
    $waste = Waste::factory()->create();
    $gestorA = gestorOrganization();
    $gestorB = gestorOrganization();

    $approvalA = WasteTreatmentApproval::factory()->create(['organization_id' => $gestorA->id, 'waste_id' => $waste->id]);
    WasteTreatmentApproval::factory()->create(['organization_id' => $gestorB->id, 'waste_id' => $waste->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.read'], $gestorA->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids->all())->toBe([$approvalA->id]);
});

test('indexForWaste: un Gestor SIN ninguna evaluación sobre ese residuo recibe 403', function () {
    $waste = Waste::factory()->create();
    $gestorWithApproval = gestorOrganization();
    WasteTreatmentApproval::factory()->create(['organization_id' => $gestorWithApproval->id, 'waste_id' => $waste->id]);

    $unrelatedGestor = gestorOrganization();
    $actor = treatmentApprovalActor(['treatment_approvals.read'], $unrelatedGestor->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertForbidden();
});

// ---- index() general (perspectiva del Gestor) ----

test('index acota el listado a la organización Gestor del actor cuando NO es platform staff', function () {
    $ownGestor = gestorOrganization();
    $otherGestor = gestorOrganization();

    $ownApproval = WasteTreatmentApproval::factory()->create(['organization_id' => $ownGestor->id]);
    $foreignApproval = WasteTreatmentApproval::factory()->create(['organization_id' => $otherGestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.read'], $ownGestor->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/treatment-approvals')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($ownApproval->id)->not->toContain($foreignApproval->id);
});

// ---- Transiciones: técnico ----

test('approveTechnical aprueba desde PENDING sin restricciones', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")
        ->assertOk()
        ->assertJsonPath('treatment_approval.technical_status', 'APPROVED');

    expect($approval->fresh()->technical_approved_by)->toBe($actor->id);
    expect(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED')->exists())->toBeTrue();
});

// `RESTRICTED` se RETIRÓ el 2026-08-18 (decisión del usuario, pendiente de
// consultar con stakeholders). Antes este mismo cuerpo producía RESTRICTED, y
// ese estado no contaba como tratamiento viable en media plataforma: escribir
// una condición de servicio dejaba el residuo en un callejón sin salida.
//
// Aprobar es aprobar. Las restricciones siguen siendo un TÉRMINO editable de la
// evaluación (`update()`), no un desenlace distinto de la aprobación.
test('approveTechnical aprueba aunque el body traiga restrictions: ya no existe RESTRICTED', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical", [
        'restrictions' => 'Solo en horario diurno',
    ])->assertOk()->assertJsonPath('treatment_approval.technical_status', 'APPROVED');
});

// La contrapartida de retirarlo: una evaluación que quedó en RESTRICTED (dato
// heredado, ya no producible) NO cuenta como técnicamente completa. Antes se
// probaba con approve-final; spec 008 (FR-006) retiró ese paso, así que se
// prueba sobre la regla de viabilidad que lo reemplaza (R3).
test('spec 008 R3: una evaluación heredada en RESTRICTED no es técnicamente completa ni hace viable el residuo', function () {
    [$approval, $waste] = evaluableApproval(Waste::STATUS_CLASSIFIED);
    $approval->forceFill(['technical_status' => 'RESTRICTED'])->save();

    expect($approval->fresh()->isTechnicallyComplete())->toBeFalse()
        ->and($waste->fresh()->hasViableTreatment())->toBeFalse()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

test('approveTechnical rechaza si el estado técnico NO es PENDING', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'technical_status' => 'APPROVED']);

    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")
        ->assertUnprocessable()->assertJsonValidationErrors('technical_status');
});

test('rejectTechnical exige technical_notes y pasa a REJECTED', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-technical")
        ->assertUnprocessable()->assertJsonValidationErrors('technical_notes');

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-technical", [
        'technical_notes' => 'No cumple con la ficha técnica requerida.',
    ])->assertOk()->assertJsonPath('treatment_approval.technical_status', 'REJECTED');
});

test('el dueño del residuo NO puede evaluar (approve/reject técnico) -- solo el Gestor', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'waste_id' => $waste->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $generatorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")->assertForbidden();
});

// ---- Transiciones: comercial ----

// Spec 008 (FR-009): el precio unitario es opcional para aprobar lo
// comercial. Antes este test exigía el 422 por `unit_price`.
test('spec 008 FR-009: approveCommercial sin precio unitario se acepta', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'unit_price' => null]);

    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-commercial")
        ->assertOk()->assertJsonPath('treatment_approval.commercial_status', 'APPROVED');
});

// Spec 008 (FR-011, decisión del usuario): lo comercial lo ejecuta quien tiene
// el permiso de APROBAR; el de evaluar ya no alcanza.
test('spec 008 FR-011: las acciones comerciales del Gestor exigen el permiso de aprobar', function (string $action) {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.evaluate', 'treatment_approvals.update'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/{$action}", ['commercial_notes' => 'x'])
        ->assertForbidden();
})->with(['quote', 'negotiate', 'approve-commercial', 'reject-commercial', 'cancel']);

test('spec 008 FR-010 / SC-003: ningún cambio comercial del Gestor modifica un residuo Aprobado', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_APPROVED);
    $approval->forceFill(['technical_status' => 'APPROVED'])->save();
    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-commercial", ['commercial_notes' => 'No.'])->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/cancel")->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and($waste->fresh()->hasViableTreatment())->toBeTrue();
});

test('spec 008 FR-010: lo comercial del Gestor no cambia un residuo En Revisión con la técnica pendiente', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_IN_REVIEW);
    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-commercial")->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

// Spec 008 (FR-011): permiso de aprobar (antes `evaluate`).
test('approveCommercial aprueba cuando unit_price ya está fijado', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'unit_price' => 500]);

    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-commercial")
        ->assertOk()->assertJsonPath('treatment_approval.commercial_status', 'APPROVED');

    expect($approval->fresh()->commercial_approved_by)->toBe($actor->id);
});

// Spec 008 (FR-011): permiso de aprobar (antes `evaluate`).
test('quote pasa de DRAFT a QUOTED; negotiate a NEGOTIATING; cancel a CANCELLED', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);

    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/quote")
        ->assertOk()->assertJsonPath('treatment_approval.commercial_status', 'QUOTED');

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/negotiate")
        ->assertOk()->assertJsonPath('treatment_approval.commercial_status', 'NEGOTIATING');

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/cancel")
        ->assertOk()->assertJsonPath('treatment_approval.commercial_status', 'CANCELLED');
});

// Spec 008 (FR-011): permiso de aprobar (antes `evaluate`).
test('transiciones comerciales rechazan operar sobre un estado final (APPROVED/REJECTED/CANCELLED)', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'commercial_status' => 'CANCELLED']);

    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/negotiate")
        ->assertUnprocessable()->assertJsonValidationErrors('commercial_status');

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/cancel")
        ->assertUnprocessable()->assertJsonValidationErrors('commercial_status');
});

// ---- Waste::hasViableTreatment() / scopeWithViableTreatment() ----

// El eje COMERCIAL dejó de exigirse (2026-08-14): se resuelve fuera de la
// plataforma y no debe bloquear. Este test antes fijaba lo contrario -- que
// con el eje técnico aprobado NO bastaba.
test('Waste::hasViableTreatment() basta con el eje TÉCNICO aprobado', function () {
    $waste = Waste::factory()->create();

    expect($waste->hasViableTreatment())->toBeFalse();

    WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id,
        'technical_status' => 'PENDING',
        'commercial_status' => 'DRAFT',
    ]);

    expect($waste->fresh()->hasViableTreatment())->toBeFalse();

    WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'DRAFT',
    ]);

    $waste->refresh();
    expect($waste->hasViableTreatment())->toBeTrue();

    $viableIds = Waste::query()->withViableTreatment()->pluck('id');
    expect($viableIds)->toContain($waste->id);
});

test('Waste::hasViableTreatment() es falso si la aprobación viable está INACTIVA', function () {
    $waste = Waste::factory()->create();

    WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'APPROVED',
        'is_active' => false,
    ]);

    expect($waste->hasViableTreatment())->toBeFalse();
});

// ---- Preaprobación automática ----

// El eje COMERCIAL dejo de exigirse (Fase 3, 2026-08-15): se resuelve fuera
// de la plataforma. Antes este test fijaba que hacian falta AMBOS ejes.
test('preapprovedMatches encuentra un match si comparte corriente y tiene el eje TECNICO aprobado', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    $stream = WasteStream::factory()->create();
    WasteStreamAssignment::factory()->create(['waste_id' => $waste->id, 'waste_stream_id' => $stream->id]);

    $preapprovedType = WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);

    $gestor = gestorOrganization();
    // Spec 004 (FR-001): desde 2026-11-04 solo se ofrecen preaprobados de
    // Gestores con relación comercial activa. La relación se crea para que el
    // test siga probando lo mismo que antes (corriente compartida + técnico).
    linkGeneratorToGestor($generatorOrganization, $gestor);
    $sourceWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    WasteStreamAssignment::factory()->create(['waste_id' => $sourceWaste->id, 'waste_stream_id' => $stream->id]);

    $viableMatch = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $sourceWaste->id,
    ]);

    // Residuo preaprobado SIN corriente compartida -- NO debe aparecer.
    $unrelatedWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestor->id, 'waste_id' => $unrelatedWaste->id]);

    // Comparte corriente y tiene el eje tecnico aprobado, aunque el comercial
    // siga en borrador -- SI debe aparecer.
    $commercialDraftWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    WasteStreamAssignment::factory()->create(['waste_id' => $commercialDraftWaste->id, 'waste_stream_id' => $stream->id]);
    $commercialDraftMatch = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $commercialDraftWaste->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'DRAFT',
    ]);

    // Comparte corriente pero SIN aprobacion tecnica -- NO debe aparecer.
    $pendingWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    WasteStreamAssignment::factory()->create(['waste_id' => $pendingWaste->id, 'waste_stream_id' => $stream->id]);
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $pendingWaste->id,
        'technical_status' => 'PENDING',
        'commercial_status' => 'DRAFT',
    ]);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generatorOrganization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")->assertOk();

    $matchIds = collect($response->json('matches'))->pluck('treatment_approval_id');
    expect($matchIds->all())->toEqualCanonicalizing([$viableMatch->id, $commercialDraftMatch->id]);
});

// Antes la copia nacia PENDING y no heredaba nada, lo que vaciaba el sentido
// del preaprobado: el Generador copiaba la caracterizacion pero volvia a
// esperar la evaluacion que el Gestor YA habia resuelto (Fase 3, 2026-08-15).
//
// Spec 004 (research D3, 2026-11-04): la herencia INMEDIATA solo aplica a un
// residuo ya declarado (caso del detalle, DEC/REV). Antes este test usaba un
// Borrador y esperaba CLS: era justamente el defecto 2 de research.md (saltar
// las validaciones de la declaración). Mismo sentido, ahora desde DEC; el
// caso BR tiene su propio test más abajo. Se crea además la relación
// comercial activa (FR-001).
test('spec 008 T013: usePreapprovedMatch sobre un residuo declarado HEREDA la aprobación técnica y lo deja Aprobado', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id, 'status' => Waste::STATUS_DECLARED]);
    $stream = WasteStream::factory()->create();
    WasteStreamAssignment::factory()->create(['waste_id' => $waste->id, 'waste_stream_id' => $stream->id]);

    $preapprovedType = WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generatorOrganization, $gestor);
    $sourceWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    WasteStreamAssignment::factory()->create(['waste_id' => $sourceWaste->id, 'waste_stream_id' => $stream->id]);

    $sourceApproval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $sourceWaste->id,
        'unit_price' => 999.99,
        'restrictions' => 'Máximo 500kg/mes',
    ]);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generatorOrganization->id);

    $response = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$sourceApproval->id}/use")
        ->assertCreated();

    $response->assertJsonPath('inherited', true)
        ->assertJsonPath('treatment_approval.technical_status', 'APPROVED')
        // El eje comercial NO se hereda: se resuelve fuera de la plataforma.
        ->assertJsonPath('treatment_approval.commercial_status', 'DRAFT')
        ->assertJsonPath('treatment_approval.organization_id', $gestor->id)
        ->assertJsonPath('treatment_approval.waste_id', $waste->id)
        ->assertJsonPath('treatment_approval.restrictions', 'Máximo 500kg/mes');

    expect((float) $response->json('treatment_approval.unit_price'))->toBe(999.99);
    expect($waste->fresh()->is_preapproved)->toBeTrue();
    expect($waste->fresh()->preapproved_by_organization_id)->toBe($gestor->id);

    // Spec 008 (edge case "herencia desde un preaprobado", T013): la herencia
    // crea una evaluación directa con la técnica aprobada, así que el residuo
    // queda APROBADO. Antes quedaba Clasificado esperando "Aprobar Residuo".
    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);

    // La decisión técnica es del GESTOR, no del Generador que usa la plantilla.
    $newApproval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->firstOrFail();
    expect($newApproval->technical_approved_by)->toBe($sourceApproval->technical_approved_by);

    // La fila FUENTE (ya aprobada) NO se modifica.
    expect($sourceApproval->fresh()->technical_status)->toBe('APPROVED');
});

// Spec 004: antes la fixture era una aprobación de un residuo cualquiera, sin
// relación comercial; hoy eso responde 404 (FR-005, test propio más abajo).
// Para seguir probando el rechazo por "no comparte corriente/UN", el
// preaprobado ahora es visible (relación activa) pero no coincide.
test('usePreapprovedMatch rechaza un approvalId que NO es un match preaprobado real para este residuo', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generatorOrganization->id]);
    WasteStreamAssignment::factory()->create(['waste_id' => $waste->id, 'waste_stream_id' => WasteStream::factory()->create()->id]);

    // Preaprobado visible, pero SIN corriente compartida.
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generatorOrganization, $gestor);
    $unrelatedApproval = visiblePreapprovedApproval($gestor, WasteStream::factory()->create());

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generatorOrganization->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$unrelatedApproval->id}/use")
        ->assertUnprocessable();
});

// ---- Spec 004 — visibilidad de preaprobados (US1, FR-001..FR-005, FR-017) ----

function linkGeneratorToGestor(Organization $generator, Organization $gestor): GeneratorGestorRelationship
{
    return GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
    ]);
}

/**
 * Preaprobado de `$gestor` clasificado con `$stream`, con evaluación técnica
 * APPROVED y activa sobre un tratamiento de sede del mismo Gestor.
 */
function visiblePreapprovedApproval(Organization $gestor, WasteStream $stream, array $approvalAttributes = []): WasteTreatmentApproval
{
    $preapprovedType = WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
    $sourceWaste = Waste::factory()->create(['organization_id' => $gestor->id, 'waste_type_id' => $preapprovedType->id]);
    WasteStreamAssignment::factory()->create(['waste_id' => $sourceWaste->id, 'waste_stream_id' => $stream->id]);

    return WasteTreatmentApproval::factory()->create(array_merge([
        'organization_id' => $gestor->id,
        'waste_id' => $sourceWaste->id,
        'branch_treatment_id' => BranchTreatment::factory()->create(['organization_id' => $gestor->id])->id,
        'technical_status' => 'APPROVED',
        'technical_approved_at' => now()->subDays(3),
        'technical_approved_by' => User::factory()->create(['tenant_organization_id' => $gestor->id])->id,
        'is_active' => true,
    ], $approvalAttributes));
}

/**
 * @return array{generator: Organization, waste: Waste, stream: WasteStream}
 */
function generatorWasteWithStream(string $status = Waste::STATUS_DRAFT): array
{
    $generator = Organization::factory()->create();
    $stream = WasteStream::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => $status]);
    WasteStreamAssignment::factory()->create(['waste_id' => $waste->id, 'waste_stream_id' => $stream->id]);

    return ['generator' => $generator, 'waste' => $waste, 'stream' => $stream];
}

test('FR-001/FR-017: preapproved-matches solo devuelve preaprobados de Gestores con relación activa, directa o vía Subgestor', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();

    $directGestor = gestorOrganization();
    linkGeneratorToGestor($generator, $directGestor);
    $direct = visiblePreapprovedApproval($directGestor, $stream);

    $subgestor = Organization::factory()->create();
    $chainGestor = gestorOrganization();
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $chainGestor->id]);
    $viaSubgestor = visiblePreapprovedApproval($chainGestor, $stream);

    // Mismo corriente, Gestor sin relación: hoy se filtraba (la exposición que se cierra).
    visiblePreapprovedApproval(gestorOrganization(), $stream);

    // Relación existente pero revocada.
    $revokedGestor = gestorOrganization();
    GeneratorGestorRelationship::factory()->revoked()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $revokedGestor->id]);
    visiblePreapprovedApproval($revokedGestor, $stream);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update'], $generator->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")->assertOk();

    expect(collect($response->json('matches'))->pluck('treatment_approval_id')->all())->toEqualCanonicalizing([$direct->id, $viaSubgestor->id]);
});

test('FR-002: preapproved-matches se calcula con las relaciones del Generador dueño, aunque consulte personal de EcoLink', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $linked = gestorOrganization();
    linkGeneratorToGestor($generator, $linked);
    $visible = visiblePreapprovedApproval($linked, $stream);
    visiblePreapprovedApproval(gestorOrganization(), $stream);

    $staff = treatmentApprovalPlatformStaffActor(['wastes.read', 'wastes.update']);

    $response = $this->actingAs($staff)->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")->assertOk();

    expect(collect($response->json('matches'))->pluck('treatment_approval_id')->all())->toBe([$visible->id]);
});

// Hallazgo A1 (especialista-seguridad, 2026-11-04): `view` deja pasar a los
// Gestores/Subgestores vinculados una vez declarado el residuo. Antes este
// test fijaba que el Gestor vinculado veía los preaprobados visibles para el
// Generador -- incluidos los de sus competidores, con precios y notas. Ahora
// quien no puede editar el residuo (y por tanto tampoco "usar" la sugerencia)
// recibe `[]`, sin 403 para no romper el detalle que lo consume.
test('A1: un Gestor o Subgestor vinculado que solo puede ver el residuo recibe [] en preapproved-matches', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream(Waste::STATUS_DECLARED);

    $actorGestor = gestorOrganization();
    linkGeneratorToGestor($generator, $actorGestor);
    visiblePreapprovedApproval($actorGestor, $stream);
    // Competidor del actor, también vinculado al Generador.
    $competitor = gestorOrganization();
    linkGeneratorToGestor($generator, $competitor);
    visiblePreapprovedApproval($competitor, $stream);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $actorGestor->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")
        ->assertOk()
        ->assertExactJson(['matches' => []]);

    $subgestor = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id]);

    $this->actingAs(treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $subgestor->id))
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")
        ->assertOk()
        ->assertExactJson(['matches' => []]);
});

test('A1: preapproved-matches proyecta la forma del catálogo, sin precios ni notas internas del Gestor', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream, [
        'unit_price' => 98765.43,
        'commercial_notes' => 'Nota comercial interna',
        'technical_notes' => 'Nota técnica interna',
        'detailed_notes' => 'Nota detallada interna',
        'restrictions' => 'Restricción interna',
    ]);

    $response = $this->actingAs(treatmentApprovalActor(['wastes.read', 'wastes.update'], $generator->id))
        ->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")
        ->assertOk()
        ->assertJsonPath('matches.0.treatment_approval_id', $source->id)
        ->assertJsonPath('matches.0.preapproved_waste.id', $source->waste_id)
        ->assertJsonPath('matches.0.organization.id', $gestor->id)
        ->assertJsonPath('matches.0.branch_treatment.id', $source->branch_treatment_id)
        ->assertJsonStructure(['matches' => [[
            'treatment_approval_id',
            'preapproved_waste' => ['id', 'name', 'description', 'waste_streams', 'un_codes', 'hazard_characteristics', 'has_sds'],
            'organization' => ['id', 'legal_name'],
            'branch_treatment' => ['id', 'treatment' => ['id', 'name'], 'branch' => ['id', 'name']],
        ]]]);

    $body = json_encode($response->json());
    foreach (['unit_price', 'currency', 'commercial_notes', 'technical_notes', 'detailed_notes', 'restrictions', 'metadata', 'technical_approved_by', '98765', 'interna'] as $forbidden) {
        expect($body)->not->toContain($forbidden);
    }
});

test('FR-005: use con un preaprobado no visible responde 404 indistinguible de un id inexistente', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    // Coincide por corriente y está técnicamente aprobado, pero su Gestor no tiene relación.
    $hidden = visiblePreapprovedApproval(gestorOrganization(), $stream);
    $missingId = WasteTreatmentApproval::query()->max('id') + 1000;

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $hiddenResponse = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$hidden->id}/use")
        ->assertNotFound();
    $missingResponse = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$missingId}/use")
        ->assertNotFound();

    // Mismo cuerpo salvo el id pedido, que el cliente ya conoce. Se compara
    // `message` (lo único que sale con APP_DEBUG=false); la traza de debug
    // de los tests difiere por la línea donde se lanzó.
    expect(str_replace((string) $hidden->id, 'ID', $hiddenResponse->json('message')))
        ->toBe(str_replace((string) $missingId, 'ID', $missingResponse->json('message')))
        ->and($hiddenResponse->json('exception'))->toBe($missingResponse->json('exception'));
    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse()
        ->and($waste->fresh()->preapproved_source_approval_id)->toBeNull();
});

test('FR-005: use con una evaluación inactiva o no aprobada de un Gestor visible también responde 404', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $inactive = visiblePreapprovedApproval($gestor, $stream, ['is_active' => false]);
    $pending = visiblePreapprovedApproval($gestor, $stream, ['technical_status' => 'PENDING']);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$inactive->id}/use")->assertNotFound();
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$pending->id}/use")->assertNotFound();
});

// ---- Spec 004 — sugerencia pasiva: herencia diferida a la declaración (US4) ----

test('FR-017b: use sobre un Borrador solo fija el origen SUGGESTION, sin crear evaluación ni cambiar el estado', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")
        ->assertOk()
        ->assertJsonPath('inherited', false)
        ->assertJsonPath('waste.id', $waste->id)
        ->assertJsonPath('waste.status', Waste::STATUS_DRAFT)
        ->assertJsonPath('waste.preapproved_source_approval_id', $source->id)
        ->assertJsonPath('waste.preapproved_source_mode', Waste::PREAPPROVED_SOURCE_SUGGESTION);

    $fresh = $waste->fresh();
    expect($fresh->status)->toBe(Waste::STATUS_DRAFT)
        ->and($fresh->is_preapproved)->toBeFalse()
        ->and($fresh->preapproved_by_organization_id)->toBeNull()
        ->and($fresh->isClassificationLocked())->toBeFalse()
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();

    // FR-019 / research D8.
    $log = SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_SOURCE_SET')->sole();
    expect($log->metadata)->toMatchArray([
        'waste_id' => $waste->id,
        'mode' => Waste::PREAPPROVED_SOURCE_SUGGESTION,
        'source_approval_id' => $source->id,
        'source_waste_id' => $source->waste_id,
    ]);
});

test('use sobre un residuo En Revisión hereda en el momento y responde 201 (caso del detalle)', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream(Waste::STATUS_IN_REVIEW);
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")
        ->assertCreated()
        ->assertJsonPath('inherited', true)
        ->assertJsonPath('treatment_approval.technical_status', 'APPROVED')
        ->assertJsonPath('treatment_approval.branch_treatment_id', $source->branch_treatment_id);

    $inherited = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole();
    // Spec 008 (T013): antes Clasificado; la herencia directa deja Aprobado.
    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and($inherited->technical_approved_by)->toBe($source->technical_approved_by)
        ->and($inherited->technical_approved_at->toIso8601String())->toBe($source->technical_approved_at->toIso8601String())
        ->and(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_MATCH_USED')->where('metadata->waste_id', $waste->id)->exists())->toBeTrue();
});

test('FR-012: use responde 422 si el residuo ya tiene una evaluación activa del mismo tratamiento de sede', function (string $status) {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream($status);
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'branch_treatment_id' => $source->branch_treatment_id,
        'is_active' => true,
    ]);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch_treatment_id');

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->count())->toBe(1)
        ->and($waste->fresh()->preapproved_source_approval_id)->toBeNull();
})->with([Waste::STATUS_DRAFT, Waste::STATUS_DECLARED]);

// FR-008/FR-018: usar una sugerencia sobre un residuo TEMPLATE lo pasaría a
// SUGGESTION y desbloquearía su clasificación fija. El modo se fija con
// forceFill para aislar el endpoint de la sugerencia.
test('FR-008: use responde 422 sobre un residuo con clasificación fija (TEMPLATE) y no cambia su origen', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $template = visiblePreapprovedApproval($gestor, $stream);
    $suggestion = visiblePreapprovedApproval($gestor, $stream);
    $waste->forceFill(['preapproved_source_approval_id' => $template->id, 'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE])->save();

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$suggestion->id}/use")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('treatment_approval_id');

    expect($waste->fresh()->preapproved_source_approval_id)->toBe($template->id)
        ->and($waste->fresh()->preapproved_source_mode)->toBe(Waste::PREAPPROVED_SOURCE_TEMPLATE);
});

test('FR-018: preapproved-matches devuelve [] para un residuo armado desde un preaprobado (TEMPLATE)', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $template = visiblePreapprovedApproval($gestor, $stream);
    visiblePreapprovedApproval($gestor, $stream);
    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update'], $generator->id);

    // Control: con SUGGESTION la sugerencia sigue apareciendo.
    $waste->forceFill(['preapproved_source_approval_id' => $template->id, 'preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_SUGGESTION])->save();
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")
        ->assertOk()
        ->assertJsonCount(2, 'matches');

    $waste->forceFill(['preapproved_source_mode' => Waste::PREAPPROVED_SOURCE_TEMPLATE])->save();
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/preapproved-matches")
        ->assertOk()
        ->assertExactJson(['matches' => []]);
});

// ---- Hallazgos B2/B5 de especialista-seguridad (2026-11-04) ----

test('B2/FR-005: use responde con el mismo mensaje literal para no visible e inexistente, aunque el id lleve ceros a la izquierda', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $hidden = visiblePreapprovedApproval(gestorOrganization(), $stream);
    $missingId = WasteTreatmentApproval::query()->max('id') + 1000;
    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $hiddenMessage = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/00{$hidden->id}/use")
        ->assertNotFound()->json('message');
    $missingMessage = $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/00{$missingId}/use")
        ->assertNotFound()->json('message');

    expect($missingMessage)->toBe('No query results for model [App\\Models\\WasteTreatmentApproval] 00'.$missingId)
        ->and($hiddenMessage)->toBe('No query results for model [App\\Models\\WasteTreatmentApproval] 00'.$hidden->id);
});

test('B2: use con un id no numérico responde 404', function () {
    ['generator' => $generator, 'waste' => $waste] = generatorWasteWithStream();
    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/abc/use")->assertNotFound();
    $this->actingAs($actor)->getJson('/api/admin/wastes/abc/preapproved-matches')->assertNotFound();
});

test('B5: el 404 de visibilidad de use queda auditado como WASTE_PREAPPROVED_ACCESS_DENIED y aparece en la actividad del residuo', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $hidden = visiblePreapprovedApproval(gestorOrganization(), $stream);
    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create', 'audit.read'], $generator->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$hidden->id}/use")->assertNotFound();

    $log = SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_ACCESS_DENIED')->sole();
    expect($log->result)->toBe('FAILURE')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->metadata)->toMatchArray([
            'waste_id' => $waste->id,
            'organization_id' => $generator->id,
            'treatment_approval_id' => $hidden->id,
        ]);

    $events = collect($this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity")->assertOk()->json('data'))->pluck('event_type');
    expect($events)->toContain('WASTE_PREAPPROVED_ACCESS_DENIED');
});

test('B5: el log WASTE_PREAPPROVED_SOURCE_SET del camino SUGGESTION incluye la organización del residuo', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream();
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);

    $this->actingAs(treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")
        ->assertOk();

    expect(SecurityLog::query()->where('event_type', 'WASTE_PREAPPROVED_SOURCE_SET')->sole()->metadata)
        ->toMatchArray(['organization_id' => $generator->id]);
});

// ---- /code-review (2026-11-04): un residuo PREAPPROVED solo se modifica por
// PreapprovedWasteController. El cierre vive en WastePolicy (update y las
// demás habilidades de escritura) para cubrir cualquier controlador. ----

/**
 * Preaprobado de un Gestor, en CLS y con corriente, más un preaprobado
 * VISIBLE para esa misma organización (de otro Gestor vinculado) que comparte
 * la corriente: todo lo que haría falta para "usar" una sugerencia sobre él.
 *
 * @return array{owner: Organization, preapproved: Waste, source: WasteTreatmentApproval}
 */
function preapprovedAsTarget(): array
{
    $owner = gestorOrganization();
    $stream = WasteStream::factory()->create();
    $preapprovedType = WasteType::query()->firstOrCreate(['code' => 'PREAPPROVED'], ['name' => 'Preaprobado', 'is_system' => true, 'is_active' => true]);
    $preapproved = Waste::factory()->create(['organization_id' => $owner->id, 'waste_type_id' => $preapprovedType->id, 'status' => Waste::STATUS_CLASSIFIED]);
    WasteStreamAssignment::factory()->create(['waste_id' => $preapproved->id, 'waste_stream_id' => $stream->id]);

    $otherGestor = gestorOrganization();
    linkGeneratorToGestor($owner, $otherGestor);

    return ['owner' => $owner, 'preapproved' => $preapproved, 'source' => visiblePreapprovedApproval($otherGestor, $stream)];
}

test('WastePolicy: use y storeForWaste sobre un residuo PREAPPROVED responden 403 y no crean evaluación', function () {
    ['owner' => $owner, 'preapproved' => $preapproved, 'source' => $source] = preapprovedAsTarget();
    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $owner->id);
    $before = WasteTreatmentApproval::query()->where('waste_id', $preapproved->id)->count();

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$preapproved->id}/preapproved-matches/{$source->id}/use")
        ->assertForbidden();

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$preapproved->id}/treatment-approvals", ['branch_treatment_id' => $source->branch_treatment_id])
        ->assertForbidden();

    $this->actingAs($actor)
        ->getJson("/api/admin/wastes/{$preapproved->id}/preapproved-matches")
        ->assertOk()
        ->assertExactJson(['matches' => []]);

    expect(WasteTreatmentApproval::query()->where('waste_id', $preapproved->id)->count())->toBe($before)
        ->and($preapproved->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

test('storeDelegatedForWaste sobre un residuo PREAPPROVED responde 403 y no crea evaluación', function () {
    ['preapproved' => $preapproved] = preapprovedAsTarget();
    $branchTreatment = branchTreatmentFor(gestorOrganizationWithMode(false));
    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated']);
    $actor->forceFill(['tenant_organization_id' => platformOrganizationId()])->save();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$preapproved->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
        'technical_notes' => 'Evaluado en su plataforma.',
    ])->assertForbidden();

    expect(WasteTreatmentApproval::query()->where('waste_id', $preapproved->id)->where('branch_treatment_id', $branchTreatment->id)->exists())->toBeFalse();
});

// /code-review punto 4: dos `use` simultáneos sobre un residuo ya declarado.
// Se simula que otra petición creó la evaluación del mismo tratamiento justo
// cuando esta abre su transacción (después del chequeo de duplicado inicial).
test('use fuera de Borrador relee el residuo con bloqueo y vuelve a chequear el duplicado dentro de la transacción', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream(Waste::STATUS_DECLARED);
    $gestor = gestorOrganization();
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);
    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id);

    $createdMeanwhile = false;
    Event::listen(TransactionBeginning::class, function () use ($waste, $source, &$createdMeanwhile) {
        if (! $createdMeanwhile) {
            $createdMeanwhile = true;
            WasteTreatmentApproval::factory()->create([
                'organization_id' => $source->organization_id,
                'waste_id' => $waste->id,
                'branch_treatment_id' => $source->branch_treatment_id,
                'is_active' => true,
            ]);
        }
    });

    $this->actingAs($actor)
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch_treatment_id');

    // La fila simulada nace dentro del savepoint de esta misma transacción
    // (el evento se emite ya abierta), así que el 422 también la revierte; lo
    // que importa es que no se creó la evaluación heredada.
    expect($createdMeanwhile)->toBeTrue()
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->where('metadata->preapproved_match_source_id', $source->id)->exists())->toBeFalse()
        ->and(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_PREAPPROVED_MATCH_USED')->exists())->toBeFalse()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

// ---- Exploración: GET /admin/branch-treatments/available ----

test('available() lista tratamientos ACTIVOS de organizaciones GESTOR SIN exponer campos sensibles', function () {
    $gestor = gestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $gestor->id]);
    $branchTreatment = BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => $branch->id,
        'environmental_license_number' => 'SECRETO-123',
        'observations' => 'Notas internas sensibles del Gestor',
    ]);

    $inactiveBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id, 'is_active' => false]);

    // Spec 006, T029b A2: la exploración de los tratamientos de todos los Gestores
    // (sin own_only ni delegated_only) queda solo para el personal de EcoLink.
    $actor = treatmentApprovalPlatformStaffActor();

    $response = $this->actingAs($actor)->getJson('/api/admin/branch-treatments/available')->assertOk();

    $items = collect($response->json('branch_treatments'));
    $item = $items->firstWhere('id', $branchTreatment->id);

    expect($item)->not->toBeNull();
    // `compatibility` (2026-08-18) es un dato DERIVADO de lo que el residuo ya
    // declara, no información interna del Gestor: no rompe el criterio de este
    // guardián (nunca licencia ambiental, observaciones ni datos operativos).
    expect(array_keys($item))->toEqualCanonicalizing(['id', 'treatment_name', 'organization_name', 'branch_name', 'max_capacity', 'capacity_unit', 'compatibility']);
    expect($items->pluck('id'))->not->toContain($inactiveBranchTreatment->id);
});

test('available() excluye tratamientos de organizaciones que NO son GESTOR', function () {
    $nonGestorOrganization = Organization::factory()->create();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $nonGestorOrganization->id]);

    // Spec 006, T029b A2: la exploración de los tratamientos de todos los Gestores
    // (sin own_only ni delegated_only) queda solo para el personal de EcoLink.
    $actor = treatmentApprovalPlatformStaffActor();

    $response = $this->actingAs($actor)->getJson('/api/admin/branch-treatments/available')->assertOk();

    expect(collect($response->json('branch_treatments'))->pluck('id'))->not->toContain($branchTreatment->id);
});

// ---- Compatibilidad por corriente/UN: SUGIERE, no restringe (2026-08-18) ----
//
// Hasta hoy `available()` EXCLUÍA lo que no coincidía. Como el selector de la
// UI es la única vía para elegir, ese filtro -- pensado como ayuda -- se
// comportaba como una regla que el backend nunca tuvo: ninguna validación de
// este controller mira corrientes ni códigos UN, así que la misma asignación
// pasaba por API y era imposible por pantalla. Decisión del usuario: mostrar
// todo, clasificado y ordenado.

test('available() clasifica por corriente en vez de esconder lo que no coincide', function () {
    $gestor = gestorOrganization();
    $matchingStream = WasteStream::factory()->create();
    $otherStream = WasteStream::factory()->create();

    $matchingBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);
    $matchingBranchTreatment->allowedWasteStreams()->sync([$matchingStream->id]);

    $nonMatchingBranchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);
    $nonMatchingBranchTreatment->allowedWasteStreams()->sync([$otherStream->id]);

    // Spec 006, T029b A2: la exploración de los tratamientos de todos los Gestores
    // (sin own_only ni delegated_only) queda solo para el personal de EcoLink.
    $actor = treatmentApprovalPlatformStaffActor();

    $rows = collect($this->actingAs($actor)
        ->getJson("/api/admin/branch-treatments/available?waste_stream_ids[]={$matchingStream->id}")
        ->assertOk()
        ->json('branch_treatments'))->keyBy('id');

    // Los DOS siguen presentes -- antes el segundo desaparecía.
    expect($rows->keys())->toContain($matchingBranchTreatment->id)->toContain($nonMatchingBranchTreatment->id)
        ->and($rows[$matchingBranchTreatment->id]['compatibility'])->toBe('match')
        ->and($rows[$nonMatchingBranchTreatment->id]['compatibility'])->toBe('mismatch');
});

// El peor borde del filtro anterior: usaba `whereHas`, que exige AL MENOS UNA
// coincidencia, así que un tratamiento sin catálogo configurado desaparecía
// para todo residuo que declarara corriente. No declarar nada es "sin
// restricción", no "no sirve para nada".
test('available() trata un tratamiento SIN catálogo como sin restricción, no como incompatible', function () {
    $gestor = gestorOrganization();
    $stream = WasteStream::factory()->create();
    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    // Spec 006, T029b A2: la exploración de los tratamientos de todos los Gestores
    // (sin own_only ni delegated_only) queda solo para el personal de EcoLink.
    $actor = treatmentApprovalPlatformStaffActor();

    $rows = collect($this->actingAs($actor)
        ->getJson("/api/admin/branch-treatments/available?waste_stream_ids[]={$stream->id}")
        ->assertOk()
        ->json('branch_treatments'))->keyBy('id');

    expect($rows->keys())->toContain($branchTreatment->id)
        ->and($rows[$branchTreatment->id]['compatibility'])->toBe('unrestricted');
});

// El orden ES la sugerencia, ahora que no se esconde nada.
test('available() devuelve primero los compatibles y de últimos los que no coinciden', function () {
    $gestor = gestorOrganization();
    $matchingStream = WasteStream::factory()->create();
    $otherStream = WasteStream::factory()->create();

    $mismatch = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);
    $mismatch->allowedWasteStreams()->sync([$otherStream->id]);

    $unrestricted = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);

    $match = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);
    $match->allowedWasteStreams()->sync([$matchingStream->id]);

    // Spec 006, T029b A2: la exploración de los tratamientos de todos los Gestores
    // (sin own_only ni delegated_only) queda solo para el personal de EcoLink.
    $actor = treatmentApprovalPlatformStaffActor();

    $orden = collect($this->actingAs($actor)
        ->getJson("/api/admin/branch-treatments/available?waste_stream_ids[]={$matchingStream->id}")
        ->assertOk()
        ->json('branch_treatments'))->pluck('compatibility')->all();

    expect($orden)->toBe(['match', 'unrestricted', 'mismatch']);
});

// Se juzga solo sobre los ejes donde AMBOS lados declararon algo: el
// tratamiento declara corrientes pero no códigos UN, así que el eje UN queda
// abierto y no debe penalizarlo.
test('available() no penaliza el eje que el tratamiento dejó abierto', function () {
    $gestor = gestorOrganization();
    $stream = WasteStream::factory()->create();
    $unCode = UnCode::factory()->create();

    $branchTreatment = BranchTreatment::factory()->create(['organization_id' => $gestor->id]);
    $branchTreatment->allowedWasteStreams()->sync([$stream->id]);

    // Spec 006, T029b A2: la exploración de los tratamientos de todos los Gestores
    // (sin own_only ni delegated_only) queda solo para el personal de EcoLink.
    $actor = treatmentApprovalPlatformStaffActor();

    $rows = collect($this->actingAs($actor)
        ->getJson("/api/admin/branch-treatments/available?waste_stream_ids[]={$stream->id}&un_code_ids[]={$unCode->id}")
        ->assertOk()
        ->json('branch_treatments'))->keyBy('id');

    expect($rows[$branchTreatment->id]['compatibility'])->toBe('match');
});

// ---- Motor de Workflow: personalización por organización (item 17/D-WF-01/D-WF-02) ----

/**
 * Clona el workflow BASE "RESPEL" (las 17 transiciones ya sembradas por
 * WorkflowSeeder, todas autorizadas para ADMINISTRADOR) hacia un workflow
 * PROPIO de `$organization`, y le agrega 2 transiciones EXTRA que el base no
 * tiene: `TECH_PENDING -> TECH_UNDER_REVIEW` y `TECH_UNDER_REVIEW ->
 * TECH_APPROVED` (usa el código `TECH_UNDER_REVIEW` ya sembrado por
 * RespelStatusSeeder pero sin ninguna transición viva hasta ahora). Enlaza
 * el workflow nuevo a `$organization` vía `workflow_service_bindings`
 * (`scope_type=organization`).
 *
 * Deliberado: se CLONAN las 17 transiciones del base (no se quita la
 * directa TECH_PENDING->TECH_APPROVED) -- el enunciado de la tarea pide una
 * transición "EXTRA", no un reemplazo, así que un WasteTreatmentApproval de
 * esta organización sigue aprobándose técnicamente IGUAL que antes vía
 * approveTechnical() (no regresiona); la personalización real que se prueba
 * es que el camino adicional YA EXISTE y es resoluble en el motor -- no hay
 * todavía un endpoint que lo RECORRA (eso depende del futuro
 * WorkflowController de administración, explícitamente fuera de alcance de
 * esta tarea).
 */
function cloneRespelWorkflowWithUnderReviewStep(Organization $organization): Workflow
{
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    $baseVersion = Workflow::query()->where('code', 'RESPEL')->whereNull('tenant_organization_id')->firstOrFail()->currentVersion;

    $customWorkflow = Workflow::factory()->create([
        'tenant_organization_id' => $organization->id,
        'entity_type' => 'TREATMENT',
        'is_system' => false,
        'is_active' => true,
    ]);

    $customVersion = WorkflowVersion::factory()->published()->create(['workflow_id' => $customWorkflow->id]);
    $customWorkflow->forceFill(['current_version_id' => $customVersion->id])->save();

    $extraTransitions = [['TECH_PENDING', 'TECH_UNDER_REVIEW'], ['TECH_UNDER_REVIEW', 'TECH_APPROVED']];

    foreach ([...$baseVersion->transitions, ...collect($extraTransitions)->map(fn ($pair) => (object) ['from_status_code' => $pair[0], 'to_status_code' => $pair[1], 'is_automatic' => false, 'requires_approval' => false])] as $sourceTransition) {
        $transition = WorkflowTransition::query()->create([
            'workflow_version_id' => $customVersion->id,
            'from_status_code' => $sourceTransition->from_status_code,
            'to_status_code' => $sourceTransition->to_status_code,
            'is_automatic' => $sourceTransition->is_automatic,
            'requires_approval' => $sourceTransition->requires_approval,
        ]);

        WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition->id, 'role_id' => $administrador->id]);
    }

    WorkflowServiceBinding::query()->create([
        'workflow_id' => $customWorkflow->id,
        'scope_type' => 'organization',
        'scope_id' => $organization->id,
    ]);

    return $customWorkflow;
}

test('un Gestor con workflow personalizado tiene la transición extra TECH_PENDING->TECH_UNDER_REVIEW->TECH_APPROVED disponible, y otro Gestor SIN personalizar sigue usando el workflow base sin ese paso', function () {
    $customGestor = gestorOrganization();
    $customWorkflow = cloneRespelWorkflowWithUnderReviewStep($customGestor);

    // Organización GESTOR SIN ningún workflow_service_binding propio --
    // representa el caso "EcoTrata" del enunciado: sigue resolviendo al
    // workflow BASE, tal como antes de esta tarea.
    $unpersonalizedGestor = gestorOrganization();

    // (a) Resolución: la organización personalizada resuelve a SU workflow,
    // la organización sin personalizar cae al BASE (mismo Workflow::resolveFor()
    // ya probado en WorkflowResolverTest, aquí contra los códigos RESPEL reales).
    $resolvedForCustom = Workflow::resolveFor('TREATMENT', $customGestor->id);
    $resolvedForUnpersonalized = Workflow::resolveFor('TREATMENT', $unpersonalizedGestor->id);
    $baseWorkflow = Workflow::query()->where('code', 'RESPEL')->whereNull('tenant_organization_id')->firstOrFail();

    expect($resolvedForCustom->id)->toBe($customWorkflow->id)
        ->and($resolvedForCustom->id)->not->toBe($baseWorkflow->id)
        ->and($resolvedForUnpersonalized->id)->toBe($baseWorkflow->id);

    // (b) La transición extra SÍ existe (y es resoluble) en el workflow del
    // Gestor personalizado...
    $customVersion = $resolvedForCustom->currentVersion;
    expect($customVersion->transitions()->where('from_status_code', 'TECH_PENDING')->where('to_status_code', 'TECH_UNDER_REVIEW')->exists())->toBeTrue()
        ->and($customVersion->transitions()->where('from_status_code', 'TECH_UNDER_REVIEW')->where('to_status_code', 'TECH_APPROVED')->exists())->toBeTrue();

    // ...pero NO existe en el workflow BASE que sigue usando el Gestor sin
    // personalizar -- "tal como antes" (RN del enunciado de la tarea).
    $baseVersion = $baseWorkflow->currentVersion;
    expect($baseVersion->transitions()->where('from_status_code', 'TECH_PENDING')->where('to_status_code', 'TECH_UNDER_REVIEW')->exists())->toBeFalse()
        ->and($baseVersion->transitions()->where('from_status_code', 'TECH_UNDER_REVIEW')->where('to_status_code', 'TECH_APPROVED')->exists())->toBeFalse();

    // (c) De punta a punta contra el controller REAL: approveTechnical()
    // sigue funcionando IGUAL para AMBOS Gestores (la transición directa
    // TECH_PENDING->TECH_APPROVED se preservó en el clon) -- la
    // personalización agrega un camino nuevo, no rompe el existente.
    $customApproval = WasteTreatmentApproval::factory()->create(['organization_id' => $customGestor->id]);
    $unpersonalizedApproval = WasteTreatmentApproval::factory()->create(['organization_id' => $unpersonalizedGestor->id]);

    $actorForCustom = treatmentApprovalActor(['treatment_approvals.evaluate'], $customGestor->id);
    $actorForUnpersonalized = treatmentApprovalActor(['treatment_approvals.evaluate'], $unpersonalizedGestor->id);

    // (c1) El workflow BASE ya no restringe por rol (2026-08-14): basta el
    // permiso. Antes esta llamada exigía además el rol ADMINISTRADOR, y por
    // eso un TECNICO_AMBIENTAL con el permiso recibía 403 en producción.
    $this->actingAs($actorForUnpersonalized)->postJson("/api/admin/treatment-approvals/{$unpersonalizedApproval->id}/approve-technical")
        ->assertOk()->assertJsonPath('treatment_approval.technical_status', 'APPROVED');

    // (c2) La personalización por organización SÍ conserva la restricción por
    // rol: el clon ató sus transiciones a ADMINISTRADOR, así que el mismo
    // permiso que basta en el workflow base NO alcanza aquí. Es la
    // contrapartida de haber quitado esas filas del seeder -- la capacidad
    // sigue disponible para quien la configure, solo dejó de imponerse por
    // defecto.
    $this->actingAs($actorForCustom)->postJson("/api/admin/treatment-approvals/{$customApproval->id}/approve-technical")
        ->assertForbidden();

    UserRole::query()->create([
        'user_id' => $actorForCustom->id,
        'role_id' => Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail()->id,
        'is_active' => true,
    ]);

    $this->actingAs($actorForCustom)->postJson("/api/admin/treatment-approvals/{$customApproval->id}/approve-technical")
        ->assertOk()->assertJsonPath('treatment_approval.technical_status', 'APPROVED');
});

test('approveTechnical escribe un workflow_log con los códigos PREFIJADOS de la transición aplicada', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);
    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")->assertOk();

    $log = WorkflowLog::query()->where('process_type', 'TREATMENT')->where('process_id', $approval->id)->first();

    expect($log)->not->toBeNull()
        ->and($log->previous_status)->toBe('TECH_PENDING')
        ->and($log->new_status)->toBe('TECH_APPROVED')
        ->and($log->event_code)->toBe('WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED')
        ->and($log->user_id)->toBe($actor->id);
});

test('approveTechnical rechaza con 422 (workflow) cuando la transición NO existe en el workflow resuelto para esa organización', function () {
    // Workflow personalizado SIN ninguna transición sembrada (organización
    // "quitó" toda transición técnica) -- demuestra que el motor, no un
    // hardcode, es quien decide si la transición es válida.
    $emptyGestor = gestorOrganization();

    $emptyWorkflow = Workflow::factory()->create([
        'tenant_organization_id' => $emptyGestor->id,
        'entity_type' => 'TREATMENT',
        'is_system' => false,
        'is_active' => true,
    ]);
    $emptyVersion = WorkflowVersion::factory()->published()->create(['workflow_id' => $emptyWorkflow->id]);
    $emptyWorkflow->forceFill(['current_version_id' => $emptyVersion->id])->save();

    WorkflowServiceBinding::query()->create([
        'workflow_id' => $emptyWorkflow->id,
        'scope_type' => 'organization',
        'scope_id' => $emptyGestor->id,
    ]);

    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $emptyGestor->id]);
    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $emptyGestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")
        ->assertUnprocessable()->assertJsonValidationErrors('workflow');

    expect($approval->fresh()->technical_status)->toBe('PENDING');
});

// ---- Fix de seguridad (requisito 5, revisión especialista-seguridad sobre WorkflowController): ----
// workflow_logs.tenant_organization_id debe ser el de la ORGANIZACIÓN DUEÑA
// de la evaluación (treatmentApproval->organization_id, el Gestor), NUNCA el
// tenant del actor -- de lo contrario, cuando actúa platform staff (tenant
// distinto del Gestor) sobre la evaluación de un Gestor, el log queda
// atribuido al tenant PLATAFORMA en vez de al Gestor real dueño del proceso,
// rompiendo la trazabilidad multi-tenant del log.
test('approveTechnical registra workflow_logs.tenant_organization_id de la organización DUEÑA de la evaluación, no del tenant del actor', function () {
    $gestor = gestorOrganization();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);

    $platformActor = treatmentApprovalPlatformStaffActor(['treatment_approvals.evaluate']);

    $this->actingAs($platformActor)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")->assertOk();

    $log = WorkflowLog::query()->where('process_type', 'TREATMENT')->where('process_id', $approval->id)->firstOrFail();

    expect($log->tenant_organization_id)->toBe($gestor->id)
        ->and($log->tenant_organization_id)->not->toBe($platformActor->tenant_organization_id);
});

// ---- Fase 1: el ESTADO del residuo lo gobierna la evaluación del Gestor ----
//
// Antes el ciclo terminaba en CLS y lo que habilitaba una Solicitud era un eje
// aparte e invisible (`hasViableTreatment()` exigiendo AMBOS ejes). Ahora el
// estado es la única señal que hay que mirar, y el eje comercial no bloquea.

/**
 * Devuelve [evaluación, residuo, gestor] listos para evaluar.
 *
 * @return array{0: WasteTreatmentApproval, 1: Waste, 2: Organization}
 */
function evaluableApproval(string $wasteStatus = Waste::STATUS_DECLARED): array
{
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => $wasteStatus,
    ]);

    $gestor = gestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $gestor->id]);
    $branchTreatment = BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => $branch->id,
        'treatment_id' => Treatment::factory()->create()->id,
    ]);

    $approval = WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id,
        'organization_id' => $gestor->id,
        'branch_treatment_id' => $branchTreatment->id,
        'technical_status' => 'PENDING',
        'commercial_status' => 'DRAFT',
        'is_active' => true,
    ]);

    return [$approval, $waste, $gestor];
}

test('storeForWaste mueve el residuo de Declarado a En Revisión', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);

    // Spec 006: por esta vía ofrece el Gestor vinculado (antes era el dueño).
    $gestor = gestorOrganizationForRelationship($generatorOrganization->id);
    $branch = Branch::factory()->create(['organization_id' => $gestor->id]);
    $branchTreatment = BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => $branch->id,
        'treatment_id' => Treatment::factory()->create()->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertCreated();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);

    // La transición tiene que caer en la pestaña Actividad del residuo, que
    // filtra por `metadata->waste_id`.
    $log = SecurityLog::query()->where('event_type', 'WASTE_REVIEW_STARTED')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['waste_id'] ?? null)->toBe($waste->id);
});

// Spec 008 (FR-001): antes dejaba el residuo Clasificado a la espera de
// "Aprobar Residuo"; ese paso se retiró y la técnica directa deja Aprobado.
test('spec 008 FR-001: la aprobación técnica de una evaluación directa deja el residuo Aprobado', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_IN_REVIEW);
    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")
        ->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);

    $log = SecurityLog::query()->where('event_type', 'WASTE_APPROVED')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['waste_id'] ?? null)->toBe($waste->id);
});

test('el rechazo técnico devuelve el residuo a Declarado y exige observación', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_IN_REVIEW);
    $actor = treatmentApprovalActor(['treatment_approvals.update', 'treatment_approvals.evaluate'], $gestor->id);

    // La observación es obligatoria: es lo que el Generador va a leer para
    // saber por qué se lo rechazaron.
    $this->actingAs($actor)
        ->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-technical")
        ->assertUnprocessable()->assertJsonValidationErrors('technical_notes');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-technical", [
        'technical_notes' => 'El tratamiento no aplica a esta corriente.',
    ])->assertOk();

    // Vuelve a DEC, no a BR: sigue visible para los demás Gestores vinculados.
    // El rechazo es de ESA evaluación, no del residuo.
    expect($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED)
        ->and($approval->fresh()->technical_notes)->toContain('no aplica');
});

test('un rechazo NO devuelve a Declarado si otra evaluación ya lo dejó viable', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_CLASSIFIED);

    // Segundo Gestor que YA lo aprobó técnicamente.
    WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id,
        'organization_id' => gestorOrganization()->id,
        'technical_status' => 'APPROVED',
        'is_active' => true,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.update', 'treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-technical", [
        'technical_notes' => 'No lo tratamos nosotros.',
    ])->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

// Spec 008 (FR-006): se eliminó "Aprobar Residuo". Reemplaza los cuatro
// tests de approve-final (llevaba CLS -> APR, no exigía lo comercial, exigía
// el permiso propio `approve` y exigía la técnica aprobada).
test('spec 008 FR-006: POST approve-final ya no existe y responde 404', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_CLASSIFIED);
    $approval->forceFill(['technical_status' => 'APPROVED'])->save();

    $actor = treatmentApprovalActor(['treatment_approvals.approve', 'treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-final")
        ->assertNotFound();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

test('spec 008 FR-001/FR-010: la aprobación técnica no exige el eje comercial', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_IN_REVIEW);
    $actor = treatmentApprovalActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")
        ->assertOk();

    expect($approval->fresh()->commercial_status)->toBe('DRAFT')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('spec 008 FR-011: approve-technical exige el permiso de evaluar; el de aprobar no alcanza', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_IN_REVIEW);
    $actor = treatmentApprovalActor(['treatment_approvals.update', 'treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")
        ->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('un residuo ya Aprobado no retrocede por una evaluación posterior', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_APPROVED);
    $actor = treatmentApprovalActor(['treatment_approvals.update', 'treatment_approvals.evaluate'], $gestor->id);

    // Otro Gestor rechaza SU evaluación -- el residuo aprobado no se toca:
    // ya arrastra solicitudes, programaciones y certificados.
    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-technical", [
        'technical_notes' => 'No lo tratamos nosotros.',
    ])->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

// `rejectCommercial()` no tenía NINGÚN test (la ruta existía, nadie la
// ejercitaba). El motivo pasó a ser obligatorio, por simetría con el rechazo
// técnico: un rechazo sin motivo deja a la contraparte sin saber qué corregir.
// Spec 008 (FR-011): permiso de aprobar (antes `evaluate`).
test('el rechazo comercial exige motivo y lo guarda', function () {
    [$approval, , $gestor] = evaluableApproval(Waste::STATUS_CLASSIFIED);
    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-commercial")
        ->assertUnprocessable()->assertJsonValidationErrors('commercial_notes');

    expect($approval->fresh()->commercial_status)->toBe('DRAFT');

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-commercial", [
        'commercial_notes' => 'Fuera de nuestro rango de precio.',
    ])->assertOk();

    expect($approval->fresh()->commercial_status)->toBe('REJECTED')
        ->and($approval->fresh()->commercial_notes)->toContain('rango de precio');
});

// El eje comercial ya no gobierna nada del ciclo del residuo: se resuelve
// fuera de la plataforma. Rechazarlo no debe mover el estado.
// Spec 008 (FR-011): permiso de aprobar (antes `evaluate`).
test('el rechazo comercial NO altera el estado del residuo', function () {
    [$approval, $waste, $gestor] = evaluableApproval(Waste::STATUS_CLASSIFIED);
    $actor = treatmentApprovalActor(['treatment_approvals.approve'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/treatment-approvals/{$approval->id}/reject-commercial", [
        'commercial_notes' => 'Fuera de nuestro rango de precio.',
    ])->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

/** La organización marcada `is_platform_tenant` (EcoLink), sembrada en beforeEach. */
function platformOrganizationId(): int
{
    return Organization::query()->where('is_platform_tenant', true)->value('id');
}

// ---- Fase 2: los dos caminos de evaluación y la asignación delegada ----
//
// Gestor OPERATIVO: evalúa dentro de EcoLink, se le SOLICITA la evaluación.
// Gestor DE REFERENCIA: maneja todo en su plataforma, no tiene usuarios aquí;
// su resultado entra como asignación DELEGADA registrada por EcoLink o por un
// Subgestor vinculado.

/**
 * Organización GESTOR con la marca `operates_in_platform` que se indique.
 */
function gestorOrganizationWithMode(bool $operatesInPlatform): Organization
{
    $organization = Organization::factory()->create();
    $gestor = BusinessRole::factory()->create(['can_treat_waste' => true]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $gestor->id,
        'assigned_at' => now(),
        'is_active' => true,
        'operates_in_platform' => $operatesInPlatform,
    ]);

    return $organization->fresh();
}

function branchTreatmentFor(Organization $gestor): BranchTreatment
{
    return BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => Branch::factory()->create(['organization_id' => $gestor->id])->id,
        'treatment_id' => Treatment::factory()->create()->id,
    ]);
}

test('un Gestor recién creado opera dentro de la plataforma por defecto', function () {
    $gestor = gestorOrganization();

    expect($gestor->isOperationalGestor())->toBeTrue()
        ->and($gestor->isReferenceGestor())->toBeFalse();
});

// Una organización que no trata residuos no es ninguna de las dos cosas: los
// helpers no son negación uno del otro.
test('una organización que no trata residuos no es Gestor de ningún tipo', function () {
    $organization = Organization::factory()->create();

    expect($organization->isOperationalGestor())->toBeFalse()
        ->and($organization->isReferenceGestor())->toBeFalse();
});

test('NO se puede solicitar evaluación a un Gestor DE REFERENCIA', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);
    // Spec 006: un Gestor DE REFERENCIA vinculado que intenta ofrecer por esta vía.
    $referenceGestor = gestorOrganizationWithMode(false);
    GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $generatorOrganization->id, 'gestor_organization_id' => $referenceGestor->id,
        'authorized_at' => now(), 'is_active' => true,
    ]);
    $branchTreatment = branchTreatmentFor($referenceGestor);

    $actor = treatmentApprovalActor(['treatment_approvals.create'], $referenceGestor->id);

    // Se quedaría colgada para siempre: ese Gestor no tiene usuarios que
    // puedan entrar a resolverla, y el residuo quedaría atrapado en REV.
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('NO se puede asignar por delegación sobre un Gestor OPERATIVO', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);
    $branchTreatment = branchTreatmentFor(gestorOrganizationWithMode(true));

    // La barrera que impide desmentir a un Gestor que sí puede entrar.
    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated']);
    $actor->forceFill(['tenant_organization_id' => platformOrganizationId()])->save();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
        'technical_notes' => 'Evaluado en su plataforma.',
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');
});

// Spec 008 (FR-005, decisión 4): antes quedaba Clasificado esperando
// "Aprobar Residuo"; el registro cuenta como las dos aprobaciones técnicas.
test('spec 008 FR-005: el staff de EcoLink registra la evaluación de un Gestor de referencia y el residuo queda Aprobado', function () {
    $generatorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);
    $gestor = gestorOrganizationWithMode(false);
    $branchTreatment = branchTreatmentFor($gestor);

    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated']);
    $actor->forceFill(['tenant_organization_id' => platformOrganizationId()])->save();

    $response = $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
        'technical_notes' => 'Coprocesamiento aprobado en la plataforma del Gestor.',
    ])->assertCreated();

    // La fila pertenece al GESTOR, no a quien la registró.
    $response->assertJsonPath('treatment_approval.organization_id', $gestor->id)
        ->assertJsonPath('treatment_approval.technical_status', 'APPROVED');

    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->firstOrFail();
    expect($approval->delegated_by_organization_id)->toBe(platformOrganizationId())
        // No se confunde con el reenvío del Subgestor, que es del lado del residuo.
        ->and($approval->forwarded_by_organization_id)->toBeNull()
        ->and($approval->technical_status)->toBe('APPROVED')
        ->and($approval->intermediary_technical_status)->toBe('APPROVED')
        ->and($approval->intermediary_technical_approved_by)->toBe($actor->id)
        ->and($approval->intermediary_commercial_status)->toBe('DRAFT')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);

    $log = SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_DELEGATED')->first();
    expect($log)->not->toBeNull()
        ->and($log->metadata['waste_id'] ?? null)->toBe($waste->id)
        ->and($log->metadata['delegated_by_organization_id'] ?? null)->toBe(platformOrganizationId());
});

test('la asignación delegada exige el motivo técnico', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_DECLARED]);
    $branchTreatment = branchTreatmentFor(gestorOrganizationWithMode(false));

    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated']);
    $actor->forceFill(['tenant_organization_id' => platformOrganizationId()])->save();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('technical_notes');
});

test('sin el permiso assign_delegated no se puede registrar la asignación', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_DECLARED]);
    $branchTreatment = branchTreatmentFor(gestorOrganizationWithMode(false));

    // Poder evaluar no alcanza: son permisos distintos.
    $actor = treatmentApprovalActor(['treatment_approvals.evaluate']);
    $actor->forceFill(['tenant_organization_id' => platformOrganizationId()])->save();

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
        'technical_notes' => 'Evaluado fuera.',
    ])->assertForbidden();
});

test('un Subgestor con vínculo activo al Gestor puede registrar la asignación', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generatorOrganization->id,
        'subgestor_organization_id' => $subgestorOrganization->id,
        'is_active' => true,
    ]);

    $gestor = gestorOrganizationWithMode(false);
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestorOrganization->id,
        'gestor_organization_id' => $gestor->id,
        'is_active' => true,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated'], $subgestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => branchTreatmentFor($gestor)->id,
        'technical_notes' => 'Evaluado por el Gestor en su plataforma.',
    ])->assertCreated();

    // Spec 008 (FR-005): antes Clasificado.
    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

// Sin esto, un Subgestor con el permiso podría registrar evaluaciones en
// nombre de CUALQUIER Gestor del sistema.
test('un Subgestor SIN vínculo con ese Gestor no puede registrarla', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generatorOrganization->id,
        'subgestor_organization_id' => $subgestorOrganization->id,
        'is_active' => true,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated'], $subgestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => branchTreatmentFor(gestorOrganizationWithMode(false))->id,
        'technical_notes' => 'Evaluado fuera.',
    ])->assertForbidden();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

// La otra mitad del vínculo: tener al Gestor no basta si el residuo no es de
// un Generador cliente suyo.
test('un Subgestor con vínculo al Gestor pero sin acceso al residuo tampoco puede', function () {
    $subgestorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['status' => Waste::STATUS_DECLARED]);

    $gestor = gestorOrganizationWithMode(false);
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestorOrganization->id,
        'gestor_organization_id' => $gestor->id,
        'is_active' => true,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated'], $subgestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => branchTreatmentFor($gestor)->id,
        'technical_notes' => 'Evaluado fuera.',
    ])->assertForbidden();
});

test('un vínculo REVOCADO con el Gestor ya no habilita la asignación', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generatorOrganization->id,
        'subgestor_organization_id' => $subgestorOrganization->id,
        'is_active' => true,
    ]);

    $gestor = gestorOrganizationWithMode(false);
    SubgestorGestorRelationship::factory()->revoked()->create([
        'subgestor_organization_id' => $subgestorOrganization->id,
        'gestor_organization_id' => $gestor->id,
    ]);

    $actor = treatmentApprovalActor(['treatment_approvals.assign_delegated'], $subgestorOrganization->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => branchTreatmentFor($gestor)->id,
        'technical_notes' => 'Evaluado fuera.',
    ])->assertForbidden();
});

// Hueco encontrado en pruebas de navegador (2026-08-15): el Subgestor
// registraba la evaluación delegada y NO la veía en la lista -- esa fila
// pertenece al Gestor de referencia y su `forwarded_by_organization_id` es
// NULL, así que el filtro del Subgestor la dejaba fuera.
test('el Subgestor VE la evaluación que registró por delegación', function () {
    $generatorOrganization = Organization::factory()->create();
    $subgestorOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generatorOrganization->id,
        'subgestor_organization_id' => $subgestorOrganization->id,
        'is_active' => true,
    ]);

    $gestor = gestorOrganizationWithMode(false);
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestorOrganization->id,
        'gestor_organization_id' => $gestor->id,
        'is_active' => true,
    ]);

    $actor = treatmentApprovalActor(
        ['treatment_approvals.read', 'treatment_approvals.assign_delegated'],
        $subgestorOrganization->id,
    );

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => branchTreatmentFor($gestor)->id,
        'technical_notes' => 'Evaluado en la plataforma del Gestor.',
    ])->assertCreated();

    $response = $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.organization_id'))->toBe($gestor->id)
        ->and($response->json('data.0.delegated_by_organization_id'))->toBe($subgestorOrganization->id);
});

// La otra mitad: un Subgestor distinto NO debe ver la delegación ajena.
test('otro Subgestor NO ve la evaluación delegada por un tercero', function () {
    $generatorOrganization = Organization::factory()->create();
    $delegatingSubgestor = Organization::factory()->create();
    $otherSubgestor = Organization::factory()->create();
    $waste = Waste::factory()->create([
        'organization_id' => $generatorOrganization->id,
        'status' => Waste::STATUS_DECLARED,
    ]);

    foreach ([$delegatingSubgestor, $otherSubgestor] as $subgestor) {
        GeneratorSubgestorRelationship::factory()->create([
            'generator_organization_id' => $generatorOrganization->id,
            'subgestor_organization_id' => $subgestor->id,
            'is_active' => true,
        ]);
    }

    $gestor = gestorOrganizationWithMode(false);
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $delegatingSubgestor->id,
        'gestor_organization_id' => $gestor->id,
        'is_active' => true,
    ]);

    $delegator = treatmentApprovalActor(
        ['treatment_approvals.read', 'treatment_approvals.assign_delegated'],
        $delegatingSubgestor->id,
    );

    $this->actingAs($delegator)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => branchTreatmentFor($gestor)->id,
        'technical_notes' => 'Evaluado fuera.',
    ])->assertCreated();

    $outsider = treatmentApprovalActor(['treatment_approvals.read'], $otherSubgestor->id);

    $response = $this->actingAs($outsider)->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertOk();

    expect($response->json('data'))->toHaveCount(0);
});

// ---- Decisión del usuario 2026-11-06 (A3): herencia de un preaprobado alcanzado vía Subgestor = CADENA ----

/**
 * Generador -> Subgestor -> Gestor, sin vínculo directo Generador <-> Gestor.
 */
function linkThroughSubgestor(Organization $generator, Organization $gestor, ?Organization $subgestor = null): Organization
{
    $subgestor ??= Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id, 'is_active' => true,
    ]);
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id, 'is_active' => true,
    ]);

    return $subgestor;
}

test('A3: heredar un preaprobado alcanzado solo vía Subgestor crea una CADENA: residuo Clasificado y aviso al Subgestor', function () {
    Notification::fake();
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream(Waste::STATUS_DECLARED);
    $gestor = gestorOrganization();
    $subgestor = linkThroughSubgestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream, ['unit_price' => 999.99]);
    $subgestorEvaluator = treatmentApprovalActor(['treatment_approvals.evaluate'], $subgestor->id);

    $actor = treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create', 'treatment_approvals.read'], $generator->id);
    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")->assertCreated();

    $inherited = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole();
    expect($inherited->forwarded_by_organization_id)->toBe($subgestor->id)
        ->and($inherited->technical_status)->toBe('APPROVED')
        ->and($inherited->intermediary_technical_status)->toBe('PENDING')
        ->and($inherited->intermediary_commercial_status)->toBe('DRAFT')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);

    Notification::assertSentTo($subgestorEvaluator, WasteIntermediaryTechnicalPendingNotification::class);

    // El Generador la ve enmascarada: su contraparte es el Subgestor y no
    // recibe el precio del Gestor.
    $payload = $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$inherited->id}")->assertOk()->json('treatment_approval');
    expect($payload['organization']['id'])->toBe($subgestor->id)
        ->and($payload['technical_stage'])->toBe('INTERMEDIARY')
        ->and(json_encode($payload))->not->toContain('999.99');
});

test('A3: con vínculo directo activo Generador-Gestor la herencia sigue siendo directa aunque también haya Subgestor', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream(Waste::STATUS_DECLARED);
    $gestor = gestorOrganization();
    linkThroughSubgestor($generator, $gestor);
    linkGeneratorToGestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);

    $this->actingAs(treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")->assertCreated();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole()->forwarded_by_organization_id)->toBeNull()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('A3: con varios Subgestores posibles gana el vínculo Generador-Subgestor activo más antiguo', function () {
    ['generator' => $generator, 'waste' => $waste, 'stream' => $stream] = generatorWasteWithStream(Waste::STATUS_DECLARED);
    $gestor = gestorOrganization();
    $first = linkThroughSubgestor($generator, $gestor);
    linkThroughSubgestor($generator, $gestor);
    $source = visiblePreapprovedApproval($gestor, $stream);

    $this->actingAs(treatmentApprovalActor(['wastes.read', 'wastes.update', 'treatment_approvals.create'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/preapproved-matches/{$source->id}/use")->assertCreated();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole()->forwarded_by_organization_id)->toBe($first->id);
});
