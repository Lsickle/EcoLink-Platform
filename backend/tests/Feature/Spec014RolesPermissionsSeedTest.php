<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Workflow;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use Database\Seeders\ManifestLoadWorkflowSeeder;
use Database\Seeders\ManifestStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TransportRouteWorkflowSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;

// Spec 014 (data-model §5, research R6/R7, T007): rol de sistema
// Conductor/Auxiliar, permisos de ejecución y su lugar en los workflows.

const S14_SEEDERS = [
    OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class,
    RolePermissionSeeder::class, TransportStatusSeeder::class, TransportScheduleWorkflowSeeder::class,
    TransportRouteWorkflowSeeder::class, ManifestStatusSeeder::class, ManifestLoadWorkflowSeeder::class,
];

beforeEach(function () {
    foreach (S14_SEEDERS as $seeder) {
        $this->seed($seeder);
    }
});

/** @return list<string> */
function s14RolePermissionCodes(string $roleCode): array
{
    return Role::query()->where('code', $roleCode)->firstOrFail()
        ->permissions()->wherePivot('is_active', true)->pluck('code')->all();
}

/** @return array<string, list<string>> "FROM->TO" => códigos de rol */
function s14Transitions(string $workflowCode): array
{
    return Workflow::query()->where('code', $workflowCode)->firstOrFail()
        ->currentVersion->transitions()->with('roles.role')->get()
        ->mapWithKeys(fn (WorkflowTransition $transition) => [
            "{$transition->from_status_code}->{$transition->to_status_code}" => $transition->roles->pluck('role.code')->filter()->values()->all(),
        ])->all();
}

test('R6: rol de sistema CONDUCTOR_AUXILIAR "Conductor/Auxiliar", global y no editable', function () {
    $role = Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->first();

    expect($role)->not->toBeNull()
        ->and($role->name)->toBe('Conductor/Auxiliar')
        ->and($role->tenant_organization_id)->toBeNull()
        ->and($role->is_system)->toBeTrue()
        ->and($role->is_editable)->toBeFalse()
        ->and($role->is_active)->toBeTrue();
});

test('R7: permisos transport_routes.execute, .read_assigned y .void_checkpoint sembrados como permisos de sistema', function () {
    foreach (['transport_routes.execute', 'transport_routes.read_assigned', 'transport_routes.void_checkpoint'] as $code) {
        $permission = Permission::query()->where('code', $code)->first();

        expect($permission)->not->toBeNull()
            ->and($permission->module)->toBe('transport_routes')
            ->and($permission->tenant_organization_id)->toBeNull()
            ->and($permission->is_system)->toBeTrue()
            ->and($permission->is_critical)->toBeFalse();
    }
});

test('data-model §5: reparto de los permisos nuevos por rol', function () {
    $administrador = s14RolePermissionCodes('ADMINISTRADOR');
    $logistica = s14RolePermissionCodes('LOGÍSTICA');
    $conductor = s14RolePermissionCodes('CONDUCTOR_AUXILIAR');

    expect($administrador)->toContain('transport_routes.execute', 'transport_routes.void_checkpoint')
        ->not->toContain('transport_routes.read_assigned');
    expect($logistica)->toContain('transport_routes.execute', 'transport_routes.void_checkpoint')
        ->not->toContain('transport_routes.read_assigned');

    // El rol nuevo solo ejecuta, ve lo asignado y firma/lee manifiestos: nada de planificación.
    expect($conductor)->toEqualCanonicalizing([
        'transport_routes.execute', 'transport_routes.read_assigned', 'manifest_loads.sign', 'manifest_loads.read',
    ]);
});

test('R7: CONDUCTOR_AUXILIAR en las transiciones de ejecución del recorrido y de la programación, no en las de planificación', function () {
    $route = s14Transitions('TRANSPORT_ROUTE');

    expect($route['CONF->EJEC'])->toContain('CONDUCTOR_AUXILIAR')
        ->and($route['EJEC->FIN'])->toContain('CONDUCTOR_AUXILIAR')
        ->and($route['BOR->CONF'])->not->toContain('CONDUCTOR_AUXILIAR')
        ->and($route['BOR->CANC'])->not->toContain('CONDUCTOR_AUXILIAR')
        ->and($route['CONF->CANC'])->not->toContain('CONDUCTOR_AUXILIAR');

    $schedule = s14Transitions('TRANSPORT_SCHEDULE');

    expect($schedule['CONF->EJEC'])->toContain('CONDUCTOR_AUXILIAR')
        ->and($schedule['EJEC->FIN'])->toContain('CONDUCTOR_AUXILIAR')
        ->and($schedule['EJEC->CANC'])->toContain('CONDUCTOR_AUXILIAR');

    foreach (['BOR->CONF', 'BOR->PEND', 'PEND->PROG', 'PROG->CONF', 'BOR->CANC', 'PEND->CANC', 'PROG->CANC', 'CONF->CANC'] as $edge) {
        expect($schedule[$edge])->not->toContain('CONDUCTOR_AUXILIAR');
    }
});

test('R7: en el manifiesto las firmas siguen sin rol (abiertas; la policy acota) y el rol nuevo no entra en generar, iniciar tránsito ni cancelar', function () {
    $manifest = s14Transitions('MANIFEST_LOAD');

    expect($manifest['GENERATED->PARTIALLY_SIGNED'])->toBe([])
        ->and($manifest['PARTIALLY_SIGNED->SIGNED'])->toBe([]);

    foreach (['DRAFT->GENERATED', 'SIGNED->IN_TRANSIT', 'GENERATED->CANCELLED', 'PARTIALLY_SIGNED->CANCELLED'] as $edge) {
        expect($manifest[$edge])->not->toContain('CONDUCTOR_AUXILIAR');
    }
});

test('idempotencia: correr los seeders dos veces no duplica rol, permisos, asignaciones ni roles de transición', function () {
    $counts = fn () => [
        Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->count(),
        Permission::query()->where('code', 'like', 'transport_routes.%')->count(),
        RolePermission::query()->count(),
        WorkflowTransitionRole::query()->count(),
    ];
    $before = $counts();

    foreach (S14_SEEDERS as $seeder) {
        $this->seed($seeder);
    }

    expect($counts())->toBe($before)
        ->and($before[0])->toBe(1);
});
