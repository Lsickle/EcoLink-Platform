<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\SubgestorGestorRelationship;
use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US4 (FR-016, FR-017, SC-004, research R3, T042): el Gestor de la
// cadena ve en SOLO LECTURA lo suyo del recorrido del Subgestor. Aislamiento
// entre organizaciones: revisión de seguridad obligatoria.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);

    // Otro Gestor G2 en cadena con el mismo Subgestor, con su planta.
    $this->gestor2 = CollectionRouteScenario::organization('GESTOR');
    $this->plantG2 = Branch::factory()->create(['organization_id' => $this->gestor2->id, 'name' => 'Planta de G2']);
    SubgestorGestorRelationship::factory()->create(['subgestor_organization_id' => $this->s->subgestor->id, 'gestor_organization_id' => $this->gestor2->id]);
    $this->requestG2 = $this->s->approvedRequest($this->s->generatorC, $this->s->branchC, WasteServiceRequest::FLOW_CHAIN, [['KG', 70]]);
    $this->requestG2->forceFill(['gestor_organization_id' => $this->gestor2->id])->save();
    // MEDIO 3: en la cadena solo es planta del Gestor la sede del tratamiento evaluado.
    $treatmentG2 = BranchTreatment::factory()->create(['organization_id' => $this->gestor2->id, 'branch_id' => $this->plantG2->id]);
    WasteTreatmentApproval::query()->whereIn('id', $this->requestG2->items()->pluck('waste_treatment_approval_id'))->update(['organization_id' => $this->gestor2->id, 'branch_treatment_id' => $treatmentG2->id]);

    $this->gestorReader = actorWithSeededRoles(['LOGÍSTICA'], $this->s->gestor->id);
    $this->gestor2Reader = actorWithSeededRoles(['LOGÍSTICA'], $this->gestor2->id);

    $this->route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestCDelegated, ['leg_km' => 3]),
        $this->s->pickupPayload($this->s->requestC, ['leg_km' => 4]),
        $this->s->pickupPayload($this->requestG2->fresh()),
        // FR-004: cada una baja en el primer descargue posterior compatible --
        // G2 en su planta, C en la del Gestor y la delegada en la del Subgestor.
        $this->s->unloadPayload($this->plantG2),
        $this->s->unloadPayload($this->s->plant1, ['planned_arrival_at' => now()->addDay()->setTime(16, 0)->toIso8601ZuluString()]),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]));
});

test('FR-017/R3: el Gestor no ve el recorrido en Borrador', function () {
    $this->actingAs($this->gestorReader)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertForbidden();
    expect($this->actingAs($this->gestorReader)->getJson('/api/admin/collection-routes')->json('data'))->toBe([]);
});

test('FR-016/SC-004: confirmado, el Gestor ve en solo lectura SOLO sus recolecciones de cadena y sus descargues, renumerados', function () {
    $this->s->confirmRoute($this, $this->s->subgestorUser, $this->route);

    $view = $this->actingAs($this->gestorReader)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk()->json('collection_route');

    expect($view['read_only'])->toBeTrue()
        ->and($view['status']['code'])->toBe('CONF')
        ->and($view['vehicle'])->toBe(['id' => $this->s->subgestorVehicle->id, 'plate_number' => $this->s->subgestorVehicle->plate_number, 'vehicle_type_id' => $this->s->subgestorVehicle->vehicle_type_id])
        ->and(array_keys($view['driver']['person']))->toBe(['full_name', 'document_type', 'document_number'])
        ->and($view)->not->toHaveKeys(['version', 'total_km', 'km_is_partial', 'warnings', 'pickup_count', 'unload_count', 'start_branch', 'max_load_kg', 'return_leg_km'])
        ->and(array_column($view['stops'], 'stop_sequence'))->toBe([1, 2])
        ->and(array_column($view['stops'], 'stop_type'))->toBe(['PICKUP', 'UNLOAD'])
        ->and($view['stops'][0]['service_request']['id'])->toBe($this->s->requestC->id)
        ->and($view['stops'][1]['unload_branch']['id'])->toBe($this->s->plant1->id)
        ->and($view['stops'][1]['unload_request']['request_number'])->not->toBeNull();

    foreach ($view['stops'] as $stop) {
        expect($stop)->not->toHaveKeys(['load_after', 'leg_km', 'cumulative_km', 'id', 'unload_stop_id', 'transport_schedule_id']);
    }

    $json = json_encode($view);
    expect($json)->not->toContain($this->s->requestCDelegated->request_code)
        ->not->toContain($this->requestG2->request_code)
        ->not->toContain('Acopio Subgestor')
        ->not->toContain('Planta de G2');

    $list = $this->actingAs($this->gestorReader)->getJson('/api/admin/collection-routes')->assertOk()->json('data');
    expect($list)->toHaveCount(1)
        ->and($list[0]['read_only'])->toBeTrue()
        ->and(array_column($list[0]['stops'], 'stop_sequence'))->toBe([1, 2]);
});

test('SC-004: otro Gestor de la misma cadena ve solo lo suyo', function () {
    $this->s->confirmRoute($this, $this->s->subgestorUser, $this->route);

    $view = $this->actingAs($this->gestor2Reader)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertOk()->json('collection_route');

    expect(array_column($view['stops'], 'stop_type'))->toBe(['PICKUP', 'UNLOAD'])
        ->and($view['stops'][0]['service_request']['id'])->toBe($this->requestG2->id)
        ->and($view['stops'][1]['unload_branch']['id'])->toBe($this->plantG2->id)
        ->and(json_encode($view))->not->toContain($this->s->requestC->request_code)
        ->not->toContain('Planta Mosquera');
});

test('FR-017: un recorrido solo con delegadas no lo ve el Gestor de referencia (403 y fuera de la lista)', function () {
    $delegated = $this->s->approvedRequest($this->s->generatorC, $this->s->branchC, WasteServiceRequest::FLOW_DELEGATED, [['KG', 10]]);
    $onlyDelegated = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($delegated),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ], ['departure_at' => now()->addDay()->setTime(18, 0)->toIso8601ZuluString()]));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $onlyDelegated);

    $this->actingAs($this->gestorReader)->getJson("/api/admin/collection-routes/{$onlyDelegated->id}")->assertForbidden();
    expect(collect($this->actingAs($this->gestorReader)->getJson('/api/admin/collection-routes')->json('data'))->pluck('id'))->not->toContain($onlyDelegated->id);
});

test('el Gestor de la cadena no tiene ninguna acción sobre el recorrido (403)', function () {
    $route = $this->s->confirmRoute($this, $this->s->subgestorUser, $this->route);
    $stopId = $route->stops()->first()->id;
    $body = ['expected_version' => $route->version];

    $this->actingAs($this->gestorReader)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->subgestorRoutePayload(), ...$body])->assertForbidden();
    $this->actingAs($this->gestorReader)->postJson("/api/admin/collection-routes/{$route->id}/cancel", [...$body, 'reason' => 'No quiero'])->assertForbidden();
    $this->actingAs($this->gestorReader)->postJson("/api/admin/collection-routes/{$route->id}/start", $body)->assertForbidden();
    $this->actingAs($this->gestorReader)->postJson("/api/admin/collection-routes/{$route->id}/finish", $body)->assertForbidden();
    $this->actingAs($this->gestorReader)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stopId}/not-collected", [...$body, 'reason' => 'x x x'])->assertForbidden();
    // Spec 014 (FR-002): tampoco marca llegada ni salida.
    $this->actingAs($this->gestorReader)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stopId}/arrive", $body)->assertForbidden();
    $this->actingAs($this->gestorReader)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stopId}/depart", $body)->assertForbidden();
});

test('un Generador no ve el recorrido (403) ni lo lista', function () {
    $this->s->confirmRoute($this, $this->s->subgestorUser, $this->route);

    $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/collection-routes/{$this->route->id}")->assertForbidden();
    expect($this->actingAs($this->s->generatorCUser)->getJson('/api/admin/collection-routes')->json('data'))->toBe([]);
});
