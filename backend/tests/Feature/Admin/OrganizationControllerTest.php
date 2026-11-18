<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\Country;
use App\Models\Department;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationContact;
use App\Models\OrganizationSidebarModule;
use App\Models\OrganizationStatus;
use App\Models\Permission;
use App\Models\Person;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\SidebarModule;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\OrganizationStatusSeeder;

// CRUD de Organizaciones vs. Figma -- pantalla EXCLUSIVA de platform staff
// (OrganizationController::isPlatformStaff(), sin Policy de modelo, mismo
// criterio que InvitationRequestController).

// `organizations.is_platform_tenant` tiene un índice único parcial (D-CER-04:
// exactamente una fila TRUE en todo el sistema) -- reutiliza la misma
// organización plataforma entre llamadas del mismo test en vez de crear una
// nueva cada vez (violaría esa constraint si un test necesita más de un
// actor platform staff).
function platformTenantId(): int
{
    return Organization::query()->where('is_platform_tenant', true)->value('id')
        ?? Organization::factory()->create(['is_platform_tenant' => true])->id;
}

function organizationTestActor(array $codes = [], ?int $tenantId = null): User
{
    $tenantId ??= platformTenantId();
    $actor = User::factory()->create(['tenant_organization_id' => $tenantId]);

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

function nonPlatformOrgActor(): User
{
    return User::factory()->create();
}

function validOrganizationPayload(array $overrides = []): array
{
    $status = OrganizationStatus::factory()->create();
    $country = Country::query()->firstOrCreate(['iso_code' => 'CO'], ['name' => 'Colombia', 'is_active' => true]);

    return array_merge([
        'legal_name' => 'Acme Ambiental S.A.S.',
        'trade_name' => 'Acme',
        'tax_id' => (string) fake()->unique()->numerify('9########'),
        'tax_id_type' => 'NIT',
        'organization_status_id' => $status->id,
        'timezone' => 'America/Bogota',
        'country_code' => $country->iso_code,
        'currency_code' => 'COP',
        'email' => fake()->unique()->safeEmail(),
    ], $overrides);
}

/**
 * Payload de CREACIÓN: el tipo de organización es obligatorio al crear
 * (RN-003, decisión del usuario 2026-11-02). Para editar se sigue usando
 * `validOrganizationPayload()`: los tipos se gestionan aparte en el detalle.
 */
function validNewOrganizationPayload(array $overrides = []): array
{
    return validOrganizationPayload($overrides + ['business_role_ids' => [BusinessRole::factory()->create()->id]]);
}

// ---- Gate: exclusivo de platform staff ----

test('todos los endpoints devuelven 403 para un actor que NO es platform staff', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();
    $actor = nonPlatformOrgActor();

    $this->actingAs($actor)->getJson('/api/admin/organizations')->assertForbidden();
    $this->actingAs($actor)->getJson('/api/admin/organizations/search')->assertForbidden();
    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload())->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")->assertForbidden();
    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload())->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/activate")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/deactivate")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/branches")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/contacts")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/users")->assertForbidden();
    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/activity")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/assign")->assertForbidden();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/revoke")->assertForbidden();

    expect(Organization::query()->where('legal_name', 'Acme Ambiental S.A.S.')->exists())->toBeFalse();
});

// ---- index(): filtros, KPIs, type/primary_branch ----

test('index filtra por search (legal_name/trade_name/tax_id)', function () {
    $actor = organizationTestActor();

    $match = Organization::factory()->create(['legal_name' => 'Reciclajes Buscador S.A.S.']);
    $matchByTaxId = Organization::factory()->create(['tax_id' => 'BUSCADOR-900']);
    $noise = Organization::factory()->create(['legal_name' => 'Otra Cosa S.A.S.', 'tax_id' => '111222333']);

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations?search=buscador')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($match->id)
        ->and($ids)->toContain($matchByTaxId->id)
        ->and($ids)->not->toContain($noise->id);
});

test('index filtra por status (código de organization_statuses)', function () {
    $actor = organizationTestActor();

    $wanted = OrganizationStatus::factory()->create(['code' => 'FILTRO_STATUS_TEST']);
    $other = OrganizationStatus::factory()->create();

    $match = Organization::factory()->create(['organization_status_id' => $wanted->id]);
    $noise = Organization::factory()->create(['organization_status_id' => $other->id]);

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations?status=FILTRO_STATUS_TEST')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($match->id)->not->toContain($noise->id);
});

test('index filtra por business_role (código, solo asignaciones activas)', function () {
    $actor = organizationTestActor();

    $businessRole = BusinessRole::factory()->create(['code' => 'FILTRO_BR_TEST']);

    $withActiveRole = Organization::factory()->create();
    OrganizationBusinessRole::query()->create([
        'organization_id' => $withActiveRole->id, 'business_role_id' => $businessRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);

    $withInactiveRole = Organization::factory()->create();
    OrganizationBusinessRole::query()->create([
        'organization_id' => $withInactiveRole->id, 'business_role_id' => $businessRole->id, 'is_active' => false, 'assigned_at' => now(),
    ]);

    $withoutRole = Organization::factory()->create();

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations?business_role=FILTRO_BR_TEST')->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($withActiveRole->id)
        ->and($ids)->not->toContain($withInactiveRole->id)
        ->and($ids)->not->toContain($withoutRole->id);
});

test('index filtra por department/municipality (vía sedes activas)', function () {
    $actor = organizationTestActor();

    $department = Department::factory()->create();
    $municipality = Municipality::factory()->create(['department_id' => $department->id]);

    $match = Organization::factory()->create();
    Branch::factory()->create([
        'organization_id' => $match->id, 'is_active' => true,
        'department_id' => $department->id, 'municipality_id' => $municipality->id,
    ]);

    $noise = Organization::factory()->create();
    Branch::factory()->create(['organization_id' => $noise->id, 'is_active' => true]);

    $byDepartment = $this->actingAs($actor)->getJson("/api/admin/organizations?department={$department->id}")->assertOk();
    $byMunicipality = $this->actingAs($actor)->getJson("/api/admin/organizations?municipality={$municipality->id}")->assertOk();

    expect(collect($byDepartment->json('data'))->pluck('id'))->toContain($match->id)->not->toContain($noise->id);
    expect(collect($byMunicipality->json('data'))->pluck('id'))->toContain($match->id)->not->toContain($noise->id);
});

// `primary_branch` sale de la sede MARCADA como principal (`branches.is_primary`,
// decisión del usuario 2026-11-02), ya no de la sede activa de menor id.
test('index expone type (business_roles activos) y primary_branch (la sede marcada como principal)', function () {
    $actor = organizationTestActor();

    $businessRole = BusinessRole::factory()->create(['name' => 'Gestor de Prueba']);
    $organization = Organization::factory()->create();
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id, 'business_role_id' => $businessRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);

    $department = Department::factory()->create();
    $municipality = Municipality::factory()->create(['department_id' => $department->id, 'name' => 'Municipio Principal']);

    // La más antigua NO es la principal: antes ganaba ella por tener menor id.
    Branch::factory()->create(['organization_id' => $organization->id, 'is_active' => true]);
    Branch::factory()->create([
        'organization_id' => $organization->id, 'is_active' => true, 'is_primary' => true,
        'department_id' => $department->id, 'municipality_id' => $municipality->id,
    ]);

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations')->assertOk();

    $row = collect($response->json('data'))->firstWhere('id', $organization->id);
    expect($row['type'])->toBe(['Gestor de Prueba'])
        ->and($row['primary_branch']['municipality']['name'])->toBe('Municipio Principal')
        ->and($row['primary_branch']['department']['id'])->toBe($department->id);
});

test('index calcula los KPIs con las 5 organization_statuses reales (una fila por cada una, aunque tengan 0 organizaciones)', function () {
    $this->seed(OrganizationStatusSeeder::class);

    $active = OrganizationStatus::query()->where('code', 'ACT')->firstOrFail();
    $prospect = OrganizationStatus::query()->where('code', 'PRO')->firstOrFail();

    $platform = Organization::factory()->create(['is_platform_tenant' => true, 'organization_status_id' => $active->id]);
    $actor = organizationTestActor(tenantId: $platform->id);

    Organization::factory()->count(2)->create(['organization_status_id' => $active->id]);
    Organization::factory()->create(['organization_status_id' => $prospect->id]);

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations')->assertOk();

    $kpis = collect($response->json('kpis'))->keyBy('code');
    expect($kpis)->toHaveCount(5)
        // +1 en ACT por la propia organización plataforma del actor.
        ->and($kpis['ACT']['count'])->toBe(3)
        ->and($kpis['PRO']['count'])->toBe(1)
        ->and($kpis['SUS']['count'])->toBe(0)
        ->and($kpis['INA']['count'])->toBe(0)
        ->and($kpis['BLO']['count'])->toBe(0);
});

// Cierra el gap declarado en OrganizationsListScreen.tsx: las columnas
// Sucursales/Contactos/Usuarios del listado salían siempre en "—" porque
// index() no traía estos conteos. Mismo criterio de conteo que show().
test('index trae por fila los mismos 3 conteos que show()', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['legal_name' => 'Conteos Listado S.A.S.']);

    Branch::factory()->count(2)->create(['organization_id' => $organization->id, 'is_active' => true]);
    Branch::factory()->create(['organization_id' => $organization->id, 'is_active' => false]);
    OrganizationContact::factory()->count(3)->create(['organization_id' => $organization->id, 'is_active' => true]);
    OrganizationContact::factory()->create(['organization_id' => $organization->id, 'is_active' => false]);
    User::factory()->count(2)->create(['organization_id' => $organization->id]);

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations?search=Conteos Listado')->assertOk();

    $response->assertJsonPath('data.0.branches_count', 2)
        ->assertJsonPath('data.0.contacts_count', 3)
        ->assertJsonPath('data.0.users_count', 2);
});

// ---- show() ----

test('show carga status/businessRoles activos/createdBy y los 3 conteos', function () {
    $actor = organizationTestActor();
    $creator = User::factory()->create(['username' => 'creador_org_test']);
    $organization = Organization::factory()->create(['created_by' => $creator->id]);

    $activeRole = BusinessRole::factory()->create(['name' => 'Rol Activo']);
    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $activeRole->id, 'is_active' => true, 'assigned_at' => now()]);
    $inactiveRole = BusinessRole::factory()->create(['name' => 'Rol Inactivo']);
    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $inactiveRole->id, 'is_active' => false, 'assigned_at' => now()]);

    Branch::factory()->count(2)->create(['organization_id' => $organization->id, 'is_active' => true]);
    Branch::factory()->create(['organization_id' => $organization->id, 'is_active' => false]);
    // D-P02 / L-08: `contacts_count` cuenta vínculos ACTIVOS del pivote
    // `organization_contacts`, no `Person.is_active` (relación vieja
    // reemplazada, ver Organization::contacts()).
    OrganizationContact::factory()->count(3)->create(['organization_id' => $organization->id, 'is_active' => true]);
    OrganizationContact::factory()->create(['organization_id' => $organization->id, 'is_active' => false]);

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")->assertOk();

    $response->assertJsonPath('organization.type', ['Rol Activo'])
        ->assertJsonPath('organization.created_by.id', $creator->id)
        ->assertJsonPath('organization.created_by.username', 'creador_org_test')
        ->assertJsonPath('organization.branches_count', 2)
        ->assertJsonPath('organization.contacts_count', 3)
        ->assertJsonPath('organization.users_count', 0);
});

// Pedido explícito del usuario, 2026-08-11: un Subgestor/Gestor con
// relación ACTIVA hacia un Generador puede consultarlo -- subconjunto
// acotado, ver OrganizationController::transformLinkedGeneratorOrganization().
test('show devuelve un subconjunto acotado (SIN campos internos) para un Subgestor con relación ACTIVA hacia el Generador', function () {
    $subgestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $subgestor->id]);
    $generator = Organization::factory()->create(['legal_name' => 'Generador Vinculado S.A.S.', 'billing_email' => 'facturacion@generador.com', 'risk_level' => 'critico']);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}")->assertOk();

    $response->assertJsonPath('organization.legal_name', 'Generador Vinculado S.A.S.');
    expect($response->json('organization'))
        ->not->toHaveKeys(['billing_email', 'support_email', 'risk_level', 'storage_quota_gb', 'created_by', 'updated_by', 'observations']);
});

test('show devuelve un subconjunto acotado para un Gestor con relación ACTIVA hacia el Generador (mismo criterio, tabla Gestor)', function () {
    $gestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $gestor->id]);
    $generator = Organization::factory()->create();

    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}")->assertOk();
});

// ---- Tabs Sucursales y Contactos para la contraparte vinculada ----
// Pedido del usuario (2026-08-14): un Gestor/Subgestor con relación ACTIVA
// necesita ver las sedes y contactos del Generador para coordinar. Shape
// REDUCIDO en ambos casos -- lo que NO se expone es tan parte del contrato
// como lo que sí.

test('branches: un Gestor vinculado ve las sedes con shape operativo reducido', function () {
    $gestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $gestor->id]);
    $generator = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id,
    ]);
    Branch::factory()->create([
        'organization_id' => $generator->id, 'name' => 'Planta Norte',
        'environmental_license' => 'LIC-SECRETA', 'operational_capacity_kg' => 999,
    ]);

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/branches")->assertOk();
    $row = collect($response->json('data'))->first();

    expect($row['name'])->toBe('Planta Norte')
        // Información interna del Generador: no viaja a la contraparte.
        ->and($row)->not->toHaveKeys([
            'environmental_license', 'license_expiration_date',
            'operational_capacity_kg', 'operational_capacity_liters', 'operational_capacity_m3',
            'created_by', 'updated_by',
        ]);
});

test('branches: un Subgestor vinculado también tiene acceso', function () {
    $subgestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $subgestor->id]);
    $generator = Organization::factory()->create();
    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/branches")->assertOk();
});

test('branches: DENIEGA (403) sin relación activa', function () {
    $actor = nonPlatformOrgActor();
    $generator = Organization::factory()->create();

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/branches")->assertForbidden();
});

test('branches: DENIEGA (403) si la relación fue REVOCADA', function () {
    $gestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $gestor->id]);
    $generator = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->revoked()->create([
        'generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/branches")->assertForbidden();
});

test('contacts: la contraparte vinculada NO recibe datos personales de más', function () {
    $gestor = Organization::factory()->create();
    $actor = organizationTestActor(['contacts.read'], $gestor->id);
    $generator = Organization::factory()->create();
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id,
    ]);

    $person = Person::factory()->create([
        'first_name' => 'Ana', 'last_name' => 'Pérez',
        'document_number' => '123456789', 'email' => 'ana@generador.test',
    ]);
    $generator->contacts()->attach($person->id, ['is_active' => true, 'position_title' => 'Jefa Ambiental']);

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/contacts")->assertOk();
    $row = collect($response->json('data'))->first();

    expect($row['email'])->toBe('ana@generador.test')
        ->and($row['position_title'])->toBe('Jefa Ambiental')
        // Datos personales que la contraparte no necesita para coordinar.
        ->and($row)->not->toHaveKeys([
            'document_number', 'document_type', 'birth_date', 'gender', 'address',
        ]);
});

test('contacts: DENIEGA (403) sin relación activa', function () {
    $gestor = Organization::factory()->create();
    $actor = organizationTestActor(['contacts.read'], $gestor->id);
    $generator = Organization::factory()->create();

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/contacts")->assertForbidden();
});

test('show DENIEGA (403) a un actor sin relación activa ni platform staff', function () {
    $actor = nonPlatformOrgActor();
    $generator = Organization::factory()->create();

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}")->assertForbidden();
});

test('show DENIEGA (403) si la relación ya fue REVOCADA', function () {
    $subgestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $subgestor->id]);
    $generator = Organization::factory()->create();

    GeneratorSubgestorRelationship::factory()->revoked()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}")->assertForbidden();
});

test('users lista a los usuarios del Generador para un Subgestor con relación ACTIVA', function () {
    $subgestor = Organization::factory()->create();
    $actor = User::factory()->create(['tenant_organization_id' => $subgestor->id]);
    $generator = Organization::factory()->create();
    $generatorUser = User::factory()->create(['tenant_organization_id' => $generator->id]);

    GeneratorSubgestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id,
    ]);

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/users")->assertOk();

    expect(collect($response->json('data'))->pluck('id'))->toContain($generatorUser->id);
});

test('users DENIEGA (403) a un actor sin relación activa ni platform staff', function () {
    $actor = nonPlatformOrgActor();
    $generator = Organization::factory()->create();

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$generator->id}/users")->assertForbidden();
});

// ---- store() ----

test('store crea la organización, valida catálogos fijos y business_role_ids', function () {
    $actor = organizationTestActor();
    $businessRole = BusinessRole::factory()->create();

    $response = $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload([
        'business_role_ids' => [$businessRole->id],
    ]))->assertCreated();

    $organization = Organization::query()->where('legal_name', 'Acme Ambiental S.A.S.')->firstOrFail();
    expect($organization->created_by)->toBe($actor->id)
        ->and($organization->updated_by)->toBe($actor->id)
        ->and($organization->is_active)->toBeTrue()
        // Nivel de riesgo OPCIONAL (decisión del usuario, 2026-11-02): sin
        // valor queda NULL, ya no 'bajo' implícito.
        ->and($organization->risk_level)->toBeNull();

    expect(OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->where('business_role_id', $businessRole->id)
        ->where('is_active', true)
        ->exists())->toBeTrue();

    $log = SecurityLog::query()->where('event_type', 'ORGANIZATION_CREATED')->first();
    expect($log)->not->toBeNull()->and($log->metadata['organization_id'])->toBe($organization->id);

    // Gap cerrado 2026-09-28: una organización nueva nace con los 7 módulos
    // de sidebar habilitados, mismo criterio del backfill de despliegue --
    // ver Organization::enableAllSidebarModulesByDefault().
    $activeSidebarModuleIds = SidebarModule::query()->where('is_active', true)->pluck('id');
    expect($activeSidebarModuleIds)->toHaveCount(7);

    $enabledPivotCount = OrganizationSidebarModule::query()
        ->where('organization_id', $organization->id)
        ->whereIn('sidebar_module_id', $activeSidebarModuleIds)
        ->where('is_enabled', true)
        ->count();
    expect($enabledPivotCount)->toBe(7);

    $response->assertJsonPath('organization.legal_name', 'Acme Ambiental S.A.S.');
});

test('store rechaza tax_id_type fuera de la lista fija (422)', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id_type' => 'RUT']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tax_id_type');
});

// Nivel de riesgo OPCIONAL al crear y al editar (decisión del usuario,
// 2026-11-02): no tiene ninguna regla de negocio asociada todavía, así que no
// se le inventa un valor -- ni en store() ni vía el DEFAULT de la columna.
test('store guarda el nivel de riesgo elegido, normalizado, o NULL si no viene', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['risk_level' => 'medio']))
        ->assertCreated()->assertJsonPath('organization.risk_level', 'medio');

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload([
        'legal_name' => 'Sin Riesgo S.A.S.', 'tax_id' => '900999888', 'risk_level' => null,
    ]))->assertCreated()->assertJsonPath('organization.risk_level', null);
});

test('update permite vaciar el nivel de riesgo', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['risk_level' => 'alto']);

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload([
        'risk_level' => null,
    ]))->assertOk();

    expect($organization->fresh()->risk_level)->toBeNull();
});

test('update vacía los campos opcionales que llegan en null', function () {
    $actor = organizationTestActor();
    $parent = Organization::factory()->create();
    $organization = Organization::factory()->create([
        'trade_name' => 'Comercial', 'website' => 'https://eco.co', 'employee_count' => 40,
        'observations' => 'Nota', 'customer_since' => '2026-01-15', 'parent_organization_id' => $parent->id,
    ]);

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload([
        'trade_name' => null, 'website' => null, 'employee_count' => null,
        'observations' => null, 'customer_since' => null, 'parent_organization_id' => null,
    ]))->assertOk();

    $organization->refresh();
    expect($organization->trade_name)->toBeNull()
        ->and($organization->website)->toBeNull()
        ->and($organization->employee_count)->toBeNull()
        ->and($organization->observations)->toBeNull()
        ->and($organization->customer_since)->toBeNull()
        ->and($organization->parent_organization_id)->toBeNull();
});

test('una organización creada fuera del formulario ya no recibe un nivel de riesgo por defecto', function () {
    expect(Organization::factory()->create()->fresh()->risk_level)->toBeNull();
});

test('store rechaza timezone/currency_code/company_size/risk_level fuera de las listas fijas (422)', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['timezone' => 'Europe/Madrid']))
        ->assertUnprocessable()->assertJsonValidationErrors('timezone');

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['currency_code' => 'MXN']))
        ->assertUnprocessable()->assertJsonValidationErrors('currency_code');

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['company_size' => 'Gigante']))
        ->assertUnprocessable()->assertJsonValidationErrors('company_size');

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['risk_level' => 'extremo']))
        ->assertUnprocessable()->assertJsonValidationErrors('risk_level');
});

test('store rechaza tax_id duplicado para el mismo tax_id_type (422) -- validación de aplicación (esquema-bd, hueco: sin unique compuesto real en BD)', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '900555666', 'tax_id_type' => 'NIT']))
        ->assertCreated();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['legal_name' => 'Otra Empresa S.A.S.', 'tax_id' => '900555666', 'tax_id_type' => 'NIT']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tax_id');

    // mismo tax_id, tax_id_type DISTINTO -- no colisiona (unicidad compuesta).
    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['legal_name' => 'Tercera Empresa S.A.S.', 'tax_id' => '900555666', 'tax_id_type' => 'CC']))
        ->assertCreated();
});

test('store permite reutilizar el tax_id de una organización soft-eliminada (especialista-seguridad, 2026-07-15)', function () {
    $actor = organizationTestActor();

    $deleted = Organization::factory()->create(['tax_id' => '900777888', 'tax_id_type' => 'NIT']);
    $deleted->delete();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '900777888', 'tax_id_type' => 'NIT']))
        ->assertCreated();
});

test('store rechaza parent_organization_id inexistente (422)', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['parent_organization_id' => 999999]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('parent_organization_id');
});

// Decisión del usuario, 2026-08-13: `email` se vuelve obligatorio SOLO al
// crear -- ver `OrganizationController::validationRules()`. Contexto:
// `GeneratorRelationshipCreatedNotification` necesitaba un destino real de
// correo a nivel organización.
test('store rechaza una organización sin email (422)', function () {
    $actor = organizationTestActor();
    $payload = validOrganizationPayload();
    unset($payload['email']);

    $this->actingAs($actor)->postJson('/api/admin/organizations', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');
});

// ---- update() ----

test('update ignora cambios a tax_id/tax_id_type (no editables tras creación)', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['tax_id' => '900000111', 'tax_id_type' => 'NIT']);

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload([
        'legal_name' => 'Nombre Actualizado S.A.S.',
        'tax_id' => '900999888',
        'tax_id_type' => 'CC',
    ]))->assertOk()->assertJsonPath('organization.legal_name', 'Nombre Actualizado S.A.S.');

    $organization->refresh();
    expect($organization->tax_id)->toBe('900000111')
        ->and($organization->tax_id_type)->toBe('NIT')
        ->and($organization->legal_name)->toBe('Nombre Actualizado S.A.S.')
        ->and($organization->updated_by)->toBe($actor->id);

    expect(SecurityLog::query()->where('event_type', 'ORGANIZATION_UPDATED')->where('metadata->organization_id', $organization->id)->exists())->toBeTrue();
});

// Asimetría A PROPÓSITO (2026-08-13): `email` es obligatorio SOLO al crear
// (ver test 'store rechaza una organización sin email' arriba) -- `update()`
// sigue aceptando que se omita, no se fuerza retroactivamente a una
// organización ya existente que no lo tenga.
test('update SIGUE aceptando omitir email (a diferencia de store)', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['email' => null]);
    $payload = validOrganizationPayload(['legal_name' => 'Sin Correo Actualizada S.A.S.']);
    unset($payload['email']);

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", $payload)
        ->assertOk()
        ->assertJsonPath('organization.legal_name', 'Sin Correo Actualizada S.A.S.');

    expect($organization->refresh()->email)->toBeNull();
});

test('update rechaza parent_organization_id apuntando a sí misma (auto-referencia, 422)', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload([
        'parent_organization_id' => $organization->id,
    ]))->assertUnprocessable()->assertJsonValidationErrors('parent_organization_id');
});

test('update rechaza un ciclo INDIRECTO en parent_organization_id (A matriz de B, B matriz de A, 422) -- especialista-seguridad, 2026-07-15', function () {
    $actor = organizationTestActor();

    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create(['parent_organization_id' => $orgA->id]);

    // Intentar que A tenga a B como matriz cerraría el ciclo A->B->A.
    $this->actingAs($actor)->putJson("/api/admin/organizations/{$orgA->id}", validOrganizationPayload([
        'parent_organization_id' => $orgB->id,
    ]))->assertUnprocessable()->assertJsonValidationErrors('parent_organization_id');

    $orgA->refresh();
    expect($orgA->parent_organization_id)->toBeNull();
});

test('update sincroniza business_role_ids cuando vienen en el payload', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload([
        'business_role_ids' => [$businessRole->id],
    ]))->assertOk();

    expect(OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->where('business_role_id', $businessRole->id)
        ->where('is_active', true)
        ->exists())->toBeTrue();
});

// ---- activate()/deactivate() ----

test('activate/deactivate togglean is_active y registran auditoría', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['is_active' => true]);

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/deactivate")->assertOk();
    expect($organization->fresh()->is_active)->toBeFalse();

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/activate")->assertOk();
    expect($organization->fresh()->is_active)->toBeTrue();

    expect(SecurityLog::query()->where('event_type', 'ORGANIZATION_DEACTIVATED')->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'ORGANIZATION_ACTIVATED')->exists())->toBeTrue();
});

// ---- branches()/users()/activity() ----
// (los tests de contacts()/storeContact()/updateContact()/revokeContact()/
// searchContacts() -- D-P02 / L-08 -- viven en
// tests/Feature/Admin/OrganizationContactControllerTest.php)

test('branches lista las sedes de la organización con branchType cargado', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    $noise = Branch::factory()->create();

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/branches")->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($branch->id)->not->toContain($noise->id);

    $row = collect($response->json('data'))->firstWhere('id', $branch->id);
    expect($row)->toHaveKey('branch_type');
});

test('users lista los usuarios cuyo tenant_organization_id es la organización', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();

    $inTenant = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $outsideTenant = User::factory()->create();

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/users")->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($inTenant->id)->not->toContain($outsideTenant->id);
});

test('activity exige AMBOS: platform staff Y audit.read, y filtra por metadata->organization_id', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();

    // platform staff pero SIN audit.read -> 403.
    $noAuditRead = organizationTestActor();
    $this->actingAs($noAuditRead)->getJson("/api/admin/organizations/{$organization->id}/activity")->assertForbidden();

    $actor = organizationTestActor(['audit.read']);

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload())->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/deactivate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/activate")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/assign")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/revoke")->assertOk();

    // ruido: evento de OTRA organización.
    $other = Organization::factory()->create();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$other->id}/deactivate")->assertOk();

    $response = $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}/activity")->assertOk();

    $events = collect($response->json('data'))->pluck('event_type');
    expect($events)->toContain('ORGANIZATION_UPDATED')
        ->and($events)->toContain('ORGANIZATION_DEACTIVATED')
        ->and($events)->toContain('ORGANIZATION_ACTIVATED')
        ->and($events)->toContain('BUSINESS_ROLE_ASSIGNED')
        ->and($events)->toContain('BUSINESS_ROLE_REVOKED')
        ->and(collect($response->json('data'))->pluck('description'))
        ->each(fn ($description) => expect($description)->not->toBeNull());
});

// ---- assignBusinessRole()/revokeBusinessRole() ----

test('assignBusinessRole/revokeBusinessRole son idempotentes y registran auditoría', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/assign")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/assign")->assertOk();

    expect(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $businessRole->id)->count())->toBe(1)
        ->and(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $businessRole->id)->first()->is_active)->toBeTrue();

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/revoke")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/revoke")->assertOk();

    expect(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $businessRole->id)->count())->toBe(1)
        ->and(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $businessRole->id)->first()->is_active)->toBeFalse();

    expect(SecurityLog::query()->where('event_type', 'BUSINESS_ROLE_ASSIGNED')->where('metadata->business_role_id', $businessRole->id)->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'BUSINESS_ROLE_REVOKED')->where('metadata->business_role_id', $businessRole->id)->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------
// Invariante "≥1 business_role activo ⇒ exactamente uno primario" (2026-09-28)
// -- garantizada por Organization::ensurePrimaryBusinessRole(), invocada
// desde assignBusinessRole()/revokeBusinessRole()/syncBusinessRoles(). Sin
// intervención manual en BD.
// ---------------------------------------------------------------------------

test('assignBusinessRole marca is_primary_role=true automáticamente al asignar el primer tipo activo', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/assign")->assertOk();

    expect(OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->where('business_role_id', $businessRole->id)
        ->value('is_primary_role'))->toBeTrue();
});

test('assignBusinessRole NO cambia el primario existente al asignar un segundo tipo', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $first = BusinessRole::factory()->create(['sort_order' => 1]);
    $second = BusinessRole::factory()->create(['sort_order' => 2]);

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$first->id}/assign")->assertOk();
    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$second->id}/assign")->assertOk();

    expect(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $first->id)->value('is_primary_role'))->toBeTrue()
        ->and(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $second->id)->value('is_primary_role'))->toBeFalse();
});

test('store con business_role_ids deja exactamente uno primario -- el de menor sort_order', function () {
    $actor = organizationTestActor();
    $roleA = BusinessRole::factory()->create(['sort_order' => 5]);
    $roleB = BusinessRole::factory()->create(['sort_order' => 2]);

    $response = $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload([
        'business_role_ids' => [$roleA->id, $roleB->id],
    ]))->assertCreated();

    $organizationId = $response->json('organization.id');

    expect(OrganizationBusinessRole::query()->where('organization_id', $organizationId)->where('is_primary_role', true)->count())->toBe(1)
        ->and(OrganizationBusinessRole::query()->where('organization_id', $organizationId)->where('business_role_id', $roleB->id)->value('is_primary_role'))->toBeTrue();
});

test('revokeBusinessRole promueve automáticamente al otro activo cuando revoca al primario', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $primary = BusinessRole::factory()->create(['sort_order' => 1]);
    $other = BusinessRole::factory()->create(['sort_order' => 2]);

    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $primary->id, 'assigned_at' => now(), 'is_active' => true, 'is_primary_role' => true]);
    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $other->id, 'assigned_at' => now(), 'is_active' => true, 'is_primary_role' => false]);

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$primary->id}/revoke")->assertOk();

    expect(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $primary->id)->value('is_primary_role'))->toBeFalse()
        ->and(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $other->id)->value('is_primary_role'))->toBeTrue();
});

test('revokeBusinessRole sin otro activo restante no deja ningún primario y no falla', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();

    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $businessRole->id, 'assigned_at' => now(), 'is_active' => true, 'is_primary_role' => true]);

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/revoke")->assertOk();

    expect(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('is_primary_role', true)->exists())->toBeFalse();
});

// ---- Endpoint set-primary: cambio explícito del primario ----

test('set-primary cambia el primario de un activo a otro activo', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $current = BusinessRole::factory()->create();
    $target = BusinessRole::factory()->create();

    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $current->id, 'assigned_at' => now(), 'is_active' => true, 'is_primary_role' => true]);
    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $target->id, 'assigned_at' => now(), 'is_active' => true, 'is_primary_role' => false]);

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$target->id}/set-primary")->assertOk();

    expect(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $current->id)->value('is_primary_role'))->toBeFalse()
        ->and(OrganizationBusinessRole::query()->where('organization_id', $organization->id)->where('business_role_id', $target->id)->value('is_primary_role'))->toBeTrue();

    expect(SecurityLog::query()->where('event_type', 'BUSINESS_ROLE_PRIMARY_CHANGED')->where('metadata->business_role_id', $target->id)->exists())->toBeTrue();
});

test('set-primary devuelve 422 si el business_role no está activo para la organización', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/set-primary")
        ->assertUnprocessable()->assertJsonValidationErrors('business_role_id');
});

test('set-primary devuelve 403 para un actor que no es platform staff', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();
    $actor = nonPlatformOrgActor();

    $this->actingAs($actor)->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/set-primary")->assertForbidden();
});

// ---- Contrato de lectura: primary_business_role_id ----

test('show expone primary_business_role_id con el id del tipo de negocio primario', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create();
    OrganizationBusinessRole::query()->create(['organization_id' => $organization->id, 'business_role_id' => $businessRole->id, 'assigned_at' => now(), 'is_active' => true, 'is_primary_role' => true]);

    $actor = organizationTestActor(['organizations.read'], platformTenantId());

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()->assertJsonPath('organization.primary_business_role_id', $businessRole->id);
});

test('index expone primary_business_role_id=null cuando la organización no tiene ningún tipo de negocio activo', function () {
    Organization::factory()->create();
    $actor = organizationTestActor();

    $response = $this->actingAs($actor)->getJson('/api/admin/organizations')->assertOk();

    expect(collect($response->json('data'))->pluck('primary_business_role_id')->unique()->all())->toBe([null]);
});

// ---- search() ----

// La forma de la respuesta se fija a propósito: este endpoint se abre a
// CUALQUIER actor autenticado cuando filtra por `capability` (ver docblock de
// `search()`), así que el set de campos es parte del contrato de seguridad y
// no debe crecer sin decisión explícita.
//
// 2026-08-14: se suma `business_roles` ({id, code}). Quien elige una
// organización en un formulario necesita saber qué campos aplican (licencia
// ambiental solo si es GESTOR, capacidad si es GESTOR o SUBGESTOR). No amplía
// la exposición de forma relevante: el mismo endpoint ya permite FILTRAR por
// capacidad de negocio, así que "qué organizaciones tratan residuos" ya era
// derivable desde aquí.
test('search excluye exclude_id y devuelve solo {id, legal_name, tax_id, business_roles}', function () {
    $actor = organizationTestActor();

    $match = Organization::factory()->create(['legal_name' => 'Matriz Buscador S.A.S.']);
    $excluded = Organization::factory()->create(['legal_name' => 'Matriz Buscador Excluida S.A.S.']);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/organizations/search?q=Buscador&exclude_id='.$excluded->id)
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($match->id)->not->toContain($excluded->id);

    $row = collect($response->json('data'))->first();
    expect(array_keys($row))->toBe(['id', 'legal_name', 'tax_id', 'business_roles']);
});

test('search devuelve los roles de negocio ACTIVOS de cada organización, solo {id, code}', function () {
    $actor = organizationTestActor();

    $organization = Organization::factory()->create(['legal_name' => 'Roles Buscador S.A.S.']);
    $activo = BusinessRole::factory()->create(['code' => 'GESTOR_BUSCADOR', 'is_active' => true]);
    $inactivo = BusinessRole::factory()->create(['code' => 'INACTIVO_BUSCADOR', 'is_active' => true]);
    $organization->businessRoles()->attach($activo->id, ['is_active' => true]);
    $organization->businessRoles()->attach($inactivo->id, ['is_active' => false]);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/organizations/search?q=Roles+Buscador')
        ->assertOk();

    $row = collect($response->json('data'))->firstWhere('id', $organization->id);

    expect(collect($row['business_roles'])->pluck('code')->all())->toBe(['GESTOR_BUSCADOR'])
        ->and(array_keys($row['business_roles'][0]))->toBe(['id', 'code']);
});

test('search filtra por capability (organizaciones con business_role activo con el flag)', function () {
    $actor = organizationTestActor();

    $gestorRole = BusinessRole::factory()->create(['can_treat_waste' => true]);
    $gestor = Organization::factory()->create(['legal_name' => 'Gestor Capacidad S.A.S.']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $gestor->id, 'business_role_id' => $gestorRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);

    $transporterRole = BusinessRole::factory()->create(['can_treat_waste' => false]);
    $transporter = Organization::factory()->create(['legal_name' => 'Transportador Capacidad S.A.S.']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $transporter->id, 'business_role_id' => $transporterRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/organizations/search?capability=can_treat_waste')
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');
    expect($ids)->toContain($gestor->id)->not->toContain($transporter->id);
});

// Hallazgo real (verificación E2E cadena Generador->Subgestor->Gestor,
// 2026-08-09): un tenant admin NO platform staff necesita poder buscar una
// organización CONTRAPARTE filtrando por capacidad (usado por
// GestorCarrierAuthorizationsListScreen/GeneratorSubgestorRelationshipsListScreen)
// -- antes SIEMPRE devolvía 403 para cualquier actor no platform staff, sin
// importar si filtraba por capability o no.
test('search permite a un actor NO platform staff cuando filtra por capability', function () {
    $actor = nonPlatformOrgActor();

    $gestorRole = BusinessRole::factory()->create(['can_treat_waste' => true]);
    $gestor = Organization::factory()->create(['legal_name' => 'Gestor Capacidad Tenant S.A.S.']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $gestor->id, 'business_role_id' => $gestorRole->id, 'is_active' => true, 'assigned_at' => now(),
    ]);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/organizations/search?capability=can_treat_waste')
        ->assertOk();

    expect(collect($response->json('data'))->pluck('id'))->toContain($gestor->id);
});

test('search sigue rechazando a un actor NO platform staff SIN filtrar por capability', function () {
    $actor = nonPlatformOrgActor();

    $this->actingAs($actor)->getJson('/api/admin/organizations/search?q=algo')->assertForbidden();
});

// ---- Fase 2: Gestor operativo vs. de referencia (2026-08-15) ----
//
// Gobierna las dos barreras del cruce: a un Gestor de referencia no se le
// SOLICITA evaluación, y sobre uno operativo no se DELEGA.

function orgWithTreatingRole(): array
{
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create(['can_treat_waste' => true]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $businessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return [$organization->fresh(), $businessRole];
}

test('el staff de EcoLink marca un Gestor como DE REFERENCIA', function () {
    [$organization, $businessRole] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.update'], platformTenantId());

    // Nace operativo: es la vía normal, "de referencia" es la excepción.
    expect($organization->isOperationalGestor())->toBeTrue();

    $this->actingAs($actor)
        ->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/operating-mode", [
            'operates_in_platform' => false,
        ])->assertOk()->assertJsonPath('operates_in_platform', false);

    $organization = $organization->fresh();
    expect($organization->isReferenceGestor())->toBeTrue()
        ->and($organization->isOperationalGestor())->toBeFalse();

    expect(SecurityLog::query()->where('event_type', 'BUSINESS_ROLE_OPERATING_MODE_CHANGED')->exists())->toBeTrue();
});

test('show expone la marca para que la UI ofrezca el interruptor', function () {
    [$organization, $businessRole] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.read'], platformTenantId());

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()->assertJsonPath('organization.gestor_operates_in_platform', true);

    OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->where('business_role_id', $businessRole->id)
        ->update(['operates_in_platform' => false]);

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()->assertJsonPath('organization.gestor_operates_in_platform', false);
});

// `null` = no es Gestor: la UI no debe ofrecer el interruptor.
test('show devuelve null cuando la organización no trata residuos', function () {
    $organization = Organization::factory()->create();
    $actor = organizationTestActor(['organizations.read'], platformTenantId());

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()->assertJsonPath('organization.gestor_operates_in_platform', null);
});

test('NO aplica a un tipo de organización que no trata residuos', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create(['can_treat_waste' => false]);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $businessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    $actor = organizationTestActor(['organizations.update'], platformTenantId());

    $this->actingAs($actor)
        ->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/operating-mode", [
            'operates_in_platform' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('business_role_id');
});

test('falla si la organización no tiene ese tipo asignado', function () {
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create(['can_treat_waste' => true]);
    $actor = organizationTestActor(['organizations.update'], platformTenantId());

    $this->actingAs($actor)
        ->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/operating-mode", [
            'operates_in_platform' => false,
        ])->assertUnprocessable()->assertJsonValidationErrors('business_role_id');
});

test('una organización cliente NO puede cambiar la marca', function () {
    [$organization, $businessRole] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.update'], $organization->id);

    $this->actingAs($actor)
        ->postJson("/api/admin/organizations/{$organization->id}/business-roles/{$businessRole->id}/operating-mode", [
            'operates_in_platform' => false,
        ])->assertForbidden();

    expect($organization->fresh()->isOperationalGestor())->toBeTrue();
});

// ---------------------------------------------------------------------------
// La marca operativo/referencia DESDE EL ALTA (2026-08-18).
//
// Hasta ahora solo se podía fijar en un SEGUNDO paso, desde el detalle, porque
// `syncBusinessRoles()` no la tocaba y la columna tiene DEFAULT `true`. Olvidar
// ese paso fallaba en silencio por partida doble: el Gestor de referencia no
// aparecía en el selector de asignación delegada (que filtra por
// `operates_in_platform = false`), y al quedar como operativo se le podían
// solicitar evaluaciones que nadie iba a atender -- no tiene usuarios aquí.
// ---------------------------------------------------------------------------

test('store marca al Gestor como DE REFERENCIA en el mismo alta', function () {
    $actor = organizationTestActor();
    $businessRole = BusinessRole::factory()->create(['can_treat_waste' => true]);

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload([
        'business_role_ids' => [$businessRole->id],
        'gestor_operates_in_platform' => false,
    ]))->assertCreated()->assertJsonPath('organization.gestor_operates_in_platform', false);

    $organization = Organization::query()->where('legal_name', 'Acme Ambiental S.A.S.')->firstOrFail();
    expect($organization->isReferenceGestor())->toBeTrue()
        ->and($organization->isOperationalGestor())->toBeFalse();

    // La decisión queda auditada, igual que cuando se cambia después.
    $log = SecurityLog::query()->where('event_type', 'ORGANIZATION_CREATED')->firstOrFail();
    expect($log->metadata['operates_in_platform'])->toBeFalse();
});

// Omitirlo NO es "de referencia": es la vía normal, y debe seguir cayendo en el
// DEFAULT de la columna.
test('store sin la marca deja al Gestor OPERATIVO, por el DEFAULT de la columna', function () {
    $actor = organizationTestActor();
    $businessRole = BusinessRole::factory()->create(['can_treat_waste' => true]);

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload([
        'business_role_ids' => [$businessRole->id],
    ]))->assertCreated()->assertJsonPath('organization.gestor_operates_in_platform', true);

    $organization = Organization::query()->where('legal_name', 'Acme Ambiental S.A.S.')->firstOrFail();
    expect($organization->isOperationalGestor())->toBeTrue();

    // Sin decisión explícita no hay nada que auditar.
    $log = SecurityLog::query()->where('event_type', 'ORGANIZATION_CREATED')->firstOrFail();
    expect($log->metadata)->not->toHaveKey('operates_in_platform');
});

// La marca se resuelve por CAPACIDAD, no por código de rol: a un rol que no
// trata residuos no le significa nada y no debe escribirse en su pivote.
test('store ignora la marca en los roles que no tratan residuos', function () {
    $actor = organizationTestActor();
    $treatingRole = BusinessRole::factory()->create(['can_treat_waste' => true]);
    $otherRole = BusinessRole::factory()->create(['can_treat_waste' => false]);

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload([
        'business_role_ids' => [$treatingRole->id, $otherRole->id],
        'gestor_operates_in_platform' => false,
    ]))->assertCreated();

    $organization = Organization::query()->where('legal_name', 'Acme Ambiental S.A.S.')->firstOrFail();

    expect(OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->where('business_role_id', $treatingRole->id)
        ->value('operates_in_platform'))->toBeFalse();

    // El otro rol conserva el DEFAULT, sin que nadie lo haya decidido.
    expect(OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->where('business_role_id', $otherRole->id)
        ->value('operates_in_platform'))->toBeTrue();
});

// Cambiarla sobre una organización YA EXISTENTE sigue siendo exclusivo del
// endpoint dedicado, que tiene su propio evento de auditoría. Si `update()` la
// aceptara, el cambio pasaría sin dejar rastro.
test('update NO puede cambiar la marca (sigue siendo del endpoint dedicado)', function () {
    [$organization, $businessRole] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.update'], platformTenantId());

    $this->actingAs($actor)->putJson("/api/admin/organizations/{$organization->id}", validOrganizationPayload([
        'gestor_operates_in_platform' => false,
    ]))->assertOk();

    expect($organization->fresh()->isOperationalGestor())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'BUSINESS_ROLE_OPERATING_MODE_CHANGED')->exists())->toBeFalse();
});

// El listado la necesita para distinguir un Gestor de referencia sin entrar al
// detalle. Se resuelve sobre la relación ya cargada, no con dos ->exists() por
// fila (eso habría sido un N+1 en una lista paginada).
test('index expone gestor_operates_in_platform', function () {
    [$organization] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.read'], platformTenantId());

    $this->actingAs($actor)->getJson('/api/admin/organizations?search='.urlencode($organization->legal_name))
        ->assertOk()->assertJsonPath('data.0.gestor_operates_in_platform', true);

    OrganizationBusinessRole::query()
        ->where('organization_id', $organization->id)
        ->update(['operates_in_platform' => false]);

    $this->actingAs($actor)->getJson('/api/admin/organizations?search='.urlencode($organization->legal_name))
        ->assertOk()->assertJsonPath('data.0.gestor_operates_in_platform', false);
});

// Los dos conteos que le faltaban al detalle para saber si el alta de un Gestor
// de referencia quedó completa. Antes, un alta a medias solo se descubría
// cuando el Subgestor abría un selector vacío del otro lado.
test('show devuelve los conteos de tratamientos y de Subgestores vinculados', function () {
    [$organization] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.read'], platformTenantId());

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()
        ->assertJsonPath('organization.branch_treatments_count', 0)
        ->assertJsonPath('organization.linked_subgestores_count', 0);

    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    BranchTreatment::factory()->create([
        'organization_id' => $organization->id,
        'branch_id' => $branch->id,
        'is_active' => true,
    ]);

    // Nace activa por el DEFAULT de la columna -- `is_active` no es fillable.
    $subgestor = Organization::factory()->create();
    SubgestorGestorRelationship::query()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $organization->id,
    ]);

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()
        ->assertJsonPath('organization.branch_treatments_count', 1)
        ->assertJsonPath('organization.linked_subgestores_count', 1);
});

// Un vínculo revocado no cuenta: el alta vuelve a estar incompleta.
test('show no cuenta tratamientos ni vínculos inactivos', function () {
    [$organization] = orgWithTreatingRole();
    $actor = organizationTestActor(['organizations.read'], platformTenantId());

    $branch = Branch::factory()->create(['organization_id' => $organization->id]);
    BranchTreatment::factory()->create([
        'organization_id' => $organization->id,
        'branch_id' => $branch->id,
        'is_active' => false,
    ]);

    // `is_active` NO es fillable a propósito (solo cambia por la lógica de
    // revocación del controller), así que revocar aquí exige `forceFill()`.
    $subgestor = Organization::factory()->create();
    SubgestorGestorRelationship::query()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $organization->id,
    ])->forceFill(['is_active' => false])->save();

    $this->actingAs($actor)->getJson("/api/admin/organizations/{$organization->id}")
        ->assertOk()
        ->assertJsonPath('organization.branch_treatments_count', 0)
        ->assertJsonPath('organization.linked_subgestores_count', 0);
});

// Formulario de creación simplificado (decisión del usuario, 2026-11-02).

test('store exige al menos un tipo de organización (RN-003)', function (array $businessRoleIds) {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['business_role_ids' => $businessRoleIds]))
        ->assertUnprocessable()->assertJsonValidationErrors('business_role_ids');
})->with([
    'vacío' => [[]],
]);

test('store exige el campo business_role_ids aunque no venga', function () {
    $actor = organizationTestActor();
    $payload = validOrganizationPayload();

    $this->actingAs($actor)->postJson('/api/admin/organizations', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('business_role_ids');
});

test('una organización nueva siempre nace activa, aunque el cliente mande is_active=false', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)->postJson('/api/admin/organizations', validNewOrganizationPayload(['is_active' => false]))
        ->assertCreated()->assertJsonPath('organization.is_active', true);
});

// ---- Normalización de la identificación (spec 002-normalizacion-nit, RN-002) ----
// Hallazgo #11 (especialista-seguridad, 2026-11-03): `900111222`,
// `900.111.222` y `900111222-7` eran organizaciones distintas.

test('store guarda la identificación normalizada según su tipo', function (string $type, string $raw, string $stored) {
    $actor = organizationTestActor();

    $response = $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => $raw, 'tax_id_type' => $type]))
        ->assertCreated();

    expect($response->json('organization.tax_id'))->toBe($stored)
        ->and(Organization::query()->find($response->json('organization.id'))->tax_id)->toBe($stored);
})->with([
    'NIT con puntos y dígito de verificación' => ['NIT', '900.123.456-8', '900123456'],
    'NIT con espacios' => ['NIT', ' 900 123 456 ', '900123456'],
    'CC con puntos' => ['CC', '1.127.607.127', '1127607127'],
    'Pasaporte en minúsculas' => ['Pasaporte', 'ab 123456', 'AB123456'],
]);

test('RN-002: el mismo NIT escrito con otro formato es un duplicado', function (string $variant) {
    $actor = organizationTestActor();
    Organization::factory()->create(['tax_id' => '900123456', 'tax_id_type' => 'NIT']);

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => $variant, 'tax_id_type' => 'NIT']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tax_id');
})->with(['900.123.456', '900123456-8', ' 900 123 456 ']);

test('store rechaza un NIT con dígito de verificación que no corresponde', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '900123456-1', 'tax_id_type' => 'NIT']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tax_id' => 'El dígito de verificación no corresponde a este NIT.']);

    expect(Organization::query()->where('tax_id', '900123456')->exists())->toBeFalse();
});

test('store rechaza una identificación con formato inválido para su tipo', function (string $type, string $raw) {
    $actor = organizationTestActor();

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => $raw, 'tax_id_type' => $type]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tax_id');
})->with([['NIT', '90012A456'], ['CC', '1127607127-5'], ['Pasaporte', 'AB/123']]);

test('store rechaza la identificación reservada de la organización Plataforma', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => 'ecolink-platform', 'tax_id_type' => 'Tax ID']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tax_id' => 'Esta identificación está reservada.']);
});

test('CC y NIT de una persona natural con el mismo número siguen siendo organizaciones distintas (decisión del usuario, 2026-11-03)', function () {
    $actor = organizationTestActor();
    Organization::factory()->create(['tax_id' => '1127607127', 'tax_id_type' => 'CC']);

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '1127607127-5', 'tax_id_type' => 'NIT']))
        ->assertCreated();
});

test('index encuentra un NIT aunque se busque con puntos, espacios o dígito de verificación', function (string $search) {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['tax_id' => '900123456', 'tax_id_type' => 'NIT']);
    Organization::factory()->create(['tax_id' => '800555444', 'tax_id_type' => 'NIT']);

    $ids = collect($this->actingAs($actor)->getJson('/api/admin/organizations?search='.urlencode($search))->assertOk()->json('data'))->pluck('id');

    expect($ids->all())->toBe([$organization->id]);
})->with(['900.123.456-8', '900 123 456', '900.123']);

test('search encuentra un NIT aunque se busque con puntos o dígito de verificación', function () {
    $actor = organizationTestActor();
    $organization = Organization::factory()->create(['tax_id' => '900123456', 'tax_id_type' => 'NIT']);

    $ids = collect($this->actingAs($actor)->getJson('/api/admin/organizations/search?q='.urlencode('900.123.456-8'))->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain($organization->id);
});

test('hallazgo A: un NIT con ceros a la izquierda es un duplicado', function () {
    $actor = organizationTestActor();
    Organization::factory()->create(['tax_id' => '900123456', 'tax_id_type' => 'NIT']);

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '0900123456-8', 'tax_id_type' => 'NIT']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tax_id');
});

// Hallazgo D (especialista-seguridad, 2026-11-03): `search()` también lo usa
// quien no es staff (filtrando por capacidad). Buscar por NIT ahí convertía
// el selector en una consulta directa "¿este NIT es Generador y cómo se
// llama?". La búsqueda por NIT queda solo para platform staff.
test('hallazgo D: quien no es platform staff no puede buscar organizaciones por NIT en search', function () {
    $tenant = Organization::factory()->create();
    $actor = organizationTestActor([], $tenant->id);
    $generator = Organization::factory()->create(['tax_id' => '900123456', 'tax_id_type' => 'NIT', 'legal_name' => 'Generador Buscado S.A.S.']);
    OrganizationBusinessRole::query()->create([
        'organization_id' => $generator->id,
        'business_role_id' => BusinessRole::factory()->create(['can_generate_waste' => true])->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    $byTaxId = $this->actingAs($actor)->getJson('/api/admin/organizations/search?capability=can_generate_waste&q='.urlencode('900.123.456-8'))->assertOk();
    $byName = $this->actingAs($actor)->getJson('/api/admin/organizations/search?capability=can_generate_waste&q=Buscado')->assertOk();

    expect(collect($byTaxId->json('data'))->pluck('id'))->not->toContain($generator->id)
        ->and(collect($byName->json('data'))->pluck('id'))->toContain($generator->id);
});

// Hallazgo J (especialista-seguridad, 2026-11-03): sin tope de longitud.
test('hallazgo J: la búsqueda tiene tope de longitud', function (string $url) {
    $actor = organizationTestActor();

    $this->actingAs($actor)->getJson($url.str_repeat('9', 101))->assertUnprocessable();
})->with(['/api/admin/organizations/search?q=', '/api/admin/organizations?search=']);

test('hallazgo B: un NIT con el dígito de verificación pegado se rechaza si su número base ya existe', function () {
    $actor = organizationTestActor();
    Organization::factory()->create(['tax_id' => '900123456', 'tax_id_type' => 'NIT']);

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '9001234568', 'tax_id_type' => 'NIT']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tax_id' => 'Ya existe una organización con el NIT 900123456: el último dígito parece ser su dígito de verificación. Escríbelo con guion (900123456-8).']);
});

test('hallazgo B: un NIT de 10 dígitos se acepta si su número base no existe (persona natural)', function () {
    $actor = organizationTestActor();

    $this->actingAs($actor)
        ->postJson('/api/admin/organizations', validNewOrganizationPayload(['tax_id' => '9001234568', 'tax_id_type' => 'NIT']))
        ->assertCreated();
});

// Spec 017 (T029, contracts/api.md, aclaración 4): `active=0` filtra las
// organizaciones sin activar, combinable con `status=PRO` (organizaciones por
// revisar del personal de EcoLink).

test('spec 017 T029: active=0 deja solo las organizaciones sin activar y se combina con status=PRO', function () {
    $actor = organizationTestActor();
    $prospect = OrganizationStatus::factory()->create(['code' => 'PRO']);
    $other = OrganizationStatus::factory()->create();

    $prospectInactive = Organization::factory()->create(['organization_status_id' => $prospect->id, 'is_active' => false]);
    $prospectActive = Organization::factory()->create(['organization_status_id' => $prospect->id, 'is_active' => true]);
    $otherInactive = Organization::factory()->create(['organization_status_id' => $other->id, 'is_active' => false]);

    $inactive = collect($this->actingAs($actor)->getJson('/api/admin/organizations?active=0&per_page=100')->assertOk()->json('data'))->pluck('id');
    expect($inactive)->toContain($prospectInactive->id)->toContain($otherInactive->id)->not->toContain($prospectActive->id);

    $this->actingAs($actor)->getJson('/api/admin/organizations?status=PRO&active=0')->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $prospectInactive->id);

    // Sin el parámetro, el listado no cambia.
    $this->actingAs($actor)->getJson('/api/admin/organizations?status=PRO')->assertOk()->assertJsonPath('total', 2);
});

test('spec 017 T029: active solo acepta un booleano; otro valor -> 422', function () {
    $this->actingAs(organizationTestActor())->getJson('/api/admin/organizations?active=talvez')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('active');
});

test('spec 017 T029: el parámetro no abre el listado a quien no es personal de EcoLink', function () {
    $this->actingAs(nonPlatformOrgActor())->getJson('/api/admin/organizations?status=PRO&active=0')->assertForbidden();
});
