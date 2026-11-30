<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 021 (T005; research R10, Clarification 20, FR-028, CER-28):
// `certificates.read` (1), `certificates.manage` (2) y `certificates.revoke`
// (3). `read` y `manage` para ADMINISTRADOR, OPERACIONES, LOGÍSTICA y
// TECNICO_AMBIENTAL; `revoke` solo ADMINISTRADOR. CONDUCTOR_AUXILIAR, nada.

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

/** @return list<string> */
function s21RoleCodes(string $roleCode): array
{
    return Role::query()->where('code', $roleCode)->firstOrFail()
        ->permissions()->wherePivot('is_active', true)->pluck('code')->all();
}

test('spec 021 FR-028: certificates.read (1), .manage (2) y .revoke (3), módulo certificates', function (string $code, string $action, int $priority) {
    $permission = Permission::query()->where('code', $code)->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('certificates')
        ->and($permission->action)->toBe($action)
        ->and($permission->tenant_organization_id)->toBeNull()
        ->and($permission->is_system)->toBeTrue()
        ->and($permission->is_critical)->toBeFalse()
        ->and($permission->priority_level)->toBe($priority);
})->with([
    ['certificates.read', 'read', 1],
    ['certificates.manage', 'manage', 2],
    ['certificates.revoke', 'revoke', 3],
]);

test('spec 021 R10: ADMINISTRADOR, OPERACIONES, LOGÍSTICA y TECNICO_AMBIENTAL consultan y gestionan', function (string $role) {
    expect(s21RoleCodes($role))->toContain('certificates.read', 'certificates.manage');
})->with(['ADMINISTRADOR', 'OPERACIONES', 'LOGÍSTICA', 'TECNICO_AMBIENTAL']);

test('spec 021 FR-020 Clarification 18: solo ADMINISTRADOR revoca', function () {
    expect(s21RoleCodes('ADMINISTRADOR'))->toContain('certificates.revoke');

    foreach (['OPERACIONES', 'LOGÍSTICA', 'TECNICO_AMBIENTAL', 'CONDUCTOR_AUXILIAR'] as $role) {
        expect(s21RoleCodes($role))->not->toContain('certificates.revoke');
    }
});

test('spec 021 R10: CONDUCTOR_AUXILIAR no recibe ningún permiso de certificados', function () {
    expect(collect(s21RoleCodes('CONDUCTOR_AUXILIAR'))->filter(fn (string $code) => str_starts_with($code, 'certificates.')))->toBeEmpty();
});

test('spec 021 R10: los seeders son idempotentes', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    // Spec 029: + los tres permisos de firma por casilla.
    expect(Permission::query()->where('module', 'certificates')->count())->toBe(6);
});
