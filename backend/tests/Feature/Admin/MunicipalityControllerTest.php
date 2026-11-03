<?php

use App\Models\Department;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;

// Catálogo Maestro "Municipios" (Batch 1/3, DANE) -- gateado por
// MunicipalityPolicy -> User::hasPermission() ('geography.read'/'geography.manage').
// Solo lectura desde la UI/API. `index` filtra en cascada por `department_id`.

function actorWithMunicipalityPermission(array $codes, bool $platformStaff = false, ?int $tenantOrganizationId = null): User
{
    // Catálogos globales gestionados solo por EcoLink (decisión del usuario, 2026-11-03):
    // la escritura exige ADEMÁS isPlatformStaff() -- `$platformStaff` ubica al actor en el tenant plataforma.
    if ($platformStaff) {
        $tenantOrganizationId = (Organization::query()->where('is_platform_tenant', true)->first()
            ?? Organization::factory()->create(['is_platform_tenant' => true]))->id;
    }

    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);
    $grantRole = Role::factory()->create();

    foreach ($codes as $code) {
        $permission = Permission::query()->firstOrCreate(['code' => $code], [
            'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
            'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
        ]);
        RolePermission::query()->create(['role_id' => $grantRole->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $grantRole->id, 'is_active' => true]);

    return $actor;
}

test('index respeta geography.read', function () {
    Municipality::factory()->create();

    $noPermission = User::factory()->create();
    $this->actingAs($noPermission)->getJson('/api/admin/municipalities')->assertForbidden();

    $reader = actorWithMunicipalityPermission(['geography.read']);
    $this->actingAs($reader)->getJson('/api/admin/municipalities')->assertOk();
});

test('index filtra en cascada por department_id', function () {
    $antioquia = Department::factory()->create();
    $cundinamarca = Department::factory()->create();

    $ownMunicipality = Municipality::factory()->create(['department_id' => $antioquia->id]);
    $otherMunicipality = Municipality::factory()->create(['department_id' => $cundinamarca->id]);

    $actor = actorWithMunicipalityPermission(['geography.read']);

    $response = $this->actingAs($actor)->getJson("/api/admin/municipalities?department_id={$antioquia->id}")->assertOk();

    $names = collect($response->json('data'))->pluck('name');
    expect($names)->toContain($ownMunicipality->name)->not->toContain($otherMunicipality->name);
});

test('show devuelve el municipio', function () {
    $municipality = Municipality::factory()->create();
    $actor = actorWithMunicipalityPermission(['geography.read']);

    $this->actingAs($actor)->getJson("/api/admin/municipalities/{$municipality->id}")
        ->assertOk()
        ->assertJsonPath('municipality.id', $municipality->id);
});

test('activate/deactivate respetan geography.manage y cambian is_active', function () {
    $municipality = Municipality::factory()->create(['is_active' => true]);
    $actor = actorWithMunicipalityPermission(['geography.manage'], platformStaff: true);

    $this->actingAs($actor)->postJson("/api/admin/municipalities/{$municipality->id}/deactivate")
        ->assertOk()
        ->assertJsonPath('municipality.is_active', false);

    $this->actingAs($actor)->postJson("/api/admin/municipalities/{$municipality->id}/activate")
        ->assertOk()
        ->assertJsonPath('municipality.is_active', true);
});

test('activate/deactivate sin geography.manage devuelven 403', function () {
    $municipality = Municipality::factory()->create();
    $actor = User::factory()->create();

    $this->actingAs($actor)->postJson("/api/admin/municipalities/{$municipality->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/municipalities/{$municipality->id}/deactivate")->assertForbidden();
});

// Catálogos globales gestionados solo por EcoLink (decisión del usuario, 2026-11-03).

test('un admin de organización cliente con geography.manage NO puede activar/desactivar (solo platform staff)', function () {
    $item = Municipality::factory()->create(['is_active' => true]);
    $clientAdmin = actorWithMunicipalityPermission(['geography.read', 'geography.manage'], tenantOrganizationId: Organization::factory()->create()->id);

    $this->actingAs($clientAdmin)->postJson("/api/admin/municipalities/{$item->id}/activate")->assertForbidden();
    $this->actingAs($clientAdmin)->postJson("/api/admin/municipalities/{$item->id}/deactivate")->assertForbidden();

    expect($item->fresh()->is_active)->toBeTrue();
});

test('un admin de organización cliente con geography.read sigue pudiendo leer el catálogo', function () {
    $item = Municipality::factory()->create();
    $clientAdmin = actorWithMunicipalityPermission(['geography.read'], tenantOrganizationId: Organization::factory()->create()->id);

    $this->actingAs($clientAdmin)->getJson('/api/admin/municipalities')->assertOk();
    $this->actingAs($clientAdmin)->getJson("/api/admin/municipalities/{$item->id}")->assertOk();
});
