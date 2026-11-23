<?php

use App\Models\Organization;
use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\ConciliationStatusSeeder;
use Database\Seeders\ConciliationWorkflowSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RoleSeeder;

// Spec 019 (data-model §0, research R2, D-WF-06, T003): workflow de sistema
// CONCILIATION con una sola transición OPEN -> AGREED.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(ConciliationStatusSeeder::class);
    $this->seed(ConciliationWorkflowSeeder::class);
});

test('spec 019 R2: workflow de sistema CONCILIATION con la versión 1 PUBLISHED', function () {
    $workflow = Workflow::query()->where('code', 'CONCILIATION')->sole();

    expect($workflow->tenant_organization_id)->toBeNull()
        ->and($workflow->entity_type)->toBe('CONCILIATION')
        ->and($workflow->is_system)->toBeTrue()
        ->and($workflow->is_active)->toBeTrue()
        ->and($workflow->currentVersion->version_number)->toBe(1)
        ->and($workflow->currentVersion->status)->toBe('PUBLISHED')
        ->and($workflow->currentVersion->published_at)->not->toBeNull();
});

test('spec 019 R2: Workflow::resolveFor resuelve el workflow de conciliaciones', function () {
    $workflow = Workflow::query()->where('code', 'CONCILIATION')->sole();
    $organization = Organization::factory()->create();

    expect(Workflow::resolveFor('CONCILIATION', $organization->id, 'conciliations')?->id)->toBe($workflow->id)
        ->and(Workflow::resolveFor('CONCILIATION', null, 'conciliations')?->id)->toBe($workflow->id);
});

test('spec 019 R2: una sola transición OPEN -> AGREED, humana, para ADMINISTRADOR, LOGÍSTICA y OPERACIONES', function () {
    $version = Workflow::query()->where('code', 'CONCILIATION')->sole()->currentVersion;
    $transitions = $version->transitions()->with('roles.role')->get();

    expect($transitions)->toHaveCount(1);

    $transition = $transitions->first();

    expect($transition->from_status_code)->toBe('OPEN')
        ->and($transition->to_status_code)->toBe('AGREED')
        ->and($transition->is_automatic)->toBeFalse()
        ->and($transition->roles->pluck('role.code')->sort()->values()->all())->toBe(collect(['ADMINISTRADOR', 'LOGÍSTICA', 'OPERACIONES'])->sort()->values()->all())
        ->and($transition->roles->whereNotNull('business_role_id'))->toBeEmpty();
});

test('spec 019 R2: CONDUCTOR_AUXILIAR y TECNICO_AMBIENTAL no están en la transición', function () {
    $transition = Workflow::query()->where('code', 'CONCILIATION')->sole()->currentVersion->transitions()->sole();
    $excluded = Role::query()->whereIn('code', ['CONDUCTOR_AUXILIAR', 'TECNICO_AMBIENTAL'])->pluck('id');

    expect(WorkflowTransitionRole::query()->where('workflow_transition_id', $transition->id)->whereIn('role_id', $excluded)->exists())->toBeFalse();
});

test('spec 019 R2: el binding conciliations.conciliation_status_id -> conciliation_statuses', function () {
    $binding = WorkflowEntityBinding::query()->where('entity_table', 'conciliations')->sole();

    expect($binding->workflow_id)->toBe(Workflow::query()->where('code', 'CONCILIATION')->value('id'))
        ->and($binding->status_column)->toBe('conciliation_status_id')
        ->and($binding->status_catalog_table)->toBe('conciliation_statuses');
});

test('spec 019 R2: el seeder es idempotente', function () {
    $this->seed(ConciliationWorkflowSeeder::class);

    expect(Workflow::query()->where('code', 'CONCILIATION')->count())->toBe(1)
        ->and(WorkflowTransition::query()->count())->toBe(1)
        ->and(WorkflowTransitionRole::query()->count())->toBe(3)
        ->and(WorkflowEntityBinding::query()->where('entity_table', 'conciliations')->count())->toBe(1);
});
