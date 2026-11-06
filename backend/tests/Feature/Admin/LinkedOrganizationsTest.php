<?php

use App\Models\BusinessRole;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;

// Spec 007 -- Menú de vínculos comerciales por rol organizacional.
// `GET /api/admin/linked-organizations?counterparty=...`: vínculos de la
// organización del actor desde una perspectiva (research R1/R3). Los tres
// endpoints de relaciones existentes no cambian (R2, FR-020).

const LO_ALL_READ = [
    'generator_gestor_relationships.read',
    'generator_subgestor_relationships.read',
    'subgestor_gestor_relationships.read',
];

const LO_ALL_REVOKE = [
    'generator_gestor_relationships.revoke',
    'generator_subgestor_relationships.revoke',
    'subgestor_gestor_relationships.revoke',
];

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
});

/**
 * Organización con los business_roles indicados (códigos del catálogo
 * sembrado). `$inactive` asigna el rol con el pivote INACTIVO.
 *
 * @param  list<string>  $codes
 * @param  list<string>  $inactive
 */
function loOrganization(array $codes, array $inactive = [], bool $operatesInPlatform = true, string $legalName = ''): Organization
{
    $organization = Organization::factory()->create($legalName !== '' ? ['legal_name' => $legalName] : []);

    foreach ([...$codes, ...$inactive] as $index => $code) {
        OrganizationBusinessRole::query()->create([
            'organization_id' => $organization->id,
            'business_role_id' => BusinessRole::query()->where('code', $code)->value('id'),
            'assigned_at' => now(),
            'is_active' => ! in_array($code, $inactive, true),
            'is_primary_role' => $index === 0,
            'operates_in_platform' => $operatesInPlatform,
        ]);
    }

    return $organization->fresh();
}

/**
 * @param  list<string>  $codes
 */
function loActor(?int $tenantOrganizationId, array $codes = LO_ALL_READ): User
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

    return $actor->fresh();
}

/**
 * @return list<array<string, mixed>>
 */
function loFetch(User $actor, string $counterparty, array $query = []): array
{
    return test()->actingAs($actor)
        ->getJson('/api/admin/linked-organizations?'.http_build_query(['counterparty' => $counterparty, ...$query]))
        ->assertOk()
        ->json('data');
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @return list<string>
 */
function loSummary(array $rows): array
{
    return collect($rows)
        ->map(fn (array $row) => $row['link_type'].':'.$row['counterparty']['id'])
        ->sort()
        ->values()
        ->all();
}

// ---------------------------------------------------------------------------
// T004 -- contrato base
// ---------------------------------------------------------------------------

test('spec 007: sin sesión responde 401', function () {
    $this->getJson('/api/admin/linked-organizations?counterparty=gestores')->assertUnauthorized();
});

test('spec 007 (R7, FR-019): el personal de EcoLink recibe 403', function () {
    $staff = loActor(Organization::query()->where('is_platform_tenant', true)->value('id'), [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $this->actingAs($staff)->getJson('/api/admin/linked-organizations?counterparty=gestores')->assertForbidden();
});

test('spec 007: counterparty ausente o inválido responde 422', function (?string $counterparty) {
    $actor = loActor(loOrganization(['GESTOR'])->id);

    $query = $counterparty === null ? '' : '?counterparty='.$counterparty;

    $this->actingAs($actor)->getJson('/api/admin/linked-organizations'.$query)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('counterparty');
})->with([
    'ausente' => [null],
    'inválido' => ['transportadores'],
]);

test('FR-012: sin roles activos o solo Transportador la lista es vacía (200)', function (array $codes, string $counterparty) {
    $organization = loOrganization($codes);
    $actor = loActor($organization->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    // Vínculos donde la organización es parte, pero sin el rol que habilita
    // la fuente no cuentan.
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $organization->id]);
    GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id]);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $organization->id]);
    GeneratorSubgestorRelationship::factory()->create(['subgestor_organization_id' => $organization->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $organization->id]);
    SubgestorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id]);

    $this->actingAs($actor)
        ->getJson('/api/admin/linked-organizations?counterparty='.$counterparty)
        ->assertOk()
        ->assertJsonPath('total', 0)
        ->assertJsonPath('data', []);
})->with([
    'sin roles' => [[]],
    'solo Transportador' => [['TRANSPORTER']],
])->with(['gestores', 'generadores', 'subgestores']);

test('FR-013: forma de la fila sin exponer NIT ni otros campos de la contraparte', function () {
    $gestor = loOrganization(['GESTOR']);
    $client = loOrganization(['GENERATOR'], legalName: 'Distribuidora Ejemplo Uno S.A.S.');
    $relationship = GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $client->id,
        'gestor_organization_id' => $gestor->id,
    ]);
    $actor = loActor($gestor->id, [...LO_ALL_READ, 'generator_gestor_relationships.revoke']);

    $response = $this->actingAs($actor)->getJson('/api/admin/linked-organizations?counterparty=generadores')->assertOk();

    $row = $response->json('data.0');
    expect(array_keys($row))->toEqualCanonicalizing(['source', 'relationship_id', 'link_type', 'counterparty', 'is_active', 'created_at', 'can_revoke'])
        ->and(array_keys($row['counterparty']))->toEqualCanonicalizing(['id', 'legal_name'])
        ->and($row)->toMatchArray([
            'source' => 'generator_gestor',
            'relationship_id' => $relationship->id,
            'link_type' => 'CLIENT_AS_GESTOR',
            'is_active' => true,
            'can_revoke' => true,
        ])
        ->and($row['counterparty'])->toBe(['id' => $client->id, 'legal_name' => 'Distribuidora Ejemplo Uno S.A.S.'])
        ->and($row['created_at'])->not->toBeNull();

    $response->assertJsonPath('per_page', 15)->assertJsonPath('total', 1);
});

test('FR-014: en la perspectiva gestores la contraparte trae solo id, legal_name e is_reference_gestor', function () {
    $generator = loOrganization(['GENERATOR']);
    $gestor = loOrganization(['GESTOR']);
    GeneratorGestorRelationship::factory()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
    ]);

    $rows = loFetch(loActor($generator->id), 'gestores');

    expect(array_keys($rows[0]['counterparty']))->toEqualCanonicalizing(['id', 'legal_name', 'is_reference_gestor']);
});

test('spec 007: per_page tiene tope 100', function () {
    $actor = loActor(loOrganization(['GESTOR'])->id);

    $this->actingAs($actor)
        ->getJson('/api/admin/linked-organizations?counterparty=generadores&per_page=500')
        ->assertOk()
        ->assertJsonPath('per_page', 100);
});

test('spec 007: active_only excluye los vínculos revocados y los eliminados nunca aparecen', function () {
    $gestor = loOrganization(['GESTOR']);
    $active = GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $gestor->id]);
    $revoked = GeneratorGestorRelationship::factory()->revoked()->create(['gestor_organization_id' => $gestor->id]);
    GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $gestor->id])->delete();
    $actor = loActor($gestor->id);

    expect(collect(loFetch($actor, 'generadores'))->pluck('relationship_id')->sort()->values()->all())
        ->toBe(collect([$active->id, $revoked->id])->sort()->values()->all())
        ->and(collect(loFetch($actor, 'generadores', ['active_only' => 1]))->pluck('relationship_id')->all())
        ->toBe([$active->id]);
});

// ---------------------------------------------------------------------------
// T015 -- US1: un Generador ve a sus Gestores y Subgestores
// ---------------------------------------------------------------------------

/**
 * Generador G vinculado al Gestor G1 y al Subgestor S1; S1 trabaja con el
 * Gestor G2. Además, otro Generador ajeno también es cliente de G1.
 *
 * @return array{generator: Organization, g1: Organization, s1: Organization, g2: Organization, foreign: Organization}
 */
function loGeneratorScenario(): array
{
    $generator = loOrganization(['GENERATOR']);
    $g1 = loOrganization(['GESTOR']);
    $s1 = loOrganization(['SUBGESTOR']);
    $g2 = loOrganization(['GESTOR']);
    $foreign = loOrganization(['GENERATOR']);

    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $g1->id]);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $s1->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $s1->id, 'gestor_organization_id' => $g2->id]);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $foreign->id, 'gestor_organization_id' => $g1->id]);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $foreign->id, 'subgestor_organization_id' => $s1->id]);

    return compact('generator', 'g1', 's1', 'g2', 'foreign');
}

test('FR-009 US1: gestores para un Generador puro trae solo GENERATOR_OF_GESTOR con su Gestor, sin revocar', function () {
    ['generator' => $generator, 'g1' => $g1] = loGeneratorScenario();
    $actor = loActor($generator->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $rows = loFetch($actor, 'gestores');

    expect(loSummary($rows))->toBe(['GENERATOR_OF_GESTOR:'.$g1->id])
        ->and($rows[0]['source'])->toBe('generator_gestor')
        ->and($rows[0]['can_revoke'])->toBeFalse();
});

test('FR-011 US1: subgestores para un Generador puro trae solo GENERATOR_OF_SUBGESTOR con su Subgestor', function () {
    ['generator' => $generator, 's1' => $s1] = loGeneratorScenario();
    $actor = loActor($generator->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $rows = loFetch($actor, 'subgestores');

    expect(loSummary($rows))->toBe(['GENERATOR_OF_SUBGESTOR:'.$s1->id])
        ->and($rows[0]['source'])->toBe('generator_subgestor')
        ->and($rows[0]['can_revoke'])->toBeFalse();
});

test('FR-010 US1: generadores para un Generador puro es vacío', function () {
    ['generator' => $generator] = loGeneratorScenario();

    expect(loFetch(loActor($generator->id), 'generadores'))->toBe([]);
});

test('FR-015 SC-003 US1: el Generador nunca ve el Gestor de su Subgestor ni vínculos ajenos', function () {
    ['generator' => $generator, 'g2' => $g2, 'foreign' => $foreign] = loGeneratorScenario();
    $actor = loActor($generator->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    foreach (['gestores', 'generadores', 'subgestores'] as $counterparty) {
        $ids = collect(loFetch($actor, $counterparty))->pluck('counterparty.id');

        expect($ids)->not->toContain($g2->id)
            ->and($ids)->not->toContain($foreign->id);
    }
});

test('FR-005 US1: sin generator_gestor_relationships.read la perspectiva gestores no trae esa fuente', function () {
    ['generator' => $generator] = loGeneratorScenario();
    $actor = loActor($generator->id, ['generator_subgestor_relationships.read', 'subgestor_gestor_relationships.read']);

    expect(loFetch($actor, 'gestores'))->toBe([])
        ->and(loFetch($actor, 'subgestores'))->toHaveCount(1);
});

// ---------------------------------------------------------------------------
// T018 -- US2: un Gestor ve a sus Generadores y Subgestores
// ---------------------------------------------------------------------------

test('FR-010 FR-017 US2: generadores para un Gestor puro trae CLIENT_AS_GESTOR y can_revoke según el permiso', function (bool $withRevoke) {
    $gestor = loOrganization(['GESTOR']);
    $clientA = loOrganization(['GENERATOR']);
    $clientB = loOrganization(['GENERATOR']);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $clientA->id, 'gestor_organization_id' => $gestor->id]);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $clientB->id, 'gestor_organization_id' => $gestor->id]);
    $actor = loActor($gestor->id, $withRevoke ? [...LO_ALL_READ, 'generator_gestor_relationships.revoke'] : LO_ALL_READ);

    $rows = loFetch($actor, 'generadores');

    expect(loSummary($rows))->toBe(collect(['CLIENT_AS_GESTOR:'.$clientA->id, 'CLIENT_AS_GESTOR:'.$clientB->id])->sort()->values()->all())
        ->and(collect($rows)->pluck('can_revoke')->unique()->all())->toBe([$withRevoke]);
})->with(['con revoke' => [true], 'sin revoke' => [false]]);

// Hallazgo B2 (especialista-seguridad, T027): un vínculo ya revocado no
// ofrece revocar otra vez, aunque la organización sea el proveedor.
test('FR-017: un vínculo revocado nunca es revocable', function () {
    $gestor = loOrganization(['GESTOR']);
    $active = GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $gestor->id]);
    $revoked = GeneratorGestorRelationship::factory()->revoked()->create(['gestor_organization_id' => $gestor->id]);
    $actor = loActor($gestor->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $rows = collect(loFetch($actor, 'generadores'))->keyBy('relationship_id');

    expect($rows[$active->id]['can_revoke'])->toBeTrue()
        ->and($rows[$revoked->id]['is_active'])->toBeFalse()
        ->and($rows[$revoked->id]['can_revoke'])->toBeFalse();
});

test('FR-011 FR-017 US2: subgestores para un Gestor puro trae SUBGESTOR_FOR_GESTOR sin revocar', function () {
    $gestor = loOrganization(['GESTOR']);
    $subgestor = loOrganization(['SUBGESTOR']);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id]);
    $actor = loActor($gestor->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $rows = loFetch($actor, 'subgestores');

    expect(loSummary($rows))->toBe(['SUBGESTOR_FOR_GESTOR:'.$subgestor->id])
        ->and($rows[0]['source'])->toBe('subgestor_gestor')
        ->and($rows[0]['can_revoke'])->toBeFalse();
});

test('FR-009 US2: gestores para un Gestor puro es vacío', function () {
    $gestor = loOrganization(['GESTOR']);
    $otherGestor = loOrganization(['GESTOR']);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $otherGestor->id, 'gestor_organization_id' => $gestor->id]);

    expect(loFetch(loActor($gestor->id), 'gestores'))->toBe([]);
});

// ---------------------------------------------------------------------------
// T020 -- US3: un Subgestor ve a sus Generadores y Gestores
// ---------------------------------------------------------------------------

test('FR-010 FR-017 US3: generadores para un Subgestor trae CLIENT_AS_SUBGESTOR revocable', function () {
    $subgestor = loOrganization(['SUBGESTOR']);
    $client = loOrganization(['GENERATOR']);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $client->id, 'subgestor_organization_id' => $subgestor->id]);
    $actor = loActor($subgestor->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $rows = loFetch($actor, 'generadores');

    expect(loSummary($rows))->toBe(['CLIENT_AS_SUBGESTOR:'.$client->id])
        ->and($rows[0]['source'])->toBe('generator_subgestor')
        ->and($rows[0]['can_revoke'])->toBeTrue();
});

test('FR-009 FR-014 FR-017 US3: gestores para un Subgestor trae SUBGESTOR_OF_GESTOR y marca al Gestor externo', function () {
    $subgestor = loOrganization(['SUBGESTOR']);
    $operating = loOrganization(['GESTOR']);
    $external = loOrganization(['GESTOR'], operatesInPlatform: false);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $operating->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $external->id]);
    $actor = loActor($subgestor->id, [...LO_ALL_READ, ...LO_ALL_REVOKE]);

    $rows = collect(loFetch($actor, 'gestores'))->keyBy('counterparty.id');

    expect($rows)->toHaveCount(2)
        ->and($rows[$external->id]['link_type'])->toBe('SUBGESTOR_OF_GESTOR')
        ->and($rows[$external->id]['counterparty']['is_reference_gestor'])->toBeTrue()
        ->and($rows[$operating->id]['counterparty']['is_reference_gestor'])->toBeFalse()
        ->and($rows->pluck('can_revoke')->unique()->all())->toBe([true]);
});

test('FR-011 US3: subgestores para un Subgestor puro es vacío', function () {
    $subgestor = loOrganization(['SUBGESTOR']);
    $client = loOrganization(['GENERATOR']);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $client->id, 'subgestor_organization_id' => $subgestor->id]);

    expect(loFetch(loActor($subgestor->id), 'subgestores'))->toBe([]);
});

// ---------------------------------------------------------------------------
// T023 -- US4: organización con varios roles
// ---------------------------------------------------------------------------

test('FR-001 FR-013 US4: Gestor+Generador ve sus Gestores y Subgestores de las dos fuentes', function () {
    $organization = loOrganization(['GESTOR', 'GENERATOR']);
    $myGestor = loOrganization(['GESTOR']);
    $mySubgestor = loOrganization(['SUBGESTOR']);
    $subgestorWorkingForMe = loOrganization(['SUBGESTOR']);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $organization->id, 'gestor_organization_id' => $myGestor->id]);
    GeneratorSubgestorRelationship::factory()->create(['generator_organization_id' => $organization->id, 'subgestor_organization_id' => $mySubgestor->id]);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $subgestorWorkingForMe->id, 'gestor_organization_id' => $organization->id]);
    $actor = loActor($organization->id);

    expect(loSummary(loFetch($actor, 'gestores')))->toBe(['GENERATOR_OF_GESTOR:'.$myGestor->id])
        ->and(loSummary(loFetch($actor, 'subgestores')))->toBe([
            'GENERATOR_OF_SUBGESTOR:'.$mySubgestor->id,
            'SUBGESTOR_FOR_GESTOR:'.$subgestorWorkingForMe->id,
        ]);
});

test('US4-4: un vínculo en dos direcciones con la misma organización da una fila en cada perspectiva', function () {
    $organization = loOrganization(['GESTOR', 'GENERATOR']);
    $partner = loOrganization(['GESTOR', 'GENERATOR']);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $organization->id, 'gestor_organization_id' => $partner->id]);
    GeneratorGestorRelationship::factory()->create(['generator_organization_id' => $partner->id, 'gestor_organization_id' => $organization->id]);
    $actor = loActor($organization->id);

    expect(loSummary(loFetch($actor, 'gestores')))->toBe(['GENERATOR_OF_GESTOR:'.$partner->id])
        ->and(loSummary(loFetch($actor, 'generadores')))->toBe(['CLIENT_AS_GESTOR:'.$partner->id]);
});

test('R1: la paginación combinada de dos fuentes no repite ni pierde filas', function () {
    $organization = loOrganization(['GESTOR', 'SUBGESTOR']);
    $sameInstant = now()->subDay();

    foreach (range(1, 10) as $_) {
        GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id, 'created_at' => $sameInstant]);
        GeneratorSubgestorRelationship::factory()->create(['subgestor_organization_id' => $organization->id, 'created_at' => $sameInstant]);
    }

    $actor = loActor($organization->id);

    $page1 = $this->actingAs($actor)->getJson('/api/admin/linked-organizations?counterparty=generadores&per_page=15&page=1')
        ->assertOk()->assertJsonPath('total', 20)->assertJsonPath('last_page', 2)->json('data');
    $page2 = $this->actingAs($actor)->getJson('/api/admin/linked-organizations?counterparty=generadores&per_page=15&page=2')
        ->assertOk()->json('data');

    $keys = collect([...$page1, ...$page2])->map(fn (array $row) => $row['source'].':'.$row['relationship_id']);

    expect($page1)->toHaveCount(15)
        ->and($page2)->toHaveCount(5)
        ->and($keys->unique())->toHaveCount(20)
        ->and($keys->filter(fn (string $key) => str_starts_with($key, 'generator_gestor:')))->toHaveCount(10);
});

test('R1: el orden es created_at descendente con desempate por source y relationship_id', function () {
    $organization = loOrganization(['GESTOR', 'SUBGESTOR']);
    $older = GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id, 'created_at' => now()->subDays(3)]);
    $newest = GeneratorSubgestorRelationship::factory()->create(['subgestor_organization_id' => $organization->id, 'created_at' => now()->subDay()]);
    $tieGestor = GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id, 'created_at' => now()->subDays(2)]);
    $tieSubgestor = GeneratorSubgestorRelationship::factory()->create(['subgestor_organization_id' => $organization->id, 'created_at' => now()->subDays(2)]);

    $keys = collect(loFetch(loActor($organization->id), 'generadores'))->map(fn (array $row) => $row['source'].':'.$row['relationship_id'])->all();

    expect($keys)->toBe([
        'generator_subgestor:'.$newest->id,
        'generator_subgestor:'.$tieSubgestor->id,
        'generator_gestor:'.$tieGestor->id,
        'generator_gestor:'.$older->id,
    ]);
});

test('FR-012 FR-001: un rol con el pivote inactivo no habilita su fuente', function () {
    $organization = loOrganization(['GENERATOR'], inactive: ['GESTOR']);
    GeneratorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id]);
    SubgestorGestorRelationship::factory()->create(['gestor_organization_id' => $organization->id]);

    $actor = loActor($organization->id);

    expect(loFetch($actor, 'generadores'))->toBe([])
        ->and(loFetch($actor, 'subgestores'))->toBe([]);
});
