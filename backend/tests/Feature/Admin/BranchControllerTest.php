<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\BranchType;
use App\Models\Department;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationContact;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;

// CRUD de Sedes (Branches) vs. Figma. Acceso DUAL (a diferencia de
// OrganizationController, exclusivo de platform staff): platform staff
// gestiona TODAS las sedes, un admin de tenant solo las de su propia
// organización -- ver Branch::isAccessibleBy()/BranchPolicy.

function branchActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    if ($codes !== []) {
        $role = Role::factory()->create();

        foreach ($codes as $code) {
            $permission = Permission::query()->firstOrCreate(['code' => $code], [
                'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
                'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
            ]);
            RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
        }

        UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);
    }

    return $actor;
}

function branchPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return branchActor($codes, $platform->id);
}

/**
 * País/departamento/municipio coherentes para crear una sede por la API: son
 * obligatorios desde 2026-11-02 (decisión del usuario). El municipio no tiene
 * localidades, así que la localidad no aplica.
 *
 * @return array{country_id: int, department_id: int, municipality_id: int}
 */
function branchGeography(): array
{
    $municipality = Municipality::factory()->create();

    return [
        'country_id' => $municipality->department->country_id,
        'department_id' => $municipality->department_id,
        'municipality_id' => $municipality->id,
    ];
}

const BRANCH_ALL_PERMISSIONS = ['branches.read', 'branches.create', 'branches.update', 'branches.activate', 'branches.deactivate'];

// ---- Aislamiento tenant vs. platform staff (9 endpoints) ----

// Pedidos del usuario (2026-08-14) sobre el formulario de creación de sede.

/**
 * Los campos de capacidad y licencia ambiental ahora dependen del ROL DE
 * NEGOCIO de la organización (2026-08-14): sin un rol que los habilite el
 * backend los descarta en silencio. Los tests que los ejercitan necesitan una
 * organización con el rol correspondiente.
 */
function branchOrganizationWithRole(string $code): Organization
{
    $organization = Organization::factory()->create();
    $role = BusinessRole::query()->firstOrCreate(['code' => $code], [
        'name' => $code, 'is_active' => true,
    ]);
    $organization->businessRoles()->attach($role->id, ['is_active' => true]);

    return $organization;
}

test('store exige dirección: una sede sin dirección no sirve para recolección ni manifiestos', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Sede Sin Dirección',
    ])->assertStatus(422)->assertJsonValidationErrors('address');
});

// Dirección completa OBLIGATORIA al crear y al editar (decisión del usuario,
// 2026-11-02): país, departamento, municipio, localidad cuando el municipio
// tiene localidades, y dirección -- se usarán en certificados, manifiestos y
// en la programación de servicios. El teléfono sigue opcional.

test('store exige país, departamento y municipio', function (string $field) {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $payload = [...branchGeography(), 'branch_type_id' => $branchType->id, 'name' => 'Sede', 'address' => 'Calle 1'];
    unset($payload[$field]);

    $this->actingAs($actor)->postJson('/api/admin/branches', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with(['country_id', 'department_id', 'municipality_id']);

test('store exige localidad solo si el municipio tiene localidades', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);
    $geography = branchGeography();
    $locality = Locality::factory()->create(['municipality_id' => $geography['municipality_id']]);

    $this->actingAs($actor)->postJson('/api/admin/branches', [
        ...$geography, 'branch_type_id' => $branchType->id, 'name' => 'Sede Sin Localidad', 'address' => 'Calle 1',
    ])->assertUnprocessable()->assertJsonValidationErrors('locality_id');

    $this->actingAs($actor)->postJson('/api/admin/branches', [
        ...$geography, 'locality_id' => $locality->id,
        'branch_type_id' => $branchType->id, 'name' => 'Sede Con Localidad', 'address' => 'Calle 1',
    ])->assertCreated();
});

test('update no permite vaciar la dirección ni la geografía', function (string $field) {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id, ...branchGeography(), 'address' => 'Calle 1']);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [$field => null])
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with(['country_id', 'department_id', 'municipality_id', 'address']);

test('update exige localidad al pasar a un municipio que tiene localidades', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id, ...branchGeography(), 'address' => 'Calle 1']);
    $actor = branchActor(['branches.update'], $organization->id);
    $geography = branchGeography();
    Locality::factory()->create(['municipality_id' => $geography['municipality_id']]);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [...$geography, 'locality_id' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('locality_id');
});

// Una edición que NO toca la dirección (p. ej. solo el nombre, por la API)
// sigue funcionando en sedes viejas incompletas: la regla aplica a lo que se
// envía, y el formulario de edición siempre envía la dirección completa.
test('update sin campos de dirección sigue editando parcialmente las sedes viejas incompletas', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'name' => 'Nombre Editado',
    ])->assertOk();
});

test('store fuerza status=ACTIVE e is_active=true, ignorando lo que mande el cliente', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    // El formulario dejó de preguntar estos campos al crear; si igual llegan
    // (cliente viejo, llamada directa), no deben poder crear una sede nacida
    // suspendida o inactiva.
    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Sede Forzada', 'address' => 'Calle 1 # 2-3',
        'status' => 'SUSPENDED', 'is_active' => false,
    ])->assertCreated()
        ->assertJsonPath('branch.status', 'ACTIVE')
        ->assertJsonPath('branch.is_active', true);
});

// Decisión del usuario, 2026-11-02 (UX-12 sigue abierto): la sede tiene un
// solo control visible, `is_active`. `status` deja de ser editable y se deriva
// de `is_active`; la columna queda reservada para una regla futura.
test('update ignora status del cliente y lo deriva de is_active', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'ACTIVE', 'is_active' => true]);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'status' => 'SUSPENDED', 'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('branch.status', 'INACTIVE')
        ->assertJsonPath('branch.is_active', false);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'status' => 'INACTIVE', 'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('branch.status', 'ACTIVE')
        ->assertJsonPath('branch.is_active', true);
});

test('update sin is_active no toca status', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'INACTIVE', 'is_active' => false]);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'name' => 'Nombre Editado', 'status' => 'ACTIVE',
    ])->assertOk()
        ->assertJsonPath('branch.status', 'INACTIVE')
        ->assertJsonPath('branch.is_active', false);
});

test('todos los endpoints devuelven 403 sin el permiso branches.* correspondiente', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $actor = branchActor([], $organization->id);

    $this->actingAs($actor)->getJson('/api/admin/branches')->assertForbidden();
    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),])->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/deactivate")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/users")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/contacts")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/activity")->assertForbidden();
});

test('un admin de tenant con permiso NO puede ver/editar sedes de OTRA organización (view/update)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = branchActor(BRANCH_ALL_PERMISSIONS, $ownOrganization->id);

    $this->actingAs($actor)->getJson("/api/admin/branches/{$foreignBranch->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/branches/{$foreignBranch->id}", ['name' => 'Hackeado'])->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$foreignBranch->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$foreignBranch->id}/deactivate")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$foreignBranch->id}/users")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$foreignBranch->id}/contacts")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/branches/{$foreignBranch->id}/activity")->assertForbidden();
});

test('platform staff SÍ puede ver/editar sedes de CUALQUIER organización', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $actor = branchPlatformStaffActor(BRANCH_ALL_PERMISSIONS);

    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}")->assertOk();
    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", ['name' => 'Renombrada'])->assertOk();
});

test('index acota el listado a la organización del actor cuando NO es platform staff, e ignora organization_id del query', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();

    $ownBranch = Branch::factory()->create(['organization_id' => $ownOrganization->id]);
    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);

    $actor = branchActor(['branches.read'], $ownOrganization->id);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/branches?organization_id={$otherOrganization->id}")
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($ownBranch->id)->not->toContain($foreignBranch->id);
});

test('index respeta organization_id del query SOLO para platform staff', function () {
    $organizationA = Organization::factory()->create();
    $organizationB = Organization::factory()->create();

    $branchA = Branch::factory()->create(['organization_id' => $organizationA->id]);
    $branchB = Branch::factory()->create(['organization_id' => $organizationB->id]);

    $actor = branchPlatformStaffActor(['branches.read']);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/branches?organization_id={$organizationA->id}")
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($branchA->id)->not->toContain($branchB->id);
});

test('index() eager-carga organization/municipality por fila (regresión: el listado mostraba "—" siempre)', function () {
    $organization = Organization::factory()->create(['legal_name' => 'Industrias de Prueba S.A.S.']);
    $municipality = Municipality::factory()->create(['name' => 'CIUDAD DE PRUEBA']);
    Branch::factory()->create(['organization_id' => $organization->id, 'municipality_id' => $municipality->id]);

    $actor = branchPlatformStaffActor(['branches.read']);

    $response = $this->actingAs($actor)->getJson('/api/admin/branches')->assertOk();

    $row = collect($response->json('data'))->firstWhere('organization_id', $organization->id);
    expect($row['organization']['legal_name'])->toBe('Industrias de Prueba S.A.S.')
        ->and($row['municipality']['name'])->toBe('CIUDAD DE PRUEBA');
});

// ---- store(): anti-role-smuggling ----

test('store fuerza organization_id del actor para un admin de tenant, ignorando el payload (rechaza role-smuggling)', function () {
    $ownOrganization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();

    $actor = branchActor(['branches.create'], $ownOrganization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'organization_id' => $otherOrganization->id,
        'branch_type_id' => $branchType->id,
        'code' => 'SEDE-01',
        'name' => 'Sede de Prueba',
    ])->assertCreated();

    $branch = Branch::query()->where('code', 'SEDE-01')->firstOrFail();
    expect($branch->organization_id)->toBe($ownOrganization->id)
        ->and($branch->organization_id)->not->toBe($otherOrganization->id)
        ->and($branch->created_by)->toBe($actor->id);

    $response->assertJsonPath('branch.organization_id', $ownOrganization->id);

    expect(SecurityLog::query()->where('event_type', 'BRANCH_CREATED')->where('metadata->branch_id', $branch->id)->exists())->toBeTrue();
});

test('store exige organization_id explícito para platform staff (422 si falta)', function () {
    $branchType = BranchType::factory()->create();
    $actor = branchPlatformStaffActor(['branches.create']);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id,
        'code' => 'SEDE-02',
        'name' => 'Sede Sin Organización',
    ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

test('store con platform staff crea la sede en la organización indicada', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchPlatformStaffActor(['branches.create']);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'organization_id' => $organization->id,
        'branch_type_id' => $branchType->id,
        'code' => 'SEDE-03',
        'name' => 'Sede Plataforma',
    ])->assertCreated()->assertJsonPath('branch.organization_id', $organization->id);
});

// ---- unicidad de code excluye soft-deletes ----

test('code es único por organización y EXCLUYE sedes soft-eliminadas', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'DUP-01', 'name' => 'Primera',
    ])->assertCreated();

    // duplicado en la MISMA organización -> 422.
    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'DUP-01', 'name' => 'Segunda',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');

    $existing = Branch::query()->where('code', 'DUP-01')->firstOrFail();
    $existing->delete();

    // tras soft-delete, el code queda libre de nuevo.
    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'DUP-01', 'name' => 'Tercera',
    ])->assertCreated();
});

test('store crea la sede exitosamente sin code (esquema-bd: branches.code VARCHAR(50) NULL, RN-BRA-004 / T-04)', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'name' => 'Sede Sin Código',
    ])->assertCreated();

    expect($response->json('branch.code'))->toBeNull();
});

test('dos sedes SIN code en la misma organización no chocan con el índice único parcial (varios NULL no colisionan)', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'name' => 'Primera Sin Código',
    ])->assertCreated();

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'name' => 'Segunda Sin Código',
    ])->assertCreated();
});

test('el mismo code SÍ puede repetirse en organizaciones DISTINTAS', function () {
    $organizationA = Organization::factory()->create();
    $organizationB = Organization::factory()->create();
    $branchType = BranchType::factory()->create();

    $actorA = branchActor(['branches.create'], $organizationA->id);
    $actorB = branchActor(['branches.create'], $organizationB->id);

    $this->actingAs($actorA)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'COMPARTIDO', 'name' => 'Sede A',
    ])->assertCreated();

    $this->actingAs($actorB)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'COMPARTIDO', 'name' => 'Sede B',
    ])->assertCreated();
});

// ---- update(): organization_id no editable ----

test('update ignora cambios a organization_id (no editable tras creación)', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'organization_id' => $otherOrganization->id,
        'name' => 'Nombre Actualizado',
    ])->assertOk()->assertJsonPath('branch.name', 'Nombre Actualizado');

    expect($branch->fresh()->organization_id)->toBe($organization->id);
    expect(SecurityLog::query()->where('event_type', 'BRANCH_UPDATED')->where('metadata->branch_id', $branch->id)->exists())->toBeTrue();
});

// ---- coherencia de la cadena geográfica ----

test('store rechaza con 422 una cadena geográfica incoherente (municipio que no pertenece al departamento)', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $departmentA = Department::factory()->create();
    $departmentB = Department::factory()->create();
    $municipalityOfB = Municipality::factory()->create(['department_id' => $departmentB->id]);

    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', ['address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'GEO-01', 'name' => 'Sede Geo',
        'country_id' => $departmentA->country_id,
        'department_id' => $departmentA->id,
        'municipality_id' => $municipalityOfB->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('municipality_id');
});

// ---- activate()/deactivate(): permiso específico, no solo `update` ----

test('activate/deactivate exigen el permiso específico -- branches.update en exclusiva NO basta', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/deactivate")->assertForbidden();
});

test('activate/deactivate togglean status/is_active y registran auditoría', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'ACTIVE', 'is_active' => true]);

    $actor = branchActor(['branches.update', 'branches.activate', 'branches.deactivate'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/deactivate")->assertOk();
    expect($branch->fresh()->status)->toBe('INACTIVE')->and($branch->fresh()->is_active)->toBeFalse();

    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/activate")->assertOk();
    expect($branch->fresh()->status)->toBe('ACTIVE')->and($branch->fresh()->is_active)->toBeTrue();

    expect(SecurityLog::query()->where('event_type', 'BRANCH_ACTIVATED')->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'BRANCH_DEACTIVATED')->exists())->toBeTrue();
});

// ---- users()/contacts()/activity() ----

test('users lista los usuarios cuyo branch_id es la sede', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $inBranch = User::factory()->create(['branch_id' => $branch->id]);
    $outsideBranch = User::factory()->create();

    $actor = branchActor(['branches.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/users")->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($inBranch->id)->not->toContain($outsideBranch->id);
});

test('contacts lista los contactos acotados a ESTA sede, solo vínculos activos', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $activeContact = Person::factory()->create();
    OrganizationContact::factory()->create([
        'organization_id' => $organization->id, 'branch_id' => $branch->id,
        'contact_id' => $activeContact->id, 'is_active' => true,
    ]);

    $revokedContact = Person::factory()->create();
    OrganizationContact::factory()->create([
        'organization_id' => $organization->id, 'branch_id' => $branch->id,
        'contact_id' => $revokedContact->id, 'is_active' => false,
    ]);

    $otherBranchContact = Person::factory()->create();
    OrganizationContact::factory()->create([
        'organization_id' => $organization->id, 'branch_id' => null,
        'contact_id' => $otherBranchContact->id, 'is_active' => true,
    ]);

    $actor = branchActor(['branches.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/contacts")->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($activeContact->id)
        ->not->toContain($revokedContact->id)
        ->not->toContain($otherBranchContact->id);
});

test('contacts() expone un organization_contact_id no nulo y usable para revoke() (regresión: withPivot() sin "id")', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $person = Person::factory()->create();
    $link = OrganizationContact::factory()->create([
        'organization_id' => $organization->id, 'branch_id' => $branch->id,
        'contact_id' => $person->id, 'is_active' => true,
    ]);

    $actor = branchActor(['branches.read', 'contacts.update'], $organization->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/contacts")->assertOk();
    $organizationContactId = collect($response->json('data'))->firstWhere('id', $person->id)['organization_contact_id'] ?? null;

    expect($organizationContactId)->not->toBeNull()->toBe($link->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/organizations/{$organization->id}/contacts/{$organizationContactId}/revoke")
        ->assertOk();

    expect($link->fresh()->is_active)->toBeFalse();
});

test('activity exige AMBOS: audit.read Y accesibilidad de la sede, y filtra por metadata->branch_id', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $otherBranch = Branch::factory()->create(['organization_id' => $organization->id]);

    $noAuditRead = branchActor(['branches.update', 'branches.activate', 'branches.deactivate'], $organization->id);
    $this->actingAs($noAuditRead)->getJson("/api/admin/branches/{$branch->id}/activity")->assertForbidden();

    $actor = branchActor(['branches.update', 'branches.activate', 'branches.deactivate', 'audit.read'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", ['name' => 'Actividad Test'])->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/deactivate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/branches/{$branch->id}/activate")->assertOk();

    // ruido: evento de OTRA sede.
    $this->actingAs($actor)->postJson("/api/admin/branches/{$otherBranch->id}/deactivate")->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}/activity")->assertOk();

    $events = collect($response->json('data'))->pluck('event_type');
    expect($events)->toContain('BRANCH_UPDATED')
        ->and($events)->toContain('BRANCH_ACTIVATED')
        ->and($events)->toContain('BRANCH_DEACTIVATED')
        ->and($events->count())->toBe(3);
});

// ---- Campos que dependen del ROL DE NEGOCIO de la organización ----
// Confirmado por el usuario (2026-08-14): licencia ambiental solo aplica a
// GESTOR; capacidad operativa a GESTOR o SUBGESTOR. Se descartan en SILENCIO
// (no 422) para no romper la edición de sedes que ya los tengan poblados.

test('descarta licencia y capacidad si la organización no es Gestor ni Subgestor', function () {
    $organization = branchOrganizationWithRole('GENERATOR');
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Sede Generador', 'address' => 'Calle 1 # 2-3',
        'environmental_license' => 'LIC-999', 'license_expiration_date' => '2030-01-01',
        'operational_capacity_kg' => 500,
    ])->assertCreated()
        ->assertJsonPath('branch.environmental_license', null)
        ->assertJsonPath('branch.license_expiration_date', null)
        ->assertJsonPath('branch.operational_capacity_kg', null);
});

test('un Subgestor conserva la capacidad pero NO la licencia ambiental', function () {
    $organization = branchOrganizationWithRole('SUBGESTOR');
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Sede Subgestor', 'address' => 'Calle 1 # 2-3',
        'environmental_license' => 'LIC-999',
        'operational_capacity_kg' => 500,
    ])->assertCreated()
        ->assertJsonPath('branch.environmental_license', null)
        ->assertJsonPath('branch.operational_capacity_kg', '500.00');
});

// Caso señalado por el usuario: la relación organización-rol es N:N, así que
// basta con tener AL MENOS UNO de los roles que habilitan cada grupo.
test('una organización Generador Y Gestor conserva ambos grupos de campos', function () {
    $organization = branchOrganizationWithRole('GENERATOR');
    $gestor = BusinessRole::query()->firstOrCreate(['code' => 'GESTOR'], ['name' => 'GESTOR', 'is_active' => true]);
    $organization->businessRoles()->attach($gestor->id, ['is_active' => true]);

    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Sede Mixta', 'address' => 'Calle 1 # 2-3',
        'environmental_license' => 'LIC-123',
        'operational_capacity_kg' => 750,
    ])->assertCreated()
        ->assertJsonPath('branch.environmental_license', 'LIC-123')
        ->assertJsonPath('branch.operational_capacity_kg', '750.00');
});

test('un rol INACTIVO no habilita los campos', function () {
    $organization = Organization::factory()->create();
    $gestor = BusinessRole::query()->firstOrCreate(['code' => 'GESTOR'], ['name' => 'GESTOR', 'is_active' => true]);
    $organization->businessRoles()->attach($gestor->id, ['is_active' => false]);

    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Sede Rol Inactivo', 'address' => 'Calle 1 # 2-3',
        'environmental_license' => 'LIC-777',
    ])->assertCreated()->assertJsonPath('branch.environmental_license', null);
});

// ---- operational_capacity_kg/_liters/_m3 (split de operational_capacity por unidad) ----

test('store acepta cualquier combinación de operational_capacity_kg/_liters/_m3 (todas opcionales)', function () {
    $organization = branchOrganizationWithRole('GESTOR');
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-NONE', 'name' => 'Sin capacidad',
    ])->assertCreated()
        ->assertJsonPath('branch.operational_capacity_kg', null)
        ->assertJsonPath('branch.operational_capacity_liters', null)
        ->assertJsonPath('branch.operational_capacity_m3', null);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-ONE', 'name' => 'Solo KG',
        'operational_capacity_kg' => 500,
    ])->assertCreated()->assertJsonPath('branch.operational_capacity_kg', '500.00');

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-TWO', 'name' => 'KG y litros',
        'operational_capacity_kg' => 500,
        'operational_capacity_liters' => 200,
    ])->assertCreated()
        ->assertJsonPath('branch.operational_capacity_kg', '500.00')
        ->assertJsonPath('branch.operational_capacity_liters', '200.00');

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-THREE', 'name' => 'Las 3 unidades',
        'operational_capacity_kg' => 500,
        'operational_capacity_liters' => 200,
        'operational_capacity_m3' => 3.5,
    ])->assertCreated()
        ->assertJsonPath('branch.operational_capacity_kg', '500.00')
        ->assertJsonPath('branch.operational_capacity_liters', '200.00')
        ->assertJsonPath('branch.operational_capacity_m3', '3.50');
});

test('store rechaza con 422 valores negativos en cualquiera de las 3 unidades de capacidad operativa', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-NEG-KG', 'name' => 'KG negativo',
        'operational_capacity_kg' => -1,
    ])->assertUnprocessable()->assertJsonValidationErrors('operational_capacity_kg');

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-NEG-L', 'name' => 'Litros negativo',
        'operational_capacity_liters' => -1,
    ])->assertUnprocessable()->assertJsonValidationErrors('operational_capacity_liters');

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),'address' => 'Calle 1 # 2-3',
        'branch_type_id' => $branchType->id, 'code' => 'CAP-NEG-M3', 'name' => 'M3 negativo',
        'operational_capacity_m3' => -1,
    ])->assertUnprocessable()->assertJsonValidationErrors('operational_capacity_m3');
});

test('update permite fijar/actualizar las 3 unidades de capacidad operativa de forma independiente', function () {
    $organization = branchOrganizationWithRole('GESTOR');
    $branch = Branch::factory()->create([
        'organization_id' => $organization->id,
        'operational_capacity_kg' => null,
        'operational_capacity_liters' => null,
        'operational_capacity_m3' => null,
    ]);

    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'operational_capacity_liters' => 150.75,
    ])->assertOk()->assertJsonPath('branch.operational_capacity_liters', '150.75');

    expect($branch->fresh()->operational_capacity_kg)->toBeNull();
    expect((float) $branch->fresh()->operational_capacity_liters)->toBe(150.75);
    expect($branch->fresh()->operational_capacity_m3)->toBeNull();
});

test('update rechaza con 422 un valor negativo de capacidad operativa', function () {
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);

    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$branch->id}", [
        'operational_capacity_m3' => -5,
    ])->assertUnprocessable()->assertJsonValidationErrors('operational_capacity_m3');
});

// ---- KPIs ----

test('index calcula los KPIs (total/active/inactive) por is_active, con la MISMA visibilidad que el listado', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();

    Branch::factory()->count(2)->create(['organization_id' => $organization->id, 'status' => 'ACTIVE', 'is_active' => true]);
    Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'INACTIVE', 'is_active' => false]);
    // Fila heredada con un `status` que ya no se edita: cuenta por `is_active`.
    Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'SUSPENDED', 'is_active' => false]);
    Branch::factory()->count(5)->create(['organization_id' => $otherOrganization->id, 'status' => 'ACTIVE', 'is_active' => true]);

    $actor = branchActor(['branches.read'], $organization->id);

    $response = $this->actingAs($actor)->getJson('/api/admin/branches')->assertOk();

    expect($response->json('kpis'))->toBe([
        'total' => 4,
        'active' => 2,
        'inactive' => 2,
    ]);
});

// ---- Sucursal principal ----
// Regla nueva, decisión del usuario (2026-11-02) -- no existía en la spec:
// toda organización con sedes activas tiene EXACTAMENTE una principal; la
// primera que se crea lo es automáticamente; no se desmarca directamente
// (se marca otra); al inactivar la principal pasa a la activa más antigua.

test('la primera sede de una organización nace principal y las siguientes no', function () {
    $organization = Organization::factory()->create();
    $branchType = BranchType::factory()->create();
    $actor = branchActor(['branches.create'], $organization->id);

    $first = $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Primera', 'address' => 'Calle 1',
    ])->assertCreated()->assertJsonPath('branch.is_primary', true);

    $this->actingAs($actor)->postJson('/api/admin/branches', [...branchGeography(),
        'branch_type_id' => $branchType->id, 'name' => 'Segunda', 'address' => 'Calle 2',
        'is_primary' => true,
    ])->assertCreated()->assertJsonPath('branch.is_primary', false);

    expect(Branch::query()->find($first->json('branch.id'))->is_primary)->toBeTrue();
});

test('set-primary marca la sede y desmarca la anterior, con auditoría', function () {
    $organization = Organization::factory()->create();
    $current = Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]);
    $next = Branch::factory()->create(['organization_id' => $organization->id]);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/branches/{$next->id}/set-primary")
        ->assertOk()->assertJsonPath('branch.is_primary', true);

    expect($current->fresh()->is_primary)->toBeFalse()
        ->and($next->fresh()->is_primary)->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'BRANCH_SET_PRIMARY')->where('metadata->branch_id', $next->id)->exists())->toBeTrue();
});

test('set-primary exige branches.update y respeta el aislamiento de tenant', function () {
    $organization = Organization::factory()->create();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $foreign = Branch::factory()->create(['organization_id' => $otherOrganization->id]);

    $this->actingAs(branchActor(['branches.read'], $organization->id))
        ->postJson("/api/admin/branches/{$branch->id}/set-primary")->assertForbidden();
    $this->actingAs(branchActor(['branches.update'], $organization->id))
        ->postJson("/api/admin/branches/{$foreign->id}/set-primary")->assertForbidden();
});

test('una sede inactiva no puede ser principal', function () {
    $organization = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]);
    $inactive = Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'INACTIVE', 'is_active' => false]);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/branches/{$inactive->id}/set-primary")
        ->assertUnprocessable()->assertJsonValidationErrors('is_primary');
});

test('update acepta is_primary=true y rechaza desmarcar la principal directamente', function () {
    $organization = Organization::factory()->create();
    $current = Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]);
    $next = Branch::factory()->create(['organization_id' => $organization->id]);
    $actor = branchActor(['branches.update'], $organization->id);

    $this->actingAs($actor)->putJson("/api/admin/branches/{$current->id}", ['is_primary' => false])
        ->assertUnprocessable()->assertJsonValidationErrors('is_primary');

    $this->actingAs($actor)->putJson("/api/admin/branches/{$next->id}", ['is_primary' => true])
        ->assertOk()->assertJsonPath('branch.is_primary', true);

    expect($current->fresh()->is_primary)->toBeFalse();
});

test('inactivar la principal la pasa a la sede activa más antigua', function (string $via) {
    $organization = Organization::factory()->create();
    $primary = Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]);
    Branch::factory()->create(['organization_id' => $organization->id, 'status' => 'INACTIVE', 'is_active' => false]);
    $oldestActive = Branch::factory()->create(['organization_id' => $organization->id]);
    Branch::factory()->create(['organization_id' => $organization->id]);
    $actor = branchActor(['branches.update', 'branches.deactivate'], $organization->id);

    $via === 'deactivate'
        ? $this->actingAs($actor)->postJson("/api/admin/branches/{$primary->id}/deactivate")->assertOk()
        : $this->actingAs($actor)->putJson("/api/admin/branches/{$primary->id}", ['is_active' => false])->assertOk();

    expect($primary->fresh()->is_primary)->toBeFalse()
        ->and($oldestActive->fresh()->is_primary)->toBeTrue();
})->with(['deactivate', 'update']);

test('inactivar la última sede activa deja la organización sin principal, y reactivarla la recupera', function () {
    $organization = Organization::factory()->create();
    $only = Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]);
    $actor = branchActor(['branches.activate', 'branches.deactivate', 'branches.update'], $organization->id);

    $this->actingAs($actor)->postJson("/api/admin/branches/{$only->id}/deactivate")->assertOk();
    expect($only->fresh()->is_primary)->toBeFalse();

    $this->actingAs($actor)->postJson("/api/admin/branches/{$only->id}/activate")
        ->assertOk()->assertJsonPath('branch.is_primary', true);
});

test('la base de datos impide dos principales en la misma organización', function () {
    $organization = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]);

    expect(fn () => Branch::factory()->create(['organization_id' => $organization->id, 'is_primary' => true]))
        ->toThrow(\Illuminate\Database\UniqueConstraintViolationException::class);
});

// El formulario de edición aplica la misma regla de campos por tipo de
// organización que la creación (licencia: GESTOR; capacidad: GESTOR/SUBGESTOR):
// show() expone los códigos de tipo activos de la organización dueña.
test('show expone los tipos de negocio activos de la organización dueña', function () {
    $organization = branchOrganizationWithRole('GESTOR');
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $actor = branchActor(['branches.read'], $organization->id);

    $this->actingAs($actor)->getJson("/api/admin/branches/{$branch->id}")
        ->assertOk()
        ->assertJsonPath('branch.organization.business_role_codes', ['GESTOR']);
});
