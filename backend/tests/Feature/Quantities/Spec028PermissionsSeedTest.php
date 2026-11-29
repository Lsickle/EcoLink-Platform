<?php

use App\Models\Permission;
use App\Models\Role;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;

// Spec 028 (T005; contracts §5; FR-024, Clarification 14): permiso
// `waste_quantities.correct` (corregir a mano inicial, cargada, descargada y
// conciliada) solo para ADMINISTRADOR. Tenerlo no basta: la corrección exige
// además ser de la organización responsable de la etapa (o staff).

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

test('spec 028 FR-024: waste_quantities.correct (2), módulo waste_quantities, de sistema', function () {
    $permission = Permission::query()->where('code', 'waste_quantities.correct')->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('waste_quantities')
        ->and($permission->action)->toBe('correct')
        ->and($permission->tenant_organization_id)->toBeNull()
        ->and($permission->is_system)->toBeTrue()
        ->and($permission->priority_level)->toBe(2);
});

test('spec 028 FR-024 Clarification 14: solo ADMINISTRADOR lo tiene', function (string $role, bool $has) {
    $codes = Role::query()->where('code', $role)->firstOrFail()->permissions()->wherePivot('is_active', true)->pluck('code')->all();

    expect(in_array('waste_quantities.correct', $codes, true))->toBe($has);
})->with([
    ['ADMINISTRADOR', true],
    ['OPERACIONES', false],
    ['LOGÍSTICA', false],
    ['TECNICO_AMBIENTAL', false],
    ['CONDUCTOR_AUXILIAR', false],
]);

test('spec 028 FR-024: los seeders son idempotentes', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Permission::query()->where('module', 'waste_quantities')->count())->toBe(1);
});
