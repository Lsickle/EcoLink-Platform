<?php

use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\CertificateStatusSeeder;
use Database\Seeders\CertificateWorkflowSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 029 (T002; FR-001, FR-002; Clarifications 1 y 4): permisos de firma
// por casilla y rol de sistema Dirección de planta.

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class, CertificateStatusSeeder::class, CertificateWorkflowSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

$codes = fn (string $role) => Role::query()->where('code', $role)->firstOrFail()->permissions()->pluck('code')->all();

test('spec 029 FR-001: rol de sistema DIRECCION_PLANTA que consulta y firma como Dirección de planta', function () use ($codes) {
    $role = Role::query()->where('code', 'DIRECCION_PLANTA')->firstOrFail();

    expect($role->only(['name', 'is_system', 'is_editable', 'tenant_organization_id']))->toBe(['name' => 'Dirección de planta', 'is_system' => true, 'is_editable' => false, 'tenant_organization_id' => null])
        // Clarification 13: además, solo lectura de tratamientos, almacenamiento y sedes (lista del inventario).
        ->and(collect($codes('DIRECCION_PLANTA'))->sort()->values()->all())->toBe(['branches.read', 'certificates.read', 'certificates.sign_plant_direction', 'storage_areas.read', 'treatments.executions.read', 'unload_receptions.read']);
});

test('spec 029 FR-002 Clarification 4: cada rol firma su casilla, el Administrador las tres y el Técnico ninguna', function () use ($codes) {
    $sign = fn (string $role) => collect($codes($role))->filter(fn ($code) => str_starts_with($code, 'certificates.sign_'))->sort()->values()->all();

    expect($sign('OPERACIONES'))->toBe(['certificates.sign_operations'])
        ->and($sign('LOGÍSTICA'))->toBe(['certificates.sign_logistics'])
        ->and($sign('DIRECCION_PLANTA'))->toBe(['certificates.sign_plant_direction'])
        ->and($sign('ADMINISTRADOR'))->toBe(['certificates.sign_logistics', 'certificates.sign_operations', 'certificates.sign_plant_direction'])
        ->and($sign('TECNICO_AMBIENTAL'))->toBe([])
        ->and($sign('CONDUCTOR_AUXILIAR'))->toBe([]);
});

test('spec 029 Clarification 11: DRAFT -> ISSUED no restringe roles (decide el permiso de la casilla), también al volver a sembrar', function () {
    $transition = fn () => Workflow::resolveFor('CERTIFICATE', null)->currentVersion->transitions()->where('from_status_code', 'DRAFT')->where('to_status_code', 'ISSUED')->with('roles.role')->sole();

    expect($transition()->roles)->toHaveCount(0);

    WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition()->id, 'role_id' => Role::query()->where('code', 'TECNICO_AMBIENTAL')->value('id')]);
    $this->seed(CertificateWorkflowSeeder::class);

    expect($transition()->roles)->toHaveCount(0);
});
