<?php

use App\Models\BranchTreatment;
use App\Models\BranchWasteExclusion;
use App\Models\TransportRouteStop;
use App\Models\WasteServiceRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US5, T039, FR-028, FR-029, contracts §3, research R10): qué
// residuos del Generador puede agregar Logística en el punto y en qué
// descargue del recorrido.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
});

/** @return list<int> */
function aweEligibleIds($response): array
{
    return collect($response->json('eligible'))->pluck('waste_treatment_approval_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
}

test('FR-029: solo trae las evaluaciones elegibles del Generador, la contraparte y la sede del punto', function () {
    $eligible = AdditionalWaste::approval($this->s, $this->s->generatorA);
    // Otro Generador del mismo recorrido.
    $otherGenerator = AdditionalWaste::approval($this->s, $this->s->generatorB);
    // Otro Gestor (no es la contraparte del servicio).
    $otherGestor = CollectionRouteScenario::organization('GESTOR');
    $foreign = AdditionalWaste::approval($this->s, $this->s->generatorA, overrides: ['organization_id' => $otherGestor->id]);
    // Evaluación sin técnica aprobada.
    $notTechnical = AdditionalWaste::approval($this->s, $this->s->generatorA, overrides: ['technical_status' => 'PENDING']);

    $response = AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->pickupA)->assertOk();

    expect(aweEligibleIds($response))->toBe([$eligible->id])
        ->and(aweEligibleIds($response))->not->toContain($otherGenerator->id, $foreign->id, $notTechnical->id);

    $entry = collect($response->json('eligible'))->sole();
    expect($entry['waste'])->toBe(['id' => $eligible->waste->id, 'name' => $eligible->waste->name, 'code' => $eligible->waste->code])
        ->and($entry['treatment'])->toBe(['name' => $eligible->branchTreatment->treatment->name])
        ->and($entry['treatment_plant'])->toBe(['id' => $this->s->plant1->id, 'name' => 'Planta Mosquera'])
        ->and($entry['plant_in_route'])->toBeTrue();

    expect($response->json('unload_stops'))->toBe([[
        'id' => $this->m->unload->id,
        'stop_sequence' => $this->m->unload->stop_sequence,
        'branch' => ['id' => $this->s->plant1->id, 'name' => 'Planta Mosquera'],
    ]]);
});

test('FR-029: excluye lo ya activo en la programación del punto, lo excluido de la sede y las evaluaciones vencidas', function () {
    Carbon::setTestNow('2026-11-12 03:00:00 UTC'); // 11 de noviembre en Bogotá
    $kept = AdditionalWaste::approval($this->s, $this->s->generatorA, overrides: ['valid_until' => '2026-11-11']);
    $expired = AdditionalWaste::approval($this->s, $this->s->generatorA, overrides: ['valid_until' => '2026-11-10']);
    $excluded = AdditionalWaste::approval($this->s, $this->s->generatorA);
    BranchWasteExclusion::factory()->create(['branch_id' => $this->s->branchA->id, 'waste_id' => $excluded->waste_id]);
    $alreadyInStop = $this->s->requestA->items()->sole()->waste_treatment_approval_id;

    $ids = aweEligibleIds(AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->pickupA)->assertOk());

    expect($ids)->toBe([$kept->id])
        ->and($ids)->not->toContain($expired->id, $excluded->id, $alreadyInStop);

    Carbon::setTestNow();
});

test('contracts §3: plant_in_route es false si la planta del tratamiento no es un descargue del recorrido', function () {
    $plant2Treatment = BranchTreatment::factory()->create(['organization_id' => $this->s->gestor->id, 'branch_id' => $this->s->plant2->id]);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA, treatment: $plant2Treatment);

    $entry = collect(AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->pickupA)->assertOk()->json('eligible'))
        ->firstWhere('waste_treatment_approval_id', $approval->id);

    expect($entry['plant_in_route'])->toBeFalse()
        ->and($entry['treatment_plant'])->toBe(['id' => $this->s->plant2->id, 'name' => 'Planta Funza']);
});

test('D9/D10: treatment_plant es null en la cadena y en la delegada', function (string $flow) {
    $flow === WasteServiceRequest::FLOW_CHAIN ? $this->m->withChainFlow() : $this->m->withDelegatedFlow();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorC, $flow);

    $response = AdditionalWaste::eligible($this, $this->s->subgestorUser, $this->m->pickupC)->assertOk();
    $eligible = collect($response->json('eligible'));

    expect($eligible->pluck('waste_treatment_approval_id'))->toContain($approval->id)
        ->and($eligible->pluck('treatment_plant')->filter()->all())->toBe([])
        // La planta del descargue del recorrido sí va (es del recorrido del Subgestor).
        ->and(json_encode($response->json('eligible')))->not->toContain('Planta Mosquera');
})->with([WasteServiceRequest::FLOW_CHAIN, WasteServiceRequest::FLOW_DELEGATED]);

test('FR-031 (cadena): unload_stops se limita a las plantas de unloadScope', function () {
    // Recorrido del Subgestor: C (cadena) -> P1 del Gestor -> planta propia.
    $route = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ]));
    $route = $this->s->confirmRoute($this, $this->s->subgestorUser, $route);
    $this->s->depart($this, $this->s->subgestorUser, $route)->assertOk();
    [$pickup, $plant1Stop, $ownStop] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();
    // Sin descargue asignado y con un descargue fuera de lo permitido en la
    // cadena (P2 del Gestor no trata los residuos de la solicitud).
    $pickup->forceFill(['unload_stop_id' => null])->save();
    $ownStop->forceFill(['unload_branch_id' => $this->s->plant2->id])->save();
    AdditionalWaste::approval($this->s, $this->s->generatorC, WasteServiceRequest::FLOW_CHAIN);

    $stops = AdditionalWaste::eligible($this, $this->s->subgestorUser, $pickup)->assertOk()->json('unload_stops');

    expect(collect($stops)->pluck('id')->all())->toBe([$plant1Stop->id]);
});

test('Logística solo: Conductor/Auxiliar -> 403; recorrido no En ruta -> 422 ROUTE_NOT_EXECUTING; parada con manifiesto -> 422 MANIFEST_EXISTS', function () {
    $conductor = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    $this->s->driver->forceFill(['user_id' => $conductor->id])->save();

    AdditionalWaste::eligible($this, $conductor, $this->m->pickupA)->assertForbidden();
    // Otra organización.
    AdditionalWaste::eligible($this, $this->s->subgestorUser, $this->m->pickupA)->assertForbidden();

    $confirmed = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->approvedRequest($this->s->generatorA, $this->s->branchA, 'DIRECT', [['KG', 10]])),
        $this->s->unloadPayload($this->s->plant1),
    ])));
    $confirmedPickup = TransportRouteStop::query()->where('transport_route_id', $confirmed->id)->orderBy('stop_sequence')->firstOrFail();
    AdditionalWaste::eligible($this, $this->s->gestorUser, $confirmedPickup)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_NOT_EXECUTING');

    $this->m->collect($this->m->pickupA);
    AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->pickupA)->assertUnprocessable()->assertJsonPath('code', 'MANIFEST_EXISTS');
    // Un descargue no es un punto de recolección.
    AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->unload)->assertUnprocessable()->assertJsonPath('code', 'STOP_NOT_PENDING');
});

test('una parada de otro recorrido -> 404', function () {
    $this->m->withChainFlow();

    $this->actingAs($this->s->gestorUser)->getJson(AdditionalWaste::uri($this->m->route, $this->m->pickupC))->assertNotFound();
});

test('sin contraparte en la solicitud (fila vieja) no hay elegibles', function () {
    AdditionalWaste::approval($this->s, $this->s->generatorA);
    WasteServiceRequest::query()->whereKey($this->s->requestA->id)->update(['counterparty_organization_id' => null]);

    expect(AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->pickupA)->assertOk()->json('eligible'))->toBe([]);
});
