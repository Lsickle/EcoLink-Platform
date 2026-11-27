<?php

use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Role;
use App\Models\TreatmentExecutionStatus;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TreatmentExecutionStatusSeeder;
use Database\Seeders\TreatmentExecutionWorkflowSeeder;

// Spec 025 (T006; research R3, Clarifications 4 y 5; FR-008): catálogo de 4
// estados y workflow de sistema TREATMENT_EXECUTION (flujo único, no
// clonable) con ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(TreatmentExecutionStatusSeeder::class);
    $this->seed(TreatmentExecutionWorkflowSeeder::class);
});

function trt25Workflow(): Workflow
{
    return Workflow::query()->where('code', 'TREATMENT_EXECUTION')->sole();
}

test('spec 025 FR-008 Clarification 4: cuatro estados bajo la organización plataforma', function () {
    $platform = Organization::query()->where('is_platform_tenant', true)->value('id');
    $rows = TreatmentExecutionStatus::query()->orderBy('sort_order')->get();

    expect($rows->map(fn ($row) => [$row->code, $row->name, $row->sort_order, $row->is_initial, $row->is_final])->all())->toBe([
        ['PENDING', 'Pendiente', 1, true, false],
        ['IN_PROGRESS', 'En proceso', 2, false, false],
        ['FINALIZED', 'Finalizado', 3, false, true],
        ['CANCELLED', 'Anulado', 4, false, true],
    ])->and($rows->every(fn ($row) => $row->tenant_organization_id === $platform))->toBeTrue();
});

test('spec 025 R3: workflow de sistema TREATMENT_EXECUTION, versión 1 PUBLISHED, resuelto por resolveFor', function () {
    $workflow = trt25Workflow();

    expect($workflow->tenant_organization_id)->toBeNull()
        ->and($workflow->entity_type)->toBe('TREATMENT_EXECUTION')
        ->and($workflow->is_system)->toBeTrue()
        ->and($workflow->currentVersion->status)->toBe('PUBLISHED')
        ->and(Workflow::resolveFor('TREATMENT_EXECUTION', null)?->id)->toBe($workflow->id)
        ->and(in_array('TREATMENT_EXECUTION', Workflow::ENTITY_TYPES, true))->toBeTrue();
});

test('spec 025 R3 Clarification 5: cuatro transiciones humanas con ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL', function () {
    $transitions = trt25Workflow()->currentVersion->transitions()->with('roles.role')->orderBy('id')->get();

    expect($transitions->map(fn (WorkflowTransition $transition) => [$transition->from_status_code, $transition->to_status_code])->all())->toBe([
        ['PENDING', 'IN_PROGRESS'], ['IN_PROGRESS', 'FINALIZED'], ['PENDING', 'CANCELLED'], ['IN_PROGRESS', 'CANCELLED'],
    ]);

    foreach ($transitions as $transition) {
        expect($transition->is_automatic)->toBeFalse()
            ->and($transition->roles->pluck('role.code')->sort()->values()->all())->toBe(['ADMINISTRADOR', 'OPERACIONES', 'TECNICO_AMBIENTAL']);
    }

    expect(WorkflowTransitionRole::query()->whereIn('workflow_transition_id', $transitions->pluck('id'))->whereNotNull('business_role_id')->exists())->toBeFalse()
        ->and(WorkflowTransitionRole::query()->whereIn('workflow_transition_id', $transitions->pluck('id'))
            ->whereIn('role_id', Role::query()->whereIn('code', ['LOGÍSTICA', 'CONDUCTOR_AUXILIAR'])->pluck('id'))->exists())->toBeFalse();
});

test('spec 025 R3: binding waste_treatment_executions.treatment_execution_status_id y seeders idempotentes', function () {
    $this->seed(TreatmentExecutionStatusSeeder::class);
    $this->seed(TreatmentExecutionWorkflowSeeder::class);

    $binding = WorkflowEntityBinding::query()->where('entity_table', 'waste_treatment_executions')->sole();

    expect($binding->workflow_id)->toBe(trt25Workflow()->id)
        ->and($binding->status_column)->toBe('treatment_execution_status_id')
        ->and($binding->status_catalog_table)->toBe('treatment_execution_statuses')
        ->and(TreatmentExecutionStatus::query()->count())->toBe(4)
        ->and(WorkflowTransition::query()->whereIn('workflow_version_id', trt25Workflow()->versions()->pluck('id'))->count())->toBe(4)
        ->and(WorkflowTransitionRole::query()->count())->toBe(12);
});

test('spec 025 R3: DatabaseSeeder corre el catálogo y el workflow de tratamientos, en ese orden', function () {
    $source = file_get_contents((new ReflectionClass(DatabaseSeeder::class))->getFileName());

    expect($source)->toContain('TreatmentExecutionStatusSeeder::class')
        ->and(strpos($source, 'TreatmentExecutionStatusSeeder::class'))->toBeLessThan(strpos($source, 'TreatmentExecutionWorkflowSeeder::class'));
});

test('spec 025 R3 (flujo único): clonar el workflow TREATMENT_EXECUTION responde 422', function () {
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

    $this->actingAs($actor)->postJson('/api/admin/workflows/'.trt25Workflow()->id.'/clone')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('entity_type');
});
