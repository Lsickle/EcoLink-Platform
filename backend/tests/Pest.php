<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\GeneratorGestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Role;
use App\Models\TransportPersonnel;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Unit');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

/**
 * Reparto por lado (decisión del usuario, 2026-10-12): LOGÍSTICA = lado
 * transportador, OPERACIONES = lado planta receptora. Devuelve el rol de
 * sistema REAL (tal como lo deja `RolePermissionSeeder`) que cubre todos los
 * `$codes` pedidos, o ambos si ninguno los cubre por sí solo (actor de una
 * organización que es transportadora y receptora a la vez).
 *
 * Lo usan los fixtures de descargue (`urActor()`/`muActor()`): antes
 * asignaban LOGÍSTICA a ciegas e ignoraban `$codes`, lo que dejó de ser
 * válido cuando el lado receptor pasó a OPERACIONES.
 *
 * @param  list<string>  $codes
 * @return list<string>
 */
function seededTransportSideRoleCodesFor(array $codes): array
{
    $sideRoleCodes = ['LOGÍSTICA', 'OPERACIONES'];

    foreach ($sideRoleCodes as $roleCode) {
        $granted = Role::query()->where('code', $roleCode)->firstOrFail()
            ->permissions()->wherePivot('is_active', true)->pluck('code')->all();

        if (array_diff($codes, $granted) === []) {
            return [$roleCode];
        }
    }

    return $sideRoleCodes;
}

/**
 * Usuario con EXACTAMENTE los roles de sistema indicados (ya sembrados), sin
 * permisos ad-hoc -- para probar el RBAC real de producción.
 *
 * @param  list<string>  $roleCodes
 */
function actorWithSeededRoles(array $roleCodes, ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    foreach ($roleCodes as $roleCode) {
        UserRole::query()->create([
            'user_id' => $actor->id,
            'role_id' => Role::query()->where('code', $roleCode)->firstOrFail()->id,
            'is_active' => true,
        ]);
    }

    return $actor;
}

/**
 * Spec 009 (R5): la creación MANUAL de una solicitud de descargue es solo
 * autotransporte. Los módulos que se apoyan en una solicitud manual
 * (cita de recepción, manifiesto de descargue) arman con esto lo mínimo
 * para que `store()` la acepte: vínculo `$carrier` (Generador) -> dueño de
 * `$receivingBranch`, `$waste` del Generador en APR con una evaluación
 * técnicamente completa de ese dueño, y una sede de origen propia. El
 * payload resultante no cambia lo que esos tests verifican (FR-027).
 */
function selfTransportUnloadRequestPayload(Organization $carrier, Branch $receivingBranch, Waste $waste, array $overrides = []): array
{
    ensureGeneratorBusinessRole($carrier);

    GeneratorGestorRelationship::query()->firstOrCreate([
        'generator_organization_id' => $carrier->id,
        'gestor_organization_id' => $receivingBranch->organization_id,
    ]);

    $waste->forceFill(['organization_id' => $carrier->id, 'status' => Waste::STATUS_APPROVED])->save();

    if (! WasteTreatmentApproval::query()->where('waste_id', $waste->id)->where('organization_id', $receivingBranch->organization_id)->exists()) {
        WasteTreatmentApproval::factory()->viable()->create([
            'organization_id' => $receivingBranch->organization_id,
            'waste_id' => $waste->id,
        ]);
    }

    return array_replace([
        'target_organization_id' => $receivingBranch->organization_id,
        'receiving_branch_id' => $receivingBranch->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $carrier->id])->id,
        'items' => [['waste_id' => $waste->id, 'requested_quantity' => 100, 'unit_of_measure' => 'KG']],
    ], $overrides);
}

/**
 * Vehículo y conductor activos de `$carrier`, obligatorios para enviar una
 * solicitud manual (spec 009, FR-017).
 *
 * @return array{vehicle_id: int, transport_personnel_id: int}
 */
function selfTransportResources(Organization $carrier): array
{
    return [
        'vehicle_id' => Vehicle::factory()->create(['organization_id' => $carrier->id])->id,
        'transport_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $carrier->id])->id,
    ];
}

/**
 * Spec 009 (T044e): `UnloadRequestController::store()` exige que el
 * transportador sea Generador (`can_generate_waste`), igual que la solicitud
 * de cargue. Asigna el rol de negocio GENERATOR si falta.
 */
function ensureGeneratorBusinessRole(Organization $organization): void
{
    if ($organization->hasCapability('can_generate_waste')) {
        return;
    }

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', 'GENERATOR')->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
}
