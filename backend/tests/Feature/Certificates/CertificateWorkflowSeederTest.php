<?php

use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\CertificateStatusSeeder;
use Database\Seeders\CertificateWorkflowSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 021 (T004; data-model §0, research R6, D-WF-06, D-CER-04): workflow
// de sistema CERTIFICATE con DRAFT -> ISSUED (ADMINISTRADOR, OPERACIONES,
// TECNICO_AMBIENTAL; Clarification 9, FR-007) e ISSUED -> REVOKED
// (ADMINISTRADOR; Clarification 18, FR-020); flujo único.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(CertificateStatusSeeder::class);
    $this->seed(CertificateWorkflowSeeder::class);
});

function cer21Workflow(): Workflow
{
    return Workflow::query()->where('code', 'CERTIFICATE')->sole();
}

/** @return list<string> */
function cer21SortedCodes(array $codes): array
{
    return collect($codes)->sort()->values()->all();
}

test('spec 021 R6: workflow de sistema CERTIFICATE con la versión 1 PUBLISHED', function () {
    $workflow = cer21Workflow();

    expect($workflow->tenant_organization_id)->toBeNull()
        ->and($workflow->entity_type)->toBe('CERTIFICATE')
        ->and($workflow->is_system)->toBeTrue()
        ->and($workflow->is_active)->toBeTrue()
        ->and($workflow->currentVersion->version_number)->toBe(1)
        ->and($workflow->currentVersion->status)->toBe('PUBLISHED')
        ->and($workflow->currentVersion->published_at)->not->toBeNull();
});

test('spec 021 R6: Workflow::resolveFor resuelve el workflow de certificados', function () {
    $organization = Organization::factory()->create();

    expect(Workflow::resolveFor('CERTIFICATE', null)?->id)->toBe(cer21Workflow()->id)
        ->and(Workflow::resolveFor('CERTIFICATE', $organization->id, 'certificates')?->id)->toBe(cer21Workflow()->id);
});

test('spec 021 FR-020 spec 029 Clarification 11: DRAFT -> ISSUED sin roles (decide el permiso de cada casilla); ISSUED -> REVOKED solo con ADMINISTRADOR', function () {
    $transitions = cer21Workflow()->currentVersion->transitions()->with('roles.role')->orderBy('id')->get();

    expect($transitions->map(fn (WorkflowTransition $transition) => [$transition->from_status_code, $transition->to_status_code])->all())
        ->toBe([['DRAFT', 'ISSUED'], ['ISSUED', 'REVOKED']]);

    expect($transitions[0]->is_automatic)->toBeFalse()
        ->and(cer21SortedCodes($transitions[0]->roles->pluck('role.code')->all()))->toBe([])
        ->and($transitions[1]->is_automatic)->toBeFalse()
        ->and($transitions[1]->roles->pluck('role.code')->all())->toBe(['ADMINISTRADOR'])
        ->and(WorkflowTransitionRole::query()->whereNotNull('business_role_id')->exists())->toBeFalse();
});

// Spec 029 (FR-002): LOGÍSTICA firma su casilla; CONDUCTOR_AUXILIAR sigue sin firmar ni revocar.
test('spec 021 FR-007 spec 029: CONDUCTOR_AUXILIAR no firma ni revoca', function () {
    $transitionIds = cer21Workflow()->currentVersion->transitions()->pluck('id');
    $excluded = Role::query()->whereIn('code', ['CONDUCTOR_AUXILIAR'])->pluck('id');

    expect(WorkflowTransitionRole::query()->whereIn('workflow_transition_id', $transitionIds)->whereIn('role_id', $excluded)->exists())->toBeFalse();
});

test('spec 021 R6: el binding certificates.certificate_status_id -> certificate_statuses', function () {
    $binding = WorkflowEntityBinding::query()->where('entity_table', 'certificates')->sole();

    expect($binding->workflow_id)->toBe(cer21Workflow()->id)
        ->and($binding->status_column)->toBe('certificate_status_id')
        ->and($binding->status_catalog_table)->toBe('certificate_statuses');
});

test('spec 021 R6: el seeder es idempotente', function () {
    $this->seed(CertificateWorkflowSeeder::class);

    expect(Workflow::query()->where('code', 'CERTIFICATE')->count())->toBe(1)
        ->and(WorkflowTransition::query()->count())->toBe(2)
        ->and(WorkflowTransitionRole::query()->count())->toBe(1)
        ->and(WorkflowEntityBinding::query()->where('entity_table', 'certificates')->count())->toBe(1);
});

test('spec 021 R6: DatabaseSeeder corre el catálogo y el workflow de certificados', function () {
    $source = file_get_contents((new ReflectionClass(DatabaseSeeder::class))->getFileName());

    expect($source)->toContain('CertificateStatusSeeder::class')
        ->and($source)->toContain('CertificateWorkflowSeeder::class')
        ->and(strpos($source, 'CertificateStatusSeeder::class'))->toBeLessThan(strpos($source, 'CertificateWorkflowSeeder::class'));
});

test('spec 021 R6 (flujo único): clonar el workflow CERTIFICATE responde 422', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $gestor = Organization::factory()->create();
    OrganizationBusinessRole::query()->create([
        'organization_id' => $gestor->id,
        'business_role_id' => BusinessRole::factory()->create(['can_treat_waste' => true])->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
    $actor = actorWithSeededRoles(['ADMINISTRADOR'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/workflows/'.cer21Workflow()->id.'/clone')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('entity_type');

    expect(Workflow::query()->where('tenant_organization_id', $gestor->id)->where('entity_type', 'CERTIFICATE')->exists())->toBeFalse();
});
