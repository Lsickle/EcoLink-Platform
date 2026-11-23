<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 019 (research R4, Clarification 8, T004): `conciliations.read` y
// `conciliations.manage` para ADMINISTRADOR, LOGÍSTICA y OPERACIONES.

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

/** @return list<string> */
function s19RoleCodes(string $roleCode): array
{
    return Role::query()->where('code', $roleCode)->firstOrFail()
        ->permissions()->wherePivot('is_active', true)->pluck('code')->all();
}

test('spec 019 R4: conciliations.read (prioridad 1) y conciliations.manage (prioridad 2), módulo conciliations', function (string $code, string $action, int $priority) {
    $permission = Permission::query()->where('code', $code)->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('conciliations')
        ->and($permission->action)->toBe($action)
        ->and($permission->tenant_organization_id)->toBeNull()
        ->and($permission->is_system)->toBeTrue()
        ->and($permission->priority_level)->toBe($priority);
})->with([
    ['conciliations.read', 'read', 1],
    ['conciliations.manage', 'manage', 2],
]);

test('spec 019 R4 / Clarification 8: ADMINISTRADOR, LOGÍSTICA y OPERACIONES reciben los dos permisos', function (string $role) {
    expect(s19RoleCodes($role))->toContain('conciliations.read', 'conciliations.manage');
})->with(['ADMINISTRADOR', 'LOGÍSTICA', 'OPERACIONES']);

test('spec 019 R4: CONDUCTOR_AUXILIAR y TECNICO_AMBIENTAL no reciben los permisos', function (string $role) {
    expect(s19RoleCodes($role))->not->toContain('conciliations.read')
        ->and(s19RoleCodes($role))->not->toContain('conciliations.manage');
})->with(['CONDUCTOR_AUXILIAR', 'TECNICO_AMBIENTAL']);

test('spec 019 R4: los seeders son idempotentes', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Permission::query()->where('module', 'conciliations')->count())->toBe(2);
});
