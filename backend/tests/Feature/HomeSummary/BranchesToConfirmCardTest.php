<?php

use App\Models\Branch;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\SidebarModuleSeeder;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T014 y T037a, aclaraciones 18 y 25, research R2, SC-002, SC-003):
// dos tarjetas de sedes por confirmar, una por pestaña de
// `GET branches/location-review`:
//   - "Sedes propias por confirmar" (`scope=own`): `branches.read` para ver la
//     pestaña y `branches.update` para confirmar (`BranchGeolocationPolicy::manageAsOwner`);
//   - "Sedes de clientes por confirmar" (`scope=schedulable`):
//     `transport_schedules.update`, que es a la vez el permiso de la pestaña y
//     el de confirmar (`manageAsScheduler`; el resto de sus condiciones es el
//     mismo alcance de la pestaña).
// Desglose sin ubicación / por confirmar. No aparecen al staff (aclaración 1).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this, crewAccounts: false);
    $this->seed(SidebarModuleSeeder::class);
    foreach ([$this->s->gestor, $this->s->subgestor, $this->s->generatorA] as $organization) {
        $organization->enableAllSidebarModulesByDefault();
    }

    // Gestor: base y planta 2 sin ubicación, planta 1 confirmada.
    $this->s->confirmLocation($this->s->plant1, 4.70, -74.23);
    // Clientes que programa el Gestor (requestA, requestB): A por confirmar, B sin ubicación.
    $this->s->withPendingLocation($this->s->branchA);
});

/** Usuario con SOLO los permisos indicados (rol ad hoc), para separar las dos pestañas. */
function btcActor(array $codes, int $tenantId): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantId]);
    $role = Role::factory()->create();

    foreach ($codes as $code) {
        $permission = Permission::query()->where('code', $code)->firstOrFail();
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

/** @return array<string, array<string, mixed>> */
function btcCards($test, User $user): array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->keyBy('key')->all();
}

/** `total` de la pestaña (por defecto NONE + PENDING). */
function btcTabTotal($test, User $user, string $scope): int
{
    return $test->actingAs($user)->getJson('/api/admin/branches/location-review?scope='.$scope)->assertOk()->json('meta.total');
}

test('spec 017 T037a aclaración 25 / SC-002: sedes propias por confirmar = total de la pestaña Propias, para quien puede confirmarlas', function () {
    $owner = btcActor(['branches.read', 'branches.update'], $this->s->gestor->id);
    $cards = btcCards($this, $owner);

    expect($cards['own_branches_to_confirm'])->toBe([
        'key' => 'own_branches_to_confirm',
        'module' => 'ORGANIZACION',
        'label' => 'Sedes propias por confirmar',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [['key' => 'NONE', 'label' => 'Sin ubicación', 'count' => 2]],
        'href' => '/admin/branches/location-review?scope=own',
    ])->and(btcTabTotal($this, $owner, 'own'))->toBe(2)
        ->and($cards)->not->toHaveKey('client_branches_to_confirm');
});

test('spec 017 T037a aclaraciones 18 y 25: con branches.read pero sin branches.update (pestaña Propias en solo lectura) no recibe la tarjeta propia', function () {
    $reader = btcActor(['branches.read'], $this->s->gestor->id);

    expect(btcCards($this, $reader))->not->toHaveKey('own_branches_to_confirm');
});

test('spec 017 T037a aclaración 25 / SC-002: sedes de clientes por confirmar = total de la pestaña Clientes', function () {
    $scheduler = btcActor(['transport_schedules.update'], $this->s->gestor->id);
    $cards = btcCards($this, $scheduler);

    expect($cards['client_branches_to_confirm'])->toBe([
        'key' => 'client_branches_to_confirm',
        'module' => 'ORGANIZACION',
        'label' => 'Sedes de clientes por confirmar',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [
            ['key' => 'NONE', 'label' => 'Sin ubicación', 'count' => 1],
            ['key' => 'PENDING', 'label' => 'Por confirmar', 'count' => 1],
        ],
        'href' => '/admin/branches/location-review?scope=schedulable',
    ])->and(btcTabTotal($this, $scheduler, 'schedulable'))->toBe(2)
        ->and($cards)->not->toHaveKey('own_branches_to_confirm');
});

test('spec 017 T037a: LOGÍSTICA (branches.read sin branches.update, con transport_schedules.update) recibe solo la de clientes; ADMINISTRADOR, las dos', function () {
    $logisticsCards = btcCards($this, $this->s->gestorUser);
    $adminCards = btcCards($this, actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id));

    expect($logisticsCards)->not->toHaveKey('own_branches_to_confirm')
        ->and($logisticsCards['client_branches_to_confirm']['count'])->toBe(btcTabTotal($this, $this->s->gestorUser, 'schedulable'))
        ->and($adminCards['own_branches_to_confirm']['count'])->toBe(2)
        ->and($adminCards['client_branches_to_confirm']['count'])->toBe(2);
});

test('spec 017 T037a SC-003: las sedes de otra organización no cuentan', function () {
    Branch::factory()->count(3)->create(['organization_id' => $this->s->subgestor->id]);
    $owner = btcActor(['branches.read', 'branches.update'], $this->s->gestor->id);
    $subgestorOwner = btcActor(['branches.read', 'branches.update', 'transport_schedules.update'], $this->s->subgestor->id);
    $subgestorCards = btcCards($this, $subgestorOwner);

    expect(btcCards($this, $owner)['own_branches_to_confirm']['count'])->toBe(2)
        // Subgestor: 2 sedes del escenario + 3 nuevas; y la sede C que programa (cadena y delegada).
        ->and($subgestorCards['own_branches_to_confirm']['count'])->toBe(5)
        ->and($subgestorCards['client_branches_to_confirm']['count'])->toBe(1);
});

test('spec 017 T037a aclaración 1: el personal de EcoLink no recibe ninguna; sin permisos, tampoco', function () {
    foreach ([$this->s->staffUser(), btcActor([], $this->s->gestor->id)] as $user) {
        expect(btcCards($this, $user))->not->toHaveKey('own_branches_to_confirm')->not->toHaveKey('client_branches_to_confirm');
    }
});
