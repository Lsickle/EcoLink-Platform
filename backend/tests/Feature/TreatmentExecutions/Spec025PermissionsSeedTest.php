<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 025 (T005; research R5; FR-017, Clarification 5): permisos
// `treatments.executions.read` (1), `.manage` (2) y `.close_balance` (2)
// para ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL. LOGÍSTICA y
// CONDUCTOR_AUXILIAR, ninguno.

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

/** @return list<string> */
function s25RoleCodes(string $roleCode): array
{
    return Role::query()->where('code', $roleCode)->firstOrFail()
        ->permissions()->wherePivot('is_active', true)->pluck('code')->all();
}

test('spec 025 FR-017: treatments.executions.read (1), .manage (2) y .close_balance (2), módulo treatment_executions', function (string $code, string $action, int $priority) {
    $permission = Permission::query()->where('code', $code)->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('treatment_executions')
        ->and($permission->action)->toBe($action)
        ->and($permission->tenant_organization_id)->toBeNull()
        ->and($permission->is_system)->toBeTrue()
        ->and($permission->priority_level)->toBe($priority);
})->with([
    ['treatments.executions.read', 'read', 1],
    ['treatments.executions.manage', 'manage', 2],
    ['treatments.executions.close_balance', 'close_balance', 2],
]);

test('spec 025 FR-017 Clarification 5: ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL tienen los tres', function (string $role) {
    expect(s25RoleCodes($role))->toContain('treatments.executions.read', 'treatments.executions.manage', 'treatments.executions.close_balance');
})->with(['ADMINISTRADOR', 'OPERACIONES', 'TECNICO_AMBIENTAL']);

test('spec 025 FR-017: LOGÍSTICA y CONDUCTOR_AUXILIAR no reciben permisos de tratamientos', function (string $role) {
    expect(collect(s25RoleCodes($role))->filter(fn (string $code) => str_starts_with($code, 'treatments.executions.')))->toBeEmpty();
})->with(['LOGÍSTICA', 'CONDUCTOR_AUXILIAR']);

test('spec 025 FR-017: los seeders son idempotentes', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Permission::query()->where('module', 'treatment_executions')->count())->toBe(3);
});
