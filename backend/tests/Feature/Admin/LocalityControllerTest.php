<?php

use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;

// Catálogo Maestro "Localidades" (Batch 1/3, solo Bogotá D.C. en la
// práctica) -- gateado por LocalityPolicy -> User::hasPermission()
// ('geography.read'/'geography.manage'). Solo lectura desde la UI/API.
// `index` filtra en cascada por `municipality_id`.

function actorWithLocalityPermission(array $codes, bool $platformStaff = false, ?int $tenantOrganizationId = null): User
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
    Locality::factory()->create();

    $noPermission = User::factory()->create();
    $this->actingAs($noPermission)->getJson('/api/admin/localities')->assertForbidden();

    $reader = actorWithLocalityPermission(['geography.read']);
    $this->actingAs($reader)->getJson('/api/admin/localities')->assertOk();
});

test('index filtra en cascada por municipality_id', function () {
    $bogota = Municipality::factory()->create();
    $otherMunicipality = Municipality::factory()->create();

    $ownLocality = Locality::factory()->create(['municipality_id' => $bogota->id]);
    $otherLocality = Locality::factory()->create(['municipality_id' => $otherMunicipality->id]);

    $actor = actorWithLocalityPermission(['geography.read']);

    $response = $this->actingAs($actor)->getJson("/api/admin/localities?municipality_id={$bogota->id}")->assertOk();

    $names = collect($response->json('data'))->pluck('name');
    expect($names)->toContain($ownLocality->name)->not->toContain($otherLocality->name);
});

test('show devuelve la localidad', function () {
    $locality = Locality::factory()->create();
    $actor = actorWithLocalityPermission(['geography.read']);

    $this->actingAs($actor)->getJson("/api/admin/localities/{$locality->id}")
        ->assertOk()
        ->assertJsonPath('locality.id', $locality->id);
});

test('activate/deactivate respetan geography.manage y cambian is_active', function () {
    $locality = Locality::factory()->create(['is_active' => true]);
    $actor = actorWithLocalityPermission(['geography.manage'], platformStaff: true);

    $this->actingAs($actor)->postJson("/api/admin/localities/{$locality->id}/deactivate")
        ->assertOk()
        ->assertJsonPath('locality.is_active', false);

    $this->actingAs($actor)->postJson("/api/admin/localities/{$locality->id}/activate")
        ->assertOk()
        ->assertJsonPath('locality.is_active', true);
});

test('activate/deactivate sin geography.manage devuelven 403', function () {
    $locality = Locality::factory()->create();
    $actor = User::factory()->create();

    $this->actingAs($actor)->postJson("/api/admin/localities/{$locality->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/localities/{$locality->id}/deactivate")->assertForbidden();
});

// Catálogos globales gestionados solo por EcoLink (decisión del usuario, 2026-11-03).

test('un admin de organización cliente con geography.manage NO puede activar/desactivar (solo platform staff)', function () {
    $item = Locality::factory()->create(['is_active' => true]);
    $clientAdmin = actorWithLocalityPermission(['geography.read', 'geography.manage'], tenantOrganizationId: Organization::factory()->create()->id);

    $this->actingAs($clientAdmin)->postJson("/api/admin/localities/{$item->id}/activate")->assertForbidden();
    $this->actingAs($clientAdmin)->postJson("/api/admin/localities/{$item->id}/deactivate")->assertForbidden();

    expect($item->fresh()->is_active)->toBeTrue();
});

test('un admin de organización cliente con geography.read sigue pudiendo leer el catálogo', function () {
    $item = Locality::factory()->create();
    $clientAdmin = actorWithLocalityPermission(['geography.read'], tenantOrganizationId: Organization::factory()->create()->id);

    $this->actingAs($clientAdmin)->getJson('/api/admin/localities')->assertOk();
    $this->actingAs($clientAdmin)->getJson("/api/admin/localities/{$item->id}")->assertOk();
});
