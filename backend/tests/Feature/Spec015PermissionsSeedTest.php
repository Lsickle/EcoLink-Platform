<?php

use App\Models\Permission;
use App\Models\Role;
use App\Services\DocumentSequence;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;

// Spec 015 (data-model §8, research R9, T005): permiso de la planta para
// registrar pesos y firmar como receptor, y consecutivo del manifiesto de
// descargue (MDE).

beforeEach(function () {
    foreach ([OrganizationStatusSeeder::class, PlatformOrganizationSeeder::class, RoleSeeder::class, PermissionSeeder::class, RolePermissionSeeder::class] as $seeder) {
        $this->seed($seeder);
    }
});

/** @return list<string> */
function s15RoleCodes(string $roleCode): array
{
    return Role::query()->where('code', $roleCode)->firstOrFail()
        ->permissions()->wherePivot('is_active', true)->pluck('code')->all();
}

test('R9: permiso unload_receptions.weigh sembrado como permiso de sistema', function () {
    $permission = Permission::query()->where('code', 'unload_receptions.weigh')->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('unload_receptions')
        ->and($permission->action)->toBe('weigh')
        ->and($permission->tenant_organization_id)->toBeNull()
        ->and($permission->is_system)->toBeTrue()
        ->and($permission->is_critical)->toBeFalse()
        ->and($permission->priority_level)->toBe(2);
});

test('data-model §8: unload_receptions.weigh solo para OPERACIONES y ADMINISTRADOR', function () {
    expect(s15RoleCodes('OPERACIONES'))->toContain('unload_receptions.weigh')
        ->and(s15RoleCodes('ADMINISTRADOR'))->toContain('unload_receptions.weigh')
        ->and(s15RoleCodes('LOGÍSTICA'))->not->toContain('unload_receptions.weigh')
        ->and(s15RoleCodes('CONDUCTOR_AUXILIAR'))->not->toContain('unload_receptions.weigh');
});

test('R6: los seeders son idempotentes con el permiso nuevo', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect(Permission::query()->where('code', 'unload_receptions.weigh')->count())->toBe(1);
});

test('R6: DocumentSequence::MANIFEST_UNLOAD numera por organización receptora y año', function () {
    $organization = App\Models\Organization::factory()->create();

    $values = DB::transaction(fn () => [
        DocumentSequence::next($organization->id, DocumentSequence::MANIFEST_UNLOAD, 2026),
        DocumentSequence::next($organization->id, DocumentSequence::MANIFEST_UNLOAD, 2026),
        DocumentSequence::next($organization->id, DocumentSequence::MANIFEST_LOAD, 2026),
    ]);

    expect(DocumentSequence::MANIFEST_UNLOAD)->toBe('MANIFEST_UNLOAD')
        ->and($values)->toBe([1, 2, 1]);
});

test('T029 (T9): la tolerancia usa organizations.update_unload_tolerance, solo de ADMINISTRADOR; organizations.update ya no se siembra', function () {
    $permission = Permission::query()->where('code', 'organizations.update_unload_tolerance')->first();

    expect($permission)->not->toBeNull()
        ->and($permission->module)->toBe('organizations')
        ->and($permission->action)->toBe('update_unload_tolerance')
        ->and($permission->priority_level)->toBe(2)
        ->and(Permission::query()->where('code', 'organizations.update')->exists())->toBeFalse()
        ->and(s15RoleCodes('ADMINISTRADOR'))->toContain('organizations.update_unload_tolerance')
        ->and(s15RoleCodes('OPERACIONES'))->not->toContain('organizations.update_unload_tolerance')
        ->and(s15RoleCodes('LOGÍSTICA'))->not->toContain('organizations.update_unload_tolerance');
});

test('T029 (T9): en una base ya sembrada, el permiso anterior organizations.update se retira (sin borrar la fila)', function () {
    $old = Permission::query()->create([
        'code' => 'organizations.update', 'name' => 'Modificar la configuración de la propia organización', 'module' => 'organizations', 'action' => 'update',
        'scope' => 'tenant', 'is_system' => true, 'is_active' => true, 'is_critical' => false, 'priority_level' => 2,
    ]);
    $administrador = Role::query()->where('code', 'ADMINISTRADOR')->firstOrFail();
    App\Models\RolePermission::query()->create(['role_id' => $administrador->id, 'permission_id' => $old->id, 'is_active' => true]);

    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    expect($old->fresh()->is_active)->toBeFalse()
        ->and(App\Models\RolePermission::query()->where('role_id', $administrador->id)->where('permission_id', $old->id)->sole()->is_active)->toBeFalse()
        ->and(s15RoleCodes('ADMINISTRADOR'))->not->toContain('organizations.update');
});
