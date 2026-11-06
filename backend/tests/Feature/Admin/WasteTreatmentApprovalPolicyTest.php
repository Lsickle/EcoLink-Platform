<?php

use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Illuminate\Support\Facades\Gate;

// Spec 008 (T008, research R4, FR-011): cuatro políticas por dueño. Lo técnico
// con `treatment_approvals.evaluate`, lo comercial con
// `treatment_approvals.approve`, cada uno en la organización dueña.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

function policyActor(array $codes, ?int $organizationId): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $organizationId]);
    $role = Role::factory()->create();

    foreach ($codes as $code) {
        $permission = Permission::query()->firstOrCreate(['code' => $code], [
            'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1],
            'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
        ]);
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

/**
 * @return array{0: WasteTreatmentApproval, 1: Organization, 2: Organization}
 */
function policyChain(string $gestorTechnical = 'PENDING'): array
{
    $gestor = Organization::factory()->create();
    $subgestor = Organization::factory()->create();
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'forwarded_by_organization_id' => $subgestor->id,
        'technical_status' => $gestorTechnical,
    ])->fresh();

    return [$approval, $gestor, $subgestor];
}

function policyPlatformActor(array $codes): User
{
    return policyActor($codes, Organization::query()->where('is_platform_tenant', true)->value('id'));
}

test('spec 008 FR-011: evaluateTechnical exige evaluar en la organización del Gestor', function () {
    [$approval, $gestor, $subgestor] = policyChain();

    expect(Gate::forUser(policyActor(['treatment_approvals.evaluate'], $gestor->id))->allows('evaluateTechnical', $approval))->toBeTrue()
        ->and(Gate::forUser(policyActor(['treatment_approvals.approve'], $gestor->id))->allows('evaluateTechnical', $approval))->toBeFalse()
        ->and(Gate::forUser(policyActor(['treatment_approvals.evaluate'], $subgestor->id))->allows('evaluateTechnical', $approval))->toBeFalse();
});

test('spec 008 FR-003: evaluateIntermediaryTechnical solo se habilita tras la técnica del Gestor y con la propia pendiente', function () {
    [$approval, $gestor, $subgestor] = policyChain();
    $subgestorUser = policyActor(['treatment_approvals.evaluate'], $subgestor->id);

    expect(Gate::forUser($subgestorUser)->allows('evaluateIntermediaryTechnical', $approval))->toBeFalse();

    $approval->forceFill(['technical_status' => 'APPROVED'])->save();
    expect(Gate::forUser($subgestorUser)->allows('evaluateIntermediaryTechnical', $approval->fresh()))->toBeTrue()
        ->and(Gate::forUser(policyActor(['treatment_approvals.evaluate'], $gestor->id))->allows('evaluateIntermediaryTechnical', $approval->fresh()))->toBeFalse()
        ->and(Gate::forUser(policyActor(['treatment_approvals.approve'], $subgestor->id))->allows('evaluateIntermediaryTechnical', $approval->fresh()))->toBeFalse();

    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    expect(Gate::forUser($subgestorUser)->allows('evaluateIntermediaryTechnical', $approval->fresh()))->toBeFalse();
});

test('spec 008 FR-011: evaluateCommercial exige aprobar en la organización del Gestor', function () {
    [$approval, $gestor, $subgestor] = policyChain();

    expect(Gate::forUser(policyActor(['treatment_approvals.approve'], $gestor->id))->allows('evaluateCommercial', $approval))->toBeTrue()
        ->and(Gate::forUser(policyActor(['treatment_approvals.evaluate'], $gestor->id))->allows('evaluateCommercial', $approval))->toBeFalse()
        ->and(Gate::forUser(policyActor(['treatment_approvals.approve'], $subgestor->id))->allows('evaluateCommercial', $approval))->toBeFalse();
});

test('spec 008 FR-009: evaluateIntermediaryCommercial exige aprobar en la organización intermediaria', function () {
    [$approval, $gestor, $subgestor] = policyChain();

    expect(Gate::forUser(policyActor(['treatment_approvals.approve'], $subgestor->id))->allows('evaluateIntermediaryCommercial', $approval))->toBeTrue()
        ->and(Gate::forUser(policyActor(['treatment_approvals.evaluate'], $subgestor->id))->allows('evaluateIntermediaryCommercial', $approval))->toBeFalse()
        ->and(Gate::forUser(policyActor(['treatment_approvals.approve'], $gestor->id))->allows('evaluateIntermediaryCommercial', $approval))->toBeFalse();
});

test('spec 008: una evaluación directa no tiene políticas de intermediario para nadie fuera de EcoLink', function () {
    $gestor = Organization::factory()->create();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'technical_status' => 'APPROVED'])->fresh();
    $actor = policyActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id);

    expect(Gate::forUser($actor)->allows('evaluateIntermediaryTechnical', $approval))->toBeFalse()
        ->and(Gate::forUser($actor)->allows('evaluateIntermediaryCommercial', $approval))->toBeFalse();
});

test('spec 008 FR-011: el personal de EcoLink pasa las cuatro políticas', function () {
    [$approval] = policyChain('APPROVED');
    $staff = policyPlatformActor(['treatment_approvals.evaluate', 'treatment_approvals.approve']);

    foreach (['evaluateTechnical', 'evaluateIntermediaryTechnical', 'evaluateCommercial', 'evaluateIntermediaryCommercial'] as $ability) {
        expect(Gate::forUser($staff)->allows($ability, $approval))->toBeTrue("EcoLink debería pasar {$ability}");
    }
});

test('spec 008 FR-006: la política approveFinal ya no existe', function () {
    expect(method_exists(\App\Policies\WasteTreatmentApprovalPolicy::class, 'approveFinal'))->toBeFalse();
});
