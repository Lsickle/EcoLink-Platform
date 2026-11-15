<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\GestorCarrierAuthorization;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\TransportPersonnel;
use App\Models\TransportRouteStop;
use App\Models\Vehicle;
use Tests\Support\CollectionRouteScenario;

// Spec 015 (T029, aclaración 16, hallazgo N4): al planificar no se asignan a
// la planta de OTRO gestor residuos cuyo tratamiento aprobado es de un gestor
// distinto (la advertencia PLANT_NOT_TREATMENT_BRANCH pasa a 422). Salvo la
// delegada con la planta del Subgestor. Una sede distinta del MISMO gestor, o
// la sede de una organización que no trata residuos (transportador,
// Subgestor), sigue siendo solo advertencia.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

/** Organización de la tripulación propia (vehículo, conductor, base y Logística). */
function crpogCarrier(Organization $organization): array
{
    return [
        'actor' => actorWithSeededRoles(['LOGÍSTICA'], $organization->id),
        'overrides' => [
            'vehicle_id' => Vehicle::factory()->create(['organization_id' => $organization->id])->id,
            'transport_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $organization->id])->id,
            'assistant_personnel_id' => null,
            'start_branch_id' => Branch::factory()->create(['organization_id' => $organization->id])->id,
        ],
    ];
}

/** La organización también trata residuos (rol GESTOR activo). */
function crpogMakeGestor(Organization $organization): void
{
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', 'GESTOR')->value('id'),
        'assigned_at' => now(), 'is_active' => true, 'operates_in_platform' => true,
    ]);
}

test('aclaración 16: otro gestor, transportador autorizado del Gestor, no descarga en su propia planta residuos tratados por el Gestor (422)', function () {
    $other = CollectionRouteScenario::organization('GESTOR');
    $plant = Branch::factory()->create(['organization_id' => $other->id, 'name' => 'Planta de otro gestor']);
    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $other->id, 'is_active' => true]);
    ['actor' => $actor, 'overrides' => $overrides] = crpogCarrier($other);

    $this->actingAs($actor)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($plant),
    ], $overrides))->assertUnprocessable()
        ->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH')
        ->assertJsonValidationErrors('stops.1.unload_branch_id');
});

test('aclaración 16: un transportador (no trata residuos) autorizado del Gestor sigue descargando en su sede, con advertencia', function () {
    $carrier = CollectionRouteScenario::organization('TRANSPORTER');
    $yard = Branch::factory()->create(['organization_id' => $carrier->id]);
    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);
    ['actor' => $actor, 'overrides' => $overrides] = crpogCarrier($carrier);

    $response = $this->actingAs($actor)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($yard),
    ], $overrides))->assertCreated();

    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->toContain('PLANT_NOT_TREATMENT_BRANCH');
});

test('aclaración 16: si el Subgestor también es gestor, la cadena no descarga en su planta (422), pero la delegada sí', function () {
    crpogMakeGestor($this->s->subgestor);

    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]))->assertUnprocessable()->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH');

    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestCDelegated),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]))->assertCreated();
});

test('aclaración 16: la asignación salta la planta de otro gestor y toma la siguiente que sí corresponde', function () {
    crpogMakeGestor($this->s->subgestor);

    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->pickupPayload($this->s->requestCDelegated),
        $this->s->unloadPayload($this->s->subgestorPlant),
        $this->s->unloadPayload($this->s->plant1),
    ]));

    $stops = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get();
    expect($stops[0]->unload_stop_id)->toBe($stops[3]->id)
        ->and($stops[1]->unload_stop_id)->toBe($stops[2]->id);

    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);
});

test('aclaración 16: al confirmar se vuelve a validar (la planta pasó a ser de otro gestor después de guardar)', function () {
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]));
    crpogMakeGestor($this->s->subgestor);

    $this->actingAs($this->s->subgestorUser)->postJson("/api/admin/collection-routes/{$route->id}/confirm", ['expected_version' => $route->fresh()->version])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('stops.0.unload_stop_id');
});

test('aclaración 16: una sede distinta del mismo gestor sigue siendo solo advertencia', function () {
    $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant2),
    ]))->assertCreated();

    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->toContain('PLANT_NOT_TREATMENT_BRANCH');
});

/**
 * Revisión de código spec 015 (hallazgo 1, aclaración 16): agrega a la
 * solicitud un residuo cuyo tratamiento aprobado es de `$gestor` en `$plant`
 * (recolección mixta: residuos de dos gestores).
 */
function crpogAddItemTreatedBy(Tests\Support\CollectionRouteScenario $s, App\Models\WasteServiceRequest $serviceRequest, Organization $gestor, Branch $plant): void
{
    $treatment = App\Models\BranchTreatment::factory()->create(['organization_id' => $gestor->id, 'branch_id' => $plant->id]);
    $approval = App\Models\WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => App\Models\Waste::factory()->create(['organization_id' => $serviceRequest->organization_id, 'status' => App\Models\Waste::STATUS_APPROVED])->id,
        'branch_treatment_id' => $treatment->id,
    ]);

    App\Models\WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'item_sequence' => $serviceRequest->items()->count() + 1,
        'waste_id' => $approval->waste_id,
        'waste_treatment_approval_id' => $approval->id,
        'estimated_quantity' => 10,
        'measurement_unit_id' => $s->units['KG'],
        'item_status_id' => App\Models\ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id'),
    ]);
}

test('revisión spec 015 (hallazgo 1, aclaración 16): recolección mixta A+B -- la planta de A y la de B son válidas (advertencia para los residuos del otro), la de un tercer gestor C -> 422', function () {
    // A = el Gestor del escenario; B y C, otros gestores que también son transportadores autorizados de A.
    $gestorB = CollectionRouteScenario::organization('GESTOR');
    $plantB = Branch::factory()->create(['organization_id' => $gestorB->id, 'name' => 'Planta de B']);
    $gestorC = CollectionRouteScenario::organization('GESTOR');
    $plantC = Branch::factory()->create(['organization_id' => $gestorC->id, 'name' => 'Planta de C']);
    foreach ([$gestorB, $gestorC] as $carrier) {
        GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $this->s->gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);
    }
    // Una recolección mixta por intento (un residuo no va en dos recorridos).
    $mixed = fn () => tap($this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 50]]), fn ($request) => crpogAddItemTreatedBy($this->s, $request, $gestorB, $plantB))->fresh();

    // Planta de A (programa A).
    $response = $this->actingAs($this->s->gestorUser)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($mixed()),
        $this->s->unloadPayload($this->s->plant1),
    ]))->assertCreated();
    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->toContain('PLANT_NOT_TREATMENT_BRANCH');

    // Planta de B (programa B, transportador autorizado de A).
    ['actor' => $actorB, 'overrides' => $overridesB] = crpogCarrier($gestorB);
    $response = $this->actingAs($actorB)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($mixed()),
        $this->s->unloadPayload($plantB),
    ], $overridesB))->assertCreated();
    expect(collect($response->json('collection_route.warnings'))->pluck('code'))->toContain('PLANT_NOT_TREATMENT_BRANCH');

    // Planta de C (no trata ninguno de los residuos) -> 422.
    ['actor' => $actorC, 'overrides' => $overridesC] = crpogCarrier($gestorC);
    $this->actingAs($actorC)->postJson('/api/admin/collection-routes', $this->s->routePayload([
        $this->s->pickupPayload($mixed()),
        $this->s->unloadPayload($plantC),
    ], $overridesC))->assertUnprocessable()
        ->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH')
        ->assertJsonValidationErrors('stops.1.unload_branch_id');
});

test('revisión spec 015 (hallazgo 1): recolección mixta -- se confirma con la planta de uno de sus gestores y unload-branches la ofrece', function () {
    $gestorB = CollectionRouteScenario::organization('GESTOR');
    $plantB = Branch::factory()->create(['organization_id' => $gestorB->id]);
    crpogAddItemTreatedBy($this->s, $this->s->requestA, $gestorB, $plantB);

    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA->fresh()),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->s->confirmRoute($this, $this->s->gestorUser, $route);

    $ids = collect($this->actingAs($this->s->gestorUser)
        ->getJson('/api/admin/collection-routes/unload-branches?'.http_build_query(['service_request_ids' => [$this->s->requestA->id]]))
        ->assertOk()->json('data'))->pluck('id');
    expect($ids)->toContain($this->s->plant1->id);
});
