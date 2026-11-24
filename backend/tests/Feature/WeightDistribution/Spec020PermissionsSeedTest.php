<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 020 (research R8, T004): `weight_distributions.read` y
// `weight_distributions.manage` para ADMINISTRADOR, LOGÍSTICA y OPERACIONES de
// todas las organizaciones (decisión del usuario). Desde la anulación (T055,
// Clarification 21, FR-025): `weight_distributions.annul` (prioridad 3) para
// los mismos roles.

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

/** @return list<string> */
function s20RoleCodes(string $roleCode): array
{
    return Role::query()->where('code', $roleCode)->firstOrFail()
        ->permissions()->wherePivot('is_active', true)->pluck('code')->all();
}

test('spec 020 R8 FR-025: weight_distributions.read (1), .manage (2) y .annul (3), módulo weight_distributions', function (string $code, string $action, int $priority) {
    $permission = Permission::query()->where('code', $code)->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('weight_distributions')
        ->and($permission->action)->toBe($action)
        ->and($permission->tenant_organization_id)->toBeNull()
        ->and($permission->is_system)->toBeTrue()
        ->and($permission->priority_level)->toBe($priority);
})->with([
    ['weight_distributions.read', 'read', 1],
    ['weight_distributions.manage', 'manage', 2],
    ['weight_distributions.annul', 'annul', 3],
]);

test('spec 020 R8 FR-025: ADMINISTRADOR, LOGÍSTICA y OPERACIONES reciben los tres permisos', function (string $role) {
    expect(s20RoleCodes($role))->toContain('weight_distributions.read', 'weight_distributions.manage', 'weight_distributions.annul');
})->with(['ADMINISTRADOR', 'LOGÍSTICA', 'OPERACIONES']);

test('spec 020 R8: CONDUCTOR_AUXILIAR y TECNICO_AMBIENTAL no reciben los permisos', function (string $role) {
    expect(s20RoleCodes($role))->not->toContain('weight_distributions.read')
        ->and(s20RoleCodes($role))->not->toContain('weight_distributions.manage')
        ->and(s20RoleCodes($role))->not->toContain('weight_distributions.annul');
})->with(['CONDUCTOR_AUXILIAR', 'TECNICO_AMBIENTAL']);

test('spec 020 R8: los seeders son idempotentes', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Permission::query()->where('module', 'weight_distributions')->count())->toBe(3);
});
