<?php

use App\Models\ManifestUnload;
use App\Models\UnloadReception;
use App\Services\ManifestUnloadIssuer;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US2, T016, FR-005, FR-007, FR-010 a FR-014, research R4 a R6,
// contracts §2): la planta de un gestor que opera en EcoLink (OPERACIONES de
// la receptora, por su Solicitud de Descargue) ve sus recepciones y registra
// el peso recibido; se calcula la diferencia contra lo declarado, se copia la
// tolerancia y se genera el manifiesto MDE.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

/** Un grupo de 100 kg declarado completo en P1 (Gestor G, PLATFORM). */
function urwDeclared($test, float $kg = 100): UnloadReception
{
    $test->r->loadOnlyA($kg);
    $test->r->declare($test->m->unload)->assertOk();

    return $test->r->receptionFor($test->m->unload);
}

test('contracts §2: OPERACIONES de la receptora lista y ve sus recepciones declaradas, sin otras paradas del recorrido', function () {
    $reception = urwDeclared($this);

    $list = $this->r->listReceptions()->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.id'))->toBe($reception->id)
        ->and($list->json('data.0.status'))->toBe('DECLARED')
        ->and($list->json('data.0.route.route_code'))->toBe($this->m->route->route_code)
        ->and($list->json('data.0.route.vehicle_plate'))->toBe($this->s->vehicle->plate_number)
        ->and($list->json('data.0.groups.0.declared_unload_kg'))->toBe('100.000');

    $show = $this->r->show($reception)->assertOk()
        ->assertJsonPath('reception.id', $reception->id)
        ->assertJsonPath('reception.plant.id', $this->s->plant1->id)
        ->assertJsonPath('reception.groups.0.loaded_weight_kg', '100.000')
        ->assertJsonPath('reception.permissions.can_weigh', true)
        ->assertJsonMissingPath('reception.still_on_board')
        ->assertJsonMissingPath('reception.groups.0.items_without_weight');

    // FR-018: sin datos de otros puntos del recorrido ni de los Generadores.
    expect(json_encode($show->json()))->not->toContain($this->s->generatorA->legal_name)
        ->not->toContain($this->s->branchA->name)
        ->not->toContain('stops');

    $this->r->listReceptions(null, ['status' => 'WEIGHED'])->assertOk()->assertJsonCount(0, 'data');
});

test('contracts §2: una recepción OPEN no aparece para la planta (todavía no hay nada que pesar)', function () {
    $this->r->loadOnlyA(100);
    $this->r->openReception($this->m->unload)->assertOk();

    $this->r->listReceptions()->assertOk()->assertJsonCount(0, 'data');
    $this->r->show($this->r->receptionFor($this->m->unload))->assertNotFound();
});

test('FR-018, R9: otra organización, el Generador, el transportador sin unload_receptions.weigh y Logística no ven la vista de planta', function () {
    $reception = urwDeclared($this);
    $otherPlant = $this->r->plantUser(CollectionRouteScenario::organization('GESTOR'));

    $this->r->listReceptions($otherPlant)->assertOk()->assertJsonCount(0, 'data');
    $this->r->show($reception, $otherPlant)->assertForbidden();
    $this->r->show($reception, $this->s->generatorAUser)->assertForbidden();
    $this->r->show($reception, $this->s->driverUser)->assertForbidden();
    $this->r->listReceptions($this->s->driverUser)->assertForbidden();
});

test('FR-010, FR-012, R5: pesar registra recibido, diferencia y tolerancia copiada; recepción WEIGHED; MDE-{año}-000001 en GENERATED', function () {
    $this->r->setTolerance($this->s->gestor, '2.00');
    $reception = urwDeclared($this);
    $group = $reception->groups()->sole();

    $this->freezeSecond();
    $response = $this->r->weigh($reception, [$group->id => 98.5])->assertOk()
        ->assertJsonPath('reception.status', 'WEIGHED')
        ->assertJsonPath('reception.requires_conciliation', false)
        ->assertJsonPath('reception.groups.0.received_weight_kg', '98.500')
        ->assertJsonPath('reception.groups.0.discrepancy_kg', '-1.500')
        ->assertJsonPath('reception.groups.0.discrepancy_percentage', '-1.50')
        ->assertJsonPath('reception.groups.0.tolerance_percent', '2.00')
        ->assertJsonPath('reception.groups.0.requires_conciliation', false);

    $year = now()->setTimezone('America/Bogota')->format('Y');
    $reception->refresh();
    $manifest = ManifestUnload::query()->sole();

    expect($response->json('reception.manifest_unload.manifest_number'))->toBe("MDE-{$year}-000001")
        ->and($response->json('reception.manifest_unload.status.code'))->toBe('GENERATED')
        ->and($reception->weighed_by)->toBe($this->r->plantUser()->id)
        ->and($reception->weighed_at->toJSON())->toBe(now()->toJSON())
        ->and($reception->manifest_unload_id)->toBe($manifest->id)
        ->and($group->fresh()->tolerance_source_organization_id)->toBe($this->s->gestor->id)
        ->and($manifest->transport_route_stop_id)->toBe($this->m->unload->id)
        ->and($manifest->unload_request_id)->toBe($reception->unload_request_id)
        ->and($manifest->receiving_organization_id)->toBe($this->s->gestor->id)
        ->and($manifest->tenant_organization_id)->toBe($this->s->gestor->id)
        ->and($manifest->vehicle_id)->toBe($this->s->vehicle->id)
        ->and($manifest->transport_personnel_id)->toBe($this->s->driver->id)
        ->and($manifest->receiver_person_id)->toBeNull()
        ->and($manifest->content_hash)->toHaveLength(64)
        ->and($manifest->template_version)->toBe(ManifestUnloadIssuer::TEMPLATE_VERSION)
        ->and($manifest->received_total_weight_kg)->toBe('98.500')
        ->and($manifest->content_snapshot['manifest_number'])->toBe("MDE-{$year}-000001")
        ->and($manifest->content_snapshot['timezone'])->toBe('America/Bogota')
        ->and($manifest->content_snapshot['plant']['name'])->toBe($this->s->plant1->name)
        ->and($manifest->content_snapshot['vehicle']['plate_number'])->toBe($this->s->vehicle->plate_number)
        ->and($manifest->content_snapshot['arrived_at'])->not->toBeNull()
        ->and($manifest->content_snapshot['groups'][0])->toMatchArray([
            'loaded_weight_kg' => '100.000', 'declared_unload_kg' => '100.000', 'received_weight_kg' => '98.500',
            'discrepancy_kg' => '-1.500', 'discrepancy_percentage' => '-1.50', 'tolerance_percent' => '2.00',
            'requires_conciliation' => false, 'waste_count' => 1, 'generator_count' => 1,
        ]);

    // D9/D10: el documento no lleva Generadores ni sus sedes.
    expect(json_encode($manifest->content_snapshot))->not->toContain($this->s->generatorA->legal_name)
        ->not->toContain($this->s->branchA->name);
});

test('US2 (prueba independiente): al 2 %, 102 sobre 100 queda sin conciliación (igualdad dentro); 103 queda con ella y se acepta igual', function (float $received, bool $conciliation) {
    $this->r->setTolerance($this->s->gestor, '2.00');
    $reception = urwDeclared($this);
    $group = $reception->groups()->sole();

    $this->r->weigh($reception, [$group->id => $received])->assertOk()
        ->assertJsonPath('reception.status', 'WEIGHED')
        ->assertJsonPath('reception.requires_conciliation', $conciliation)
        ->assertJsonPath('reception.groups.0.requires_conciliation', $conciliation);

    expect(ManifestUnload::query()->count())->toBe(1)
        ->and(ManifestUnload::query()->sole()->received_as_expected)->toBe(! $conciliation);
})->with([
    '102 kg' => [102, false],
    '103 kg' => [103, true],
    '97 kg (en ambos sentidos)' => [97, true],
]);

test('FR-012: la tolerancia queda copiada; cambiarla después no altera el grupo ya evaluado', function () {
    $this->r->setTolerance($this->s->gestor, '2.00');
    $reception = urwDeclared($this);
    $this->r->weigh($reception, 1.02)->assertOk();

    $this->r->setTolerance($this->s->gestor, '0.50');

    expect($reception->groups()->sole()->tolerance_percent)->toBe('2.00')
        ->and($reception->groups()->sole()->requires_conciliation)->toBeFalse();
});

test('Edge: gestor sin tolerancia configurada usa 0 % (cualquier diferencia concilia)', function () {
    $reception = urwDeclared($this);

    $this->r->weigh($reception, 1.001)->assertOk()
        ->assertJsonPath('reception.groups.0.tolerance_percent', '0.00')
        ->assertJsonPath('reception.groups.0.requires_conciliation', true);
});

test('R6: la secuencia MDE es por organización receptora y año', function () {
    $first = urwDeclared($this);
    $this->r->weigh($first)->assertOk();
    $year = now()->setTimezone('America/Bogota')->format('Y');

    // Cadena: otro recorrido (del Subgestor) descarga en P1 del mismo Gestor G.
    $this->m->withChainFlow();
    $this->m->signBoth($this->m->collect($this->m->pickupC));
    ManifestLoadScenario::departAll($this, $this->s->subgestorUser, $this->m->pickupC);
    $this->r->declare($this->m->chainUnload, [], $this->s->subgestorUser)->assertOk();
    $second = $this->r->receptionFor($this->m->chainUnload);

    $this->r->weigh($second)->assertOk()
        ->assertJsonPath('reception.manifest_unload.manifest_number', "MDE-{$year}-000002");
});

test('FR-005: el transportador (tripulación, Logística) recibe 403 al pesar; otra organización también', function () {
    $reception = urwDeclared($this);

    $this->r->weigh($reception, 1.0, $this->s->driverUser)->assertForbidden();
    $this->r->weigh($reception, 1.0, $this->s->gestorUser)->assertForbidden();
    $this->r->weigh($reception, 1.0, $this->r->plantUser(CollectionRouteScenario::organization('GESTOR')))->assertForbidden();
    $this->r->weigh($reception, 1.0, $this->s->staffUser())->assertForbidden();

    expect($reception->fresh()->status)->toBe('DECLARED')
        ->and(ManifestUnload::query()->count())->toBe(0);
});

test('contracts §2: pesar exige DECLARED (422 RECEPTION_NOT_DECLARED), todos los grupos y la versión (409)', function () {
    $reception = urwDeclared($this);
    $group = $reception->groups()->sole();

    $this->r->weigh($reception, 1.0, null, 9)->assertStatus(409);
    $this->actingAs($this->r->plantUser())->postJson("/api/admin/unload-receptions/{$reception->id}/weigh", ['expected_version' => $reception->version, 'groups' => []])
        ->assertUnprocessable()->assertJsonValidationErrors('groups');
    $this->r->weigh($reception, [$group->id => -1])->assertUnprocessable()->assertJsonValidationErrors('groups.0.received_weight_kg');

    $this->r->weigh($reception)->assertOk();
    $this->r->weigh($reception->fresh())->assertUnprocessable()->assertJsonPath('code', 'RECEPTION_NOT_DECLARED');

    expect(ManifestUnload::query()->count())->toBe(1);
});

test('R4: en modo EXTERNAL no se pesa en planta (403)', function () {
    $this->r->loadOnlyA(100);
    $this->r->markAsReference($this->s->gestor);
    $this->r->declare($this->m->unload)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);

    expect($reception->mode)->toBe('EXTERNAL');
    $this->r->weigh($reception)->assertForbidden();
});
