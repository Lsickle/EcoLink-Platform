<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use Database\Seeders\SidebarModuleSeeder;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T013, US1 escenario 3, aclaraciones 3 y 8, SC-002, SC-003):
// tarjeta "Descargues por resolver" = remanentes pendientes de descargue
// (siempre) + descargues fuera de tolerancia de los últimos 30 días, con
// desglose en dos; enlaza a la vista del transportador con `since=30d`.

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->seed(SidebarModuleSeeder::class);
    $this->carrier = CollectionRouteScenario::organization('GESTOR');
    $this->carrier->enableAllSidebarModulesByDefault();
    $this->otherCarrier = CollectionRouteScenario::organization('TRANSPORTER');
    $this->otherCarrier->enableAllSidebarModulesByDefault();
    $this->plantOrganization = CollectionRouteScenario::organization('GESTOR');
    $this->plant = Branch::factory()->create(['organization_id' => $this->plantOrganization->id]);
    $this->logistics = actorWithSeededRoles(['LOGÍSTICA'], $this->carrier->id);
    $this->otherLogistics = actorWithSeededRoles(['LOGÍSTICA'], $this->otherCarrier->id);
});

/** Recepción de un recorrido de `$carrier` con un grupo; `$group` ajusta el grupo. */
function utrReception($test, Organization $carrier, array $overrides = [], array $group = []): UnloadReception
{
    $route = TransportRoute::factory()->trip('FIN')->create(['organization_id' => $carrier->id]);
    $unloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrier->id,
        'carrier_organization_id' => $carrier->id,
        'receiving_branch_id' => $test->plant->id,
        'transport_route_id' => $route->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'APPROVED')->value('id'),
    ]);
    $reception = UnloadReception::factory()->create([
        'transport_route_id' => $route->id,
        'receiving_branch_id' => $test->plant->id,
        'unload_request_id' => $unloadRequest->id,
        'status' => UnloadReception::STATUS_DECLARED,
        'declared_at' => now(),
        ...$overrides,
    ]);
    UnloadReceptionGroup::factory()->create(['unload_reception_id' => $reception->id, 'gestor_organization_id' => $test->plantOrganization->id, ...$group]);

    return $reception;
}

/** @return array<string, mixed>|null */
function utrCard($test, User $user): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'unloads_to_resolve');
}

test('spec 017 T013 US1-3 / aclaración 3: remanentes pendientes más fuera de tolerancia de los últimos 30 días, desglosados en dos', function () {
    utrReception($this, $this->carrier, group: ['pending_unload' => true]);
    utrReception($this, $this->carrier, ['requires_conciliation' => true, 'weighed_at' => now()->subDays(3)]);
    utrReception($this, $this->carrier, ['requires_conciliation' => true, 'weighed_at' => now()->subDays(10)]);
    // Fuera de la ventana y dentro de la tolerancia: no cuentan.
    utrReception($this, $this->carrier, ['requires_conciliation' => true, 'weighed_at' => now()->subDays(45)]);
    utrReception($this, $this->carrier, ['requires_conciliation' => false, 'weighed_at' => now()]);

    expect(utrCard($this, $this->logistics))->toBe([
        'key' => 'unloads_to_resolve',
        'module' => 'LOGISTICA',
        'label' => 'Descargues por resolver',
        'status' => 'ok',
        'count' => 3,
        'breakdown' => [
            ['key' => 'pending_unload', 'label' => 'Remanentes por descargar', 'count' => 1],
            ['key' => 'conciliation', 'label' => 'Fuera de tolerancia (30 días)', 'count' => 2],
        ],
        'href' => '/admin/unload-receptions/carrier?since=30d',
    ]);
});

test('spec 017 T013 SC-002: el número es la suma de los totales de los dos listados que muestra la vista con since=30d', function () {
    utrReception($this, $this->carrier, group: ['pending_unload' => true]);
    utrReception($this, $this->carrier, group: ['pending_unload' => true]);
    utrReception($this, $this->carrier, ['requires_conciliation' => true, 'weighed_at' => now()->subDays(29)]);
    utrReception($this, $this->carrier, ['requires_conciliation' => true, 'weighed_at' => now()->subDays(31)]);

    $card = utrCard($this, $this->logistics);
    $pending = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions/pending-unload')->assertOk()->json('meta.total');
    $conciliation = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=1&since=30d')->assertOk()->json('meta.total');

    expect($card['count'])->toBe($pending + $conciliation)->toBe(3);
});

test('spec 017 T013 SC-003: los descargues de otra organización no cuentan', function () {
    utrReception($this, $this->otherCarrier, ['requires_conciliation' => true, 'weighed_at' => now()], ['pending_unload' => true]);
    // Fila con el tenant del transportador pero de un recorrido ajeno (spec 015, hallazgo 4): tampoco.
    utrReception($this, $this->otherCarrier, ['requires_conciliation' => true, 'weighed_at' => now()], ['pending_unload' => true])
        ->forceFill(['tenant_organization_id' => $this->carrier->id])->save();

    expect(utrCard($this, $this->logistics))->toMatchArray(['count' => 0, 'breakdown' => []])
        ->and(utrCard($this, $this->otherLogistics)['count'])->toBe(2);
});

test('spec 017 T013 aclaración 1: la tarjeta es tenant; el personal de EcoLink no la recibe (los listados le responden 403)', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));

    expect(utrCard($this, $staff))->toBeNull();
});
