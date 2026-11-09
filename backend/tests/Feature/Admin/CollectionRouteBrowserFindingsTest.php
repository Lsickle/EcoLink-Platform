<?php

use App\Models\Branch;
use App\Models\Department;
use App\Models\GestorCarrierAuthorization;
use App\Models\Locality;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\TransportPersonnel;
use App\Models\TransportRouteStop;
use App\Models\UnloadRequest;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CollectionRouteScenario;

// Spec 012 -- hallazgos de la prueba en navegador (2026-11-09).

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this);
});

function crbfStaff()
{
    return actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
}

// --- 1. GET /collection-routes/resources (FR-015) --------------------------

test('resources: LOGÍSTICA recibe 200 con vehículos, personal y sedes activos de su organización, con la forma del contrato', function () {
    $inactiveVehicle = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'is_active' => false]);
    $inactiveDriver = TransportPersonnel::factory()->create(['organization_id' => $this->s->gestor->id, 'is_active' => false]);
    $unlinkedDriver = TransportPersonnel::factory()->create(['organization_id' => $this->s->gestor->id]);
    $unlinkedDriver->person->organizationLinks()->update(['is_active' => false]);
    $inactiveBranch = Branch::factory()->create(['organization_id' => $this->s->gestor->id, 'is_active' => false]);

    $response = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/resources')->assertOk();

    $vehicles = collect($response->json('data.vehicles'))->keyBy('id');
    expect($vehicles->keys()->all())->toEqualCanonicalizing([
        $this->s->vehicle->id, $this->s->vehicleWithoutM3->id, $this->s->vehicleOutOfService->id,
    ])->not->toContain($inactiveVehicle->id);
    expect(array_keys($vehicles[$this->s->vehicle->id]))->toEqualCanonicalizing([
        'id', 'plate_number', 'vehicle_type', 'operational_status', 'max_load_capacity', 'capacity_unit',
        'max_volume_m3', 'capacity_kg', 'capacity_m3', 'branch_id', 'is_assignable',
    ])
        ->and($vehicles[$this->s->vehicle->id]['branch_id'])->toBe($this->s->base->id)
        ->and((float) $vehicles[$this->s->vehicle->id]['max_volume_m3'])->toBe(10.0)
        ->and($vehicles[$this->s->vehicle->id]['is_assignable'])->toBeTrue()
        ->and($vehicles[$this->s->vehicleOutOfService->id]['is_assignable'])->toBeFalse();

    $personnelIds = [$this->s->driver->id, $this->s->otherDriver->id, $this->s->assistant->id];
    expect(collect($response->json('data.drivers'))->pluck('id')->all())->toEqualCanonicalizing($personnelIds)
        ->and(collect($response->json('data.assistants'))->pluck('id')->all())->toEqualCanonicalizing($personnelIds);
    $driver = collect($response->json('data.drivers'))->firstWhere('id', $this->s->driver->id);
    expect(array_keys($driver))->toEqualCanonicalizing(['id', 'person'])
        ->and(array_keys($driver['person']))->toEqualCanonicalizing(['id', 'full_name']);

    $branches = collect($response->json('data.start_branches'));
    expect($branches->pluck('id')->all())->toEqualCanonicalizing([$this->s->plant1->id, $this->s->plant2->id, $this->s->base->id])
        ->not->toContain($inactiveBranch->id)
        ->and(array_keys($branches->firstWhere('id', $this->s->base->id)))->toEqualCanonicalizing(['id', 'name', 'address', 'organization_id']);

    expect($response->json('data.drivers'))->not->toContain(fn ($row) => in_array($row['id'], [$inactiveDriver->id, $unlinkedDriver->id], true));
});

test('resources: el ADMINISTRADOR de la organización que programa también recibe 200', function () {
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id))
        ->getJson('/api/admin/collection-routes/resources')->assertOk();
});

test('resources: un Generador recibe 403', function () {
    $this->actingAs($this->s->generatorAUser)->getJson('/api/admin/collection-routes/resources')->assertForbidden();
});

test('resources: ninguna organización ve recursos de otra', function () {
    $response = $this->actingAs($this->s->subgestorUser)->getJson('/api/admin/collection-routes/resources')->assertOk();

    expect(collect($response->json('data.vehicles'))->pluck('id')->all())->toBe([$this->s->subgestorVehicle->id])
        ->and(collect($response->json('data.drivers'))->pluck('id')->all())->toBe([$this->s->subgestorDriver->id])
        ->and(collect($response->json('data.start_branches'))->pluck('id')->all())->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);
});

test('resources: organization_id prohibido para el tenant y obligatorio para EcoLink', function () {
    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/resources?organization_id={$this->s->subgestor->id}")
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');

    $staff = crbfStaff();
    $this->actingAs($staff)->getJson('/api/admin/collection-routes/resources')
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');

    $response = $this->actingAs($staff)->getJson("/api/admin/collection-routes/resources?organization_id={$this->s->subgestor->id}")->assertOk();
    expect(collect($response->json('data.vehicles'))->pluck('id')->all())->toBe([$this->s->subgestorVehicle->id]);
});

// --- 1b. Facetas geográficas de pending-items (FR-009) ---------------------

test('pending-items: facets con departamentos, municipios y localidades de TODAS las pendientes del actor, sin paginar ni filtrar', function () {
    $cundinamarca = Department::factory()->create(['name' => 'Cundinamarca']);
    $bogotaDept = Department::factory()->create(['name' => 'Bogotá D.C.']);
    $mosquera = Municipality::factory()->create(['department_id' => $cundinamarca->id, 'name' => 'Mosquera']);
    $bogota = Municipality::factory()->create(['department_id' => $bogotaDept->id, 'name' => 'Bogotá']);
    $chapinero = Locality::factory()->create(['municipality_id' => $bogota->id, 'name' => 'Chapinero']);
    $otherMunicipality = Municipality::factory()->create(['department_id' => $cundinamarca->id, 'name' => 'Funza']);

    $this->s->branchA->forceFill(['department_id' => $cundinamarca->id, 'municipality_id' => $mosquera->id])->save();
    $this->s->branchB->forceFill(['department_id' => $bogotaDept->id, 'municipality_id' => $bogota->id, 'locality_id' => $chapinero->id])->save();
    // Sede de la solicitud de cadena: le toca al Subgestor, no entra en las facetas del Gestor.
    $this->s->branchC->forceFill(['department_id' => $cundinamarca->id, 'municipality_id' => $otherMunicipality->id])->save();

    $response = $this->actingAs($this->s->gestorUser)
        ->getJson("/api/admin/collection-routes/pending-items?per_page=1&municipality_id={$mosquera->id}")
        ->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('facets.departments'))->toEqualCanonicalizing([
            ['id' => $cundinamarca->id, 'name' => 'Cundinamarca'],
            ['id' => $bogotaDept->id, 'name' => 'Bogotá D.C.'],
        ])
        ->and($response->json('facets.municipalities'))->toEqualCanonicalizing([
            ['id' => $mosquera->id, 'name' => 'Mosquera', 'department_id' => $cundinamarca->id],
            ['id' => $bogota->id, 'name' => 'Bogotá', 'department_id' => $bogotaDept->id],
        ])
        ->and($response->json('facets.localities'))->toBe([
            ['id' => $chapinero->id, 'name' => 'Chapinero', 'municipality_id' => $bogota->id],
        ]);

    $subgestor = $this->actingAs($this->s->subgestorUser)->getJson('/api/admin/collection-routes/pending-items')->assertOk();
    expect(collect($subgestor->json('facets.municipalities'))->pluck('id')->all())->toBe([$otherMunicipality->id]);
});

test('pending-items: filtra por department_id', function () {
    $department = Department::factory()->create();
    $municipality = Municipality::factory()->create(['department_id' => $department->id]);
    $this->s->branchA->forceFill(['department_id' => $department->id, 'municipality_id' => $municipality->id])->save();

    $response = $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/pending-items?department_id={$department->id}")->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$this->s->requestA->id]);
});

// --- 3. Calendario viejo: solo lo que el actor puede programar -------------

test('service-requests?schedulable=1: el Gestor no ve como disponible una solicitud de cadena (SchedulingAuthorization)', function () {
    $ids = fn ($actor, string $query = '') => collect($this->actingAs($actor)->getJson('/api/admin/service-requests?per_page=100'.$query)->assertOk()->json('data'))->pluck('id')->all();
    // LOGÍSTICA no tiene `service_requests.read`: el Calendario viejo lo usa el ADMINISTRADOR.
    $gestorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);
    $subgestorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->subgestor->id);

    // Sin el parámetro, el listado general sigue igual (el Gestor ve la cadena).
    expect($ids($gestorAdmin))->toContain($this->s->requestC->id);

    expect($ids($gestorAdmin, '&schedulable=1'))->toEqualCanonicalizing([$this->s->requestA->id, $this->s->requestB->id])
        ->and($ids($subgestorAdmin, '&schedulable=1'))->toEqualCanonicalizing([$this->s->requestC->id, $this->s->requestCDelegated->id])
        ->and($ids($this->s->generatorAUser, '&schedulable=1'))->toBe([]);
});

test('service-requests?schedulable=1 para EcoLink: organization_id es la organización que programa', function () {
    $response = $this->actingAs(crbfStaff())->getJson("/api/admin/service-requests?per_page=100&schedulable=1&organization_id={$this->s->subgestor->id}")->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toEqualCanonicalizing([$this->s->requestC->id, $this->s->requestCDelegated->id]);
});

// --- 4. Fecha de la Solicitud de Descargue sin llegada estimada (R5) -------

test('R5: sin llegada estimada al descargue, la Solicitud de Descargue toma el fin estimado del recorrido', function () {
    $plannedEnd = now()->addDay()->setTime(17, 0)->startOfMinute();
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ], ['planned_end_at' => $plannedEnd->toIso8601ZuluString()]));

    $this->s->confirmRoute($this, $this->s->gestorUser, $route);

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();
    expect(Carbon::parse($unloadRequest->estimated_arrival_at)->equalTo($plannedEnd))->toBeTrue();
});

test('R5: sin llegada estimada ni fin estimado, toma la salida del recorrido; con llegada, la llegada', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->s->confirmRoute($this, $this->s->gestorUser, $route);

    expect(Carbon::parse(UnloadRequest::query()->where('transport_route_id', $route->id)->sole()->estimated_arrival_at)->equalTo($route->departure_at))->toBeTrue();

    $arrival = now()->addDay()->setTime(15, 30)->startOfMinute();
    $withArrival = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1, ['planned_arrival_at' => $arrival->toIso8601ZuluString()]),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]));
    $this->s->confirmRoute($this, $this->s->gestorUser, $withArrival);

    expect(Carbon::parse(UnloadRequest::query()->where('transport_route_id', $withArrival->id)->sole()->estimated_arrival_at)->equalTo($arrival))->toBeTrue();
});

// --- 5. Delegada: la planta esperada es la del Subgestor -------------------

test('S6: una recolección DELEGADA que descarga en una planta propia del Subgestor no advierte PLANT_NOT_TREATMENT_BRANCH', function () {
    $response = $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestCDelegated),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]))->assertCreated();

    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->not->toContain('PLANT_NOT_TREATMENT_BRANCH');
});

test('S6: la CADENA que descarga en la planta propia del Subgestor sigue advirtiendo', function () {
    $response = $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]))->assertCreated();

    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->toContain('PLANT_NOT_TREATMENT_BRANCH');
});

// --- 6. Advertencias por parada --------------------------------------------

test('warnings: cada advertencia trae stop_id y stop_index (posición en stops); las del recorrido, null', function () {
    // Otro recorrido con el mismo vehículo a la misma hora -> RESOURCE_OVERLAP (del recorrido).
    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload());

    $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->unloadPayload($this->s->plant1),
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant2),
    ]))->assertCreated();

    $stops = $response->json('collection_route.stops');
    $warnings = collect($response->json('collection_route.warnings'));

    foreach ($warnings as $warning) {
        expect($warning)->toHaveKeys(['stop_id', 'stop_index']);
    }

    $plant = $warnings->firstWhere('code', 'PLANT_NOT_TREATMENT_BRANCH');
    expect($plant['stop_index'])->toBe(1)
        ->and($plant['stop_id'])->toBe($stops[1]['id'])
        ->and(TransportRouteStop::query()->find($plant['stop_id'])->stop_type)->toBe('PICKUP');

    $overlap = $warnings->firstWhere('code', 'RESOURCE_OVERLAP');
    expect($overlap['stop_id'])->toBeNull()
        ->and($overlap['stop_index'])->toBeNull();
});

// --- 7. Aislamiento multi-tenant de resources y facets ---------------------

test('resources: el transportista de Modalidad 3 ve solo sus vehículos, personal y sedes, nada del Gestor que lo autorizó', function () {
    $carrier = CollectionRouteScenario::organization('TRANSPORTER');
    $carrierVehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $carrierDriver = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    $carrierBase = Branch::factory()->create(['organization_id' => $carrier->id]);
    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $response = $this->actingAs(actorWithSeededRoles(['LOGÍSTICA'], $carrier->id))
        ->getJson('/api/admin/collection-routes/resources')->assertOk();

    expect(collect($response->json('data.vehicles'))->pluck('id')->all())->toBe([$carrierVehicle->id])
        ->and(collect($response->json('data.drivers'))->pluck('id')->all())->toBe([$carrierDriver->id])
        ->and(collect($response->json('data.assistants'))->pluck('id')->all())->toBe([$carrierDriver->id])
        ->and(collect($response->json('data.start_branches'))->pluck('id')->all())->toBe([$carrierBase->id]);
});

test('pending-items: las facets no incluyen geografía de pendientes de otra organización; el Gestor tampoco ve la de la cadena del Subgestor', function () {
    $ownDept = Department::factory()->create();
    $ownMunicipality = Municipality::factory()->create(['department_id' => $ownDept->id]);
    $this->s->branchA->forceFill(['department_id' => $ownDept->id, 'municipality_id' => $ownMunicipality->id])->save();

    // Solicitud DIRECTA aprobada de otro Gestor, sin relación con el escenario.
    $foreignDept = Department::factory()->create();
    $foreignMunicipality = Municipality::factory()->create(['department_id' => $foreignDept->id]);
    $foreignLocality = Locality::factory()->create(['municipality_id' => $foreignMunicipality->id]);
    $otherGestor = CollectionRouteScenario::organization('GESTOR');
    $foreignGenerator = CollectionRouteScenario::organization('GENERATOR');
    $foreignBranch = Branch::factory()->create([
        'organization_id' => $foreignGenerator->id,
    ]);
    $foreignBranch->forceFill(['department_id' => $foreignDept->id, 'municipality_id' => $foreignMunicipality->id, 'locality_id' => $foreignLocality->id])->save();
    $foreignRequest = $this->s->approvedRequest($foreignGenerator, $foreignBranch, 'DIRECT', [['KG', 50]]);
    $foreignRequest->forceFill(['counterparty_organization_id' => $otherGestor->id, 'gestor_organization_id' => $otherGestor->id])->save();

    // Sede de la cadena / delegada (la programa el Subgestor).
    $chainDept = Department::factory()->create();
    $chainMunicipality = Municipality::factory()->create(['department_id' => $chainDept->id]);
    $chainLocality = Locality::factory()->create(['municipality_id' => $chainMunicipality->id]);
    $this->s->branchC->forceFill(['department_id' => $chainDept->id, 'municipality_id' => $chainMunicipality->id, 'locality_id' => $chainLocality->id])->save();

    $facetIds = fn ($actor, string $facet) => collect($this->actingAs($actor)->getJson('/api/admin/collection-routes/pending-items')->assertOk()->json("facets.{$facet}"))->pluck('id')->all();

    expect($facetIds($this->s->gestorUser, 'departments'))->toBe([$ownDept->id])
        ->and($facetIds($this->s->gestorUser, 'municipalities'))->toBe([$ownMunicipality->id])
        ->and($facetIds($this->s->gestorUser, 'localities'))->toBe([]);

    expect($facetIds($this->s->subgestorUser, 'departments'))->toBe([$chainDept->id])
        ->and($facetIds($this->s->subgestorUser, 'municipalities'))->toBe([$chainMunicipality->id])
        ->and($facetIds($this->s->subgestorUser, 'localities'))->toBe([$chainLocality->id]);

    // Control: la pendiente ajena sí existe y su Gestor ve su geografía.
    $otherGestorUser = actorWithSeededRoles(['LOGÍSTICA'], $otherGestor->id);
    expect($facetIds($otherGestorUser, 'localities'))->toBe([$foreignLocality->id]);
});
