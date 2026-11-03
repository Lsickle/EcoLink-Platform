<?php

use App\Models\GenerationFrequency;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;

// Catálogo Maestro "Frecuencia de Generación" (Módulo Residuos, núcleo) --
// gateado por GenerationFrequencyPolicy -> User::hasPermission()
// ('generation_frequencies.read'/'generation_frequencies.manage'). CRUD
// completo, catálogo 100% global -- mismo patrón exacto que
// PhysicalStateController.

function actorWithGenerationFrequencyPermission(array $codes, bool $platformStaff = false, ?int $tenantOrganizationId = null): User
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

test('index respeta generation_frequencies.read', function () {
    GenerationFrequency::factory()->create();

    $noPermission = User::factory()->create();
    $this->actingAs($noPermission)->getJson('/api/admin/generation-frequencies')->assertForbidden();

    $reader = actorWithGenerationFrequencyPermission(['generation_frequencies.read']);
    $this->actingAs($reader)->getJson('/api/admin/generation-frequencies')->assertOk();
});

test('store crea una frecuencia de generación nueva (generation_frequencies.manage)', function () {
    $actor = actorWithGenerationFrequencyPermission(['generation_frequencies.manage'], platformStaff: true);

    $response = $this->actingAs($actor)->postJson('/api/admin/generation-frequencies', [
        'code' => 'NEW',
        'name' => 'Frecuencia Nueva',
    ]);

    $response->assertCreated()->assertJsonPath('generation_frequency.code', 'NEW');
});

test('store sin generation_frequencies.manage devuelve 403', function () {
    $actor = User::factory()->create();

    $this->actingAs($actor)->postJson('/api/admin/generation-frequencies', [
        'code' => 'X', 'name' => 'X',
    ])->assertForbidden();
});

test('store rechaza code duplicado', function () {
    GenerationFrequency::factory()->create(['code' => 'DUP']);
    $actor = actorWithGenerationFrequencyPermission(['generation_frequencies.manage'], platformStaff: true);

    $this->actingAs($actor)->postJson('/api/admin/generation-frequencies', [
        'code' => 'DUP', 'name' => 'Otro nombre',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('update edita una frecuencia de generación (generation_frequencies.manage)', function () {
    $generationFrequency = GenerationFrequency::factory()->create();
    $actor = actorWithGenerationFrequencyPermission(['generation_frequencies.manage'], platformStaff: true);

    $this->actingAs($actor)->putJson("/api/admin/generation-frequencies/{$generationFrequency->id}", ['name' => 'Nombre editado'])
        ->assertOk()
        ->assertJsonPath('generation_frequency.name', 'Nombre editado');
});

test('activate/deactivate respetan generation_frequencies.manage y cambian is_active', function () {
    $generationFrequency = GenerationFrequency::factory()->create(['is_active' => true]);
    $actor = actorWithGenerationFrequencyPermission(['generation_frequencies.manage'], platformStaff: true);

    $this->actingAs($actor)->postJson("/api/admin/generation-frequencies/{$generationFrequency->id}/deactivate")
        ->assertOk()
        ->assertJsonPath('generation_frequency.is_active', false);

    $this->actingAs($actor)->postJson("/api/admin/generation-frequencies/{$generationFrequency->id}/activate")
        ->assertOk()
        ->assertJsonPath('generation_frequency.is_active', true);
});

test('seed real de 4 valores confirmados', function () {
    $this->seed(\Database\Seeders\GenerationFrequencySeeder::class);

    $codes = GenerationFrequency::query()->pluck('code')->sort()->values()->all();
    expect($codes)->toBe(['DAILY', 'MONTHLY', 'OCCASIONAL', 'WEEKLY']);
});

// Catálogos globales gestionados solo por EcoLink (decisión del usuario, 2026-11-03).

test('un admin de organización cliente con generation_frequencies.manage NO puede crear/editar/activar/desactivar (solo platform staff)', function () {
    $item = GenerationFrequency::factory()->create(['is_active' => true]);
    $clientAdmin = actorWithGenerationFrequencyPermission(['generation_frequencies.read', 'generation_frequencies.manage'], tenantOrganizationId: Organization::factory()->create()->id);

    $this->actingAs($clientAdmin)->postJson('/api/admin/generation-frequencies', ['code' => 'X', 'name' => 'X'])->assertForbidden();
    $this->actingAs($clientAdmin)->putJson("/api/admin/generation-frequencies/{$item->id}", ['name' => 'Y'])->assertForbidden();
    $this->actingAs($clientAdmin)->postJson("/api/admin/generation-frequencies/{$item->id}/activate")->assertForbidden();
    $this->actingAs($clientAdmin)->postJson("/api/admin/generation-frequencies/{$item->id}/deactivate")->assertForbidden();

    expect($item->fresh()->is_active)->toBeTrue();
});

test('un admin de organización cliente con generation_frequencies.read sigue pudiendo leer el catálogo', function () {
    $item = GenerationFrequency::factory()->create();
    $clientAdmin = actorWithGenerationFrequencyPermission(['generation_frequencies.read'], tenantOrganizationId: Organization::factory()->create()->id);

    $this->actingAs($clientAdmin)->getJson('/api/admin/generation-frequencies')->assertOk();
    $this->actingAs($clientAdmin)->getJson("/api/admin/generation-frequencies/{$item->id}")->assertOk();
});
