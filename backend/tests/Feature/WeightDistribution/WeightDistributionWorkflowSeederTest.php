<?php

use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WeightDistributionStatusSeeder;
use Database\Seeders\WeightDistributionWorkflowSeeder;

// Spec 020 (data-model §0, research R2, D-WF-06, T003): workflow de sistema
// WEIGHT_DISTRIBUTION con DRAFT -> CONFIRMED y, desde la anulación (T055,
// Clarification 21), CONFIRMED -> ANNULLED; flujo único.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(WeightDistributionStatusSeeder::class);
    $this->seed(WeightDistributionWorkflowSeeder::class);
});

function wd20Workflow(): Workflow
{
    return Workflow::query()->where('code', 'WEIGHT_DISTRIBUTION')->sole();
}

test('spec 020 R2: workflow de sistema WEIGHT_DISTRIBUTION con la versión 1 PUBLISHED', function () {
    $workflow = wd20Workflow();

    expect($workflow->tenant_organization_id)->toBeNull()
        ->and($workflow->entity_type)->toBe('WEIGHT_DISTRIBUTION')
        ->and(Workflow::ENTITY_TYPES)->toContain('WEIGHT_DISTRIBUTION')
        ->and($workflow->is_system)->toBeTrue()
        ->and($workflow->is_active)->toBeTrue()
        ->and($workflow->currentVersion->version_number)->toBe(1)
        ->and($workflow->currentVersion->status)->toBe('PUBLISHED')
        ->and($workflow->currentVersion->published_at)->not->toBeNull();
});

test('spec 020 R2: Workflow::resolveFor resuelve el workflow de distribución', function () {
    $organization = Organization::factory()->create();

    expect(Workflow::resolveFor('WEIGHT_DISTRIBUTION', $organization->id, 'weight_distributions')?->id)->toBe(wd20Workflow()->id)
        ->and(Workflow::resolveFor('WEIGHT_DISTRIBUTION', null)?->id)->toBe(wd20Workflow()->id);
});

test('spec 020 R2 R13: dos transiciones humanas, DRAFT -> CONFIRMED y CONFIRMED -> ANNULLED, para ADMINISTRADOR, LOGÍSTICA y OPERACIONES', function () {
    $transitions = wd20Workflow()->currentVersion->transitions()->with('roles.role')->orderBy('id')->get();

    expect($transitions->map(fn (WorkflowTransition $transition) => [$transition->from_status_code, $transition->to_status_code])->all())
        ->toBe([['DRAFT', 'CONFIRMED'], ['CONFIRMED', 'ANNULLED']]);

    foreach ($transitions as $transition) {
        expect($transition->is_automatic)->toBeFalse()
            ->and($transition->roles->pluck('role.code')->sort()->values()->all())->toBe(collect(['ADMINISTRADOR', 'LOGÍSTICA', 'OPERACIONES'])->sort()->values()->all())
            ->and($transition->roles->whereNotNull('business_role_id'))->toBeEmpty();
    }
});

test('spec 020 R2: CONDUCTOR_AUXILIAR y TECNICO_AMBIENTAL no están en la transición', function () {
    $transitionIds = wd20Workflow()->currentVersion->transitions()->pluck('id');
    $excluded = Role::query()->whereIn('code', ['CONDUCTOR_AUXILIAR', 'TECNICO_AMBIENTAL'])->pluck('id');

    expect(WorkflowTransitionRole::query()->whereIn('workflow_transition_id', $transitionIds)->whereIn('role_id', $excluded)->exists())->toBeFalse();
});

test('spec 020 R2: el binding weight_distributions.weight_distribution_status_id -> weight_distribution_statuses', function () {
    $binding = WorkflowEntityBinding::query()->where('entity_table', 'weight_distributions')->sole();

    expect($binding->workflow_id)->toBe(wd20Workflow()->id)
        ->and($binding->status_column)->toBe('weight_distribution_status_id')
        ->and($binding->status_catalog_table)->toBe('weight_distribution_statuses');
});

test('spec 020 R2: el seeder es idempotente', function () {
    $this->seed(WeightDistributionWorkflowSeeder::class);

    expect(Workflow::query()->where('code', 'WEIGHT_DISTRIBUTION')->count())->toBe(1)
        ->and(WorkflowTransition::query()->count())->toBe(2)
        ->and(WorkflowTransitionRole::query()->count())->toBe(6)
        ->and(WorkflowEntityBinding::query()->where('entity_table', 'weight_distributions')->count())->toBe(1);
});

test('spec 020 R2 (flujo único): clonar el workflow WEIGHT_DISTRIBUTION responde 422', function () {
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

    $this->actingAs($actor)->postJson('/api/admin/workflows/'.wd20Workflow()->id.'/clone')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('entity_type');

    expect(Workflow::query()->where('tenant_organization_id', $gestor->id)->where('entity_type', 'WEIGHT_DISTRIBUTION')->exists())->toBeFalse();
});
