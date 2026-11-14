<?php

use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\Vehicle;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US4, T026, FR-002, FR-013, FR-014b, aclaración 7, research R3,
// contracts §4): descargue parcial. Lo descargado se compara contra lo
// declarado; lo no descargado sigue a bordo con un reparto ESTIMADO por ítem
// (proporcional, no es "la macro"); se ofrece en el siguiente descargue del
// recorrido de la misma organización receptora; si el recorrido finaliza con
// remanente, el grupo queda `pending_unload` y se lista para Logística.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    // Solicitud con dos residuos en kg (60 + 40), mismo tratamiento y gestor (G).
    $this->twoItems = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 60], ['KG', 40]]);
    // Segunda recolección (requestA ya va en el recorrido del escenario).
    $this->second = $this->s->approvedRequest($this->s->generatorB, $this->s->branchB, 'DIRECT', [['KG', 50]]);
});

/**
 * Recorrido propio de G (otro vehículo y otra tripulación, para no cruzarse
 * con el del escenario) puesto En ruta. `$withSecondPlant`: recolección de
 * `twoItems` -> P1 -> recolección `second` -> P2 (las dos plantas son de G).
 *
 * @return array{route: TransportRoute, stops: list<TransportRouteStop>, driver: \App\Models\User}
 */
function urpRoute($test, bool $withSecondPlant): array
{
    $s = $test->s;
    $vehicle = Vehicle::factory()->create(['organization_id' => $s->gestor->id, 'branch_id' => $s->base->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG', 'max_volume_m3' => 20]);
    $driver = TransportPersonnel::factory()->create(['organization_id' => $s->gestor->id]);
    $driverUser = CollectionRouteScenario::crewAccount($driver);

    $stops = [$s->pickupPayload($test->twoItems), $s->unloadPayload($s->plant1)];

    if ($withSecondPlant) {
        $stops = [...$stops, $s->pickupPayload($test->second), $s->unloadPayload($s->plant2)];
    }

    $route = $s->createRoute($test, $s->gestorUser, $s->routePayload($stops, [
        'vehicle_id' => $vehicle->id, 'transport_personnel_id' => $driver->id, 'assistant_personnel_id' => null,
    ]));
    $route = $s->confirmRoute($test, $s->gestorUser, $route);
    $s->depart($test, $s->gestorUser, $route)->assertOk();

    return ['route' => $route->fresh(), 'stops' => TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all(), 'driver' => $driverUser];
}

/** Recoge la parada con esas cantidades, firma el manifiesto de cargue y sale. */
function urpCollect($test, TransportRouteStop $stop, array $quantities, $driver): void
{
    $test->m->collect($stop, $quantities, $driver);
    ManifestLoadScenario::signCollected($test, $stop, $driver);
    ManifestLoadScenario::departAll($test, $driver, $stop);
}

/** Cierra el descargue en PLATFORM declarando `$declared` (parcial con motivo si es menor). */
function urpClose($test, TransportRouteStop $stop, $driver, ?float $declared = null): UnloadReception
{
    $opened = $test->r->openReception($stop, $driver)->assertOk()->json('reception');
    $group = $opened['groups'][0];
    $value = $declared === null ? [] : [$group['id'] => ['declared_unload_kg' => $declared, 'partial_reason' => 'Tambor con fuga']];
    $test->r->declare($stop, $value, $driver)->assertOk();
    $reception = $test->r->receptionFor($stop);
    $test->r->weigh($reception)->assertOk();
    $test->r->signAsReceiver($reception)->assertOk();
    $test->r->signAsCarrier($reception, $driver)->assertOk();

    return $reception->fresh();
}

test('US4-1: parcial sin motivo -> 422 PARTIAL_REASON_REQUIRED', function () {
    ['stops' => [$pickup, $unload], 'driver' => $driver] = urpRoute($this, false);
    urpCollect($this, $pickup, [60, 40], $driver);
    $group = $this->r->openReception($unload, $driver)->assertOk()->json('reception.groups.0');

    $this->r->declare($unload, [$group['id'] => 70], $driver)->assertUnprocessable()
        ->assertJsonPath('code', 'PARTIAL_REASON_REQUIRED');
});

test('US4-1, R3: con motivo, el recibido se compara contra lo declarado y el remanente se reparte por ítem, marcado como estimado', function () {
    ['stops' => [$pickup, $unload], 'driver' => $driver] = urpRoute($this, false);
    urpCollect($this, $pickup, [60, 40], $driver);
    $group = $this->r->openReception($unload, $driver)->assertOk()->json('reception.groups.0');
    expect($group['loaded_weight_kg'])->toBe('100.000');

    $declared = $this->r->declare($unload, [$group['id'] => ['declared_unload_kg' => 70, 'partial_reason' => 'Tambor con fuga']], $driver)->assertOk()
        ->assertJsonPath('reception.groups.0.declared_unload_kg', '70.000')
        ->assertJsonPath('reception.groups.0.remaining_kg', '30.000')
        ->assertJsonPath('reception.groups.0.estimated_split.is_estimate', true)
        ->json('reception.groups.0.estimated_split.items');

    expect(collect($declared)->pluck('unloaded_weight_kg')->all())->toBe(['42.000', '28.000'])
        ->and(collect($declared)->pluck('remaining_weight_kg')->all())->toBe(['18.000', '12.000']);

    $reception = $this->r->receptionFor($unload);
    $this->r->weigh($reception, [$group['id'] => 71.4])->assertOk()
        ->assertJsonPath('reception.groups.0.discrepancy_kg', '1.400')
        ->assertJsonPath('reception.groups.0.discrepancy_percentage', '2.00');
});

test('R3: el reparto estimado suma exactamente lo declarado (redondeo a gramos)', function () {
    $request = $this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 10], ['KG', 10], ['KG', 10]]);
    $this->twoItems = $request;
    ['stops' => [$pickup, $unload], 'driver' => $driver] = urpRoute($this, false);
    urpCollect($this, $pickup, [10, 10, 10], $driver);
    $group = $this->r->openReception($unload, $driver)->assertOk()->json('reception.groups.0');

    $split = $this->r->declare($unload, [$group['id'] => ['declared_unload_kg' => 10, 'partial_reason' => 'Parte mojada']], $driver)->assertOk()
        ->json('reception.groups.0.estimated_split.items');

    expect(collect($split)->pluck('unloaded_weight_kg')->sort()->values()->all())->toBe(['3.333', '3.333', '3.334']);
});

test('US4-2, aclaración 7: el remanente se ofrece en el siguiente descargue de la misma receptora y deja de estar pendiente', function () {
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urpRoute($this, true);
    urpCollect($this, $pickup1, [60, 40], $driver);
    urpClose($this, $unload1, $driver, 70);
    ManifestLoadScenario::departAll($this, $driver, $unload1);
    urpCollect($this, $pickup2, [50], $driver);

    $group = $this->r->openReception($unload2, $driver)->assertOk()->json('reception.groups.0');
    expect($group['loaded_weight_kg'])->toBe('80.000')
        ->and($group['waste_count'])->toBe(3)
        ->and($group['remainder_kg'])->toBe('30.000');

    urpClose($this, $unload2, $driver);
    ManifestLoadScenario::departAll($this, $driver, $unload2);

    expect($route->fresh()->statusCode())->toBe('FIN')
        ->and(UnloadReceptionGroup::query()->where('pending_unload', true)->exists())->toBeFalse();
});

test('US4-2, FR-014b: si el recorrido finaliza con remanente, el grupo queda pending_unload y se lista para Logística', function () {
    ['route' => $route, 'stops' => [$pickup, $unload], 'driver' => $driver] = urpRoute($this, false);
    urpCollect($this, $pickup, [60, 40], $driver);
    $reception = urpClose($this, $unload, $driver, 70);
    ManifestLoadScenario::departAll($this, $driver, $unload);

    expect($route->fresh()->statusCode())->toBe('FIN')
        ->and($reception->groups()->sole()->pending_unload)->toBeTrue();

    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/unload-receptions/pending-unload')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reception_id', $reception->id)
        ->assertJsonPath('data.0.route.route_code', $route->route_code)
        ->assertJsonPath('data.0.plant.id', $this->s->plant1->id)
        ->assertJsonPath('data.0.gestor.id', $this->s->gestor->id)
        ->assertJsonPath('data.0.remaining_kg', '30.000')
        ->assertJsonPath('data.0.partial_reason', 'Tambor con fuga');

    // La tripulación no lista; otra organización no ve lo de G.
    $this->actingAs($driver)->getJson('/api/admin/unload-receptions/pending-unload')->assertForbidden();
    $outsider = actorWithSeededRoles(['LOGÍSTICA'], CollectionRouteScenario::organization('GESTOR')->id);
    $this->actingAs($outsider)->getJson('/api/admin/unload-receptions/pending-unload')->assertOk()->assertJsonCount(0, 'data');
});

test('FR-013: requires_conciliation=1 en el listado, del lado del transportador y de la receptora', function () {
    ['stops' => [$pickup, $unload], 'driver' => $driver] = urpRoute($this, false);
    urpCollect($this, $pickup, [60, 40], $driver);
    $this->r->declare($unload, [], $driver)->assertOk();
    $reception = $this->r->receptionFor($unload);
    $this->r->weigh($reception, 1.5)->assertOk();

    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=1')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $reception->id)
        ->assertJsonPath('data.0.requires_conciliation', true);
    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=0')->assertOk()
        ->assertJsonCount(0, 'data');

    $this->r->listReceptions(null, ['requires_conciliation' => 1])->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $reception->id);

    // Otra organización no ve las del transportador.
    $outsider = actorWithSeededRoles(['LOGÍSTICA'], CollectionRouteScenario::organization('GESTOR')->id);
    $this->actingAs($outsider)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=1')->assertOk()->assertJsonCount(0, 'data');
});

test('T028a, aclaración 12: el siguiente descargue de la misma receptora sin recolecciones propias no se salta si hay remanente a bordo', function () {
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urpRoute($this, true);
    urpCollect($this, $pickup1, [60, 40], $driver);
    urpClose($this, $unload1, $driver, 70);
    ManifestLoadScenario::departAll($this, $driver, $unload1);

    // La recolección propia de P2 no se recoge: sin el remanente, P2 quedaría SKIPPED.
    ManifestLoadScenario::ensureArrived($this, $pickup2, $driver);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$pickup2->id}/not-collected", [
        'expected_version' => $route->fresh()->version, 'reason' => 'Sede cerrada.',
    ])->assertOk();

    expect($unload2->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_PENDING);
    ManifestLoadScenario::departAll($this, $driver, $pickup2);

    $group = $this->r->openReception($unload2, $driver)->assertOk()->json('reception.groups.0');
    expect($group['loaded_weight_kg'])->toBe('30.000')
        ->and($group['remainder_kg'])->toBe('30.000');

    urpClose($this, $unload2, $driver);
    ManifestLoadScenario::departAll($this, $driver, $unload2);

    expect($route->fresh()->statusCode())->toBe('FIN')
        ->and(UnloadReceptionGroup::query()->where('pending_unload', true)->exists())->toBeFalse();
});

test('T028a, aclaración 12: sin remanente, el descargue sin recolecciones sigue quedando SKIPPED', function () {
    ['route' => $route, 'stops' => [$pickup1, $unload1, $pickup2, $unload2], 'driver' => $driver] = urpRoute($this, true);
    urpCollect($this, $pickup1, [60, 40], $driver);
    urpClose($this, $unload1, $driver);
    ManifestLoadScenario::departAll($this, $driver, $unload1);

    ManifestLoadScenario::ensureArrived($this, $pickup2, $driver);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$pickup2->id}/not-collected", [
        'expected_version' => $route->fresh()->version, 'reason' => 'Sede cerrada.',
    ])->assertOk();

    expect($unload2->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_SKIPPED);
});
