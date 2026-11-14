<?php

use App\Models\BusinessRole;
use App\Models\OrganizationBusinessRole;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\ManifestLoadScenario;

// Spec 015 (aclaración 16, hallazgo N4) sobre el residuo adicional de la spec
// 014 (US5, FR-031): si el descargue elegido es la planta de OTRO gestor
// (`CollectionRouteEditor::isPlantOfOtherGestor()`), 422
// PLANT_NOT_TREATMENT_BRANCH; en los demás casos sigue la advertencia. El GET
// de elegibles marca por residuo los descargues válidos (`unload_stop_ids`).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
});

/** La organización también trata residuos (rol GESTOR activo). */
function awpogMakeGestor($organization): void
{
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', 'GESTOR')->value('id'),
        'assigned_at' => now(), 'is_active' => true, 'operates_in_platform' => true,
    ]);
}

/**
 * Recorrido En ruta del Subgestor: recolección de la solicitud en cadena con
 * descargue en su planta propia (advertencia al guardar). Después el
 * Subgestor pasa a tratar residuos: su planta es la de otro gestor.
 *
 * @return array{0: TransportRoute, 1: TransportRouteStop, 2: TransportRouteStop}
 */
function awpogChainRouteToSubgestorPlant($test): array
{
    $s = $test->s;
    $route = $s->confirmRoute($test, $s->subgestorUser, $s->createRoute($test, $s->subgestorUser, $s->subgestorRoutePayload([
        $s->pickupPayload($s->requestC),
        $s->unloadPayload($s->subgestorPlant),
    ])));
    $s->depart($test, $s->subgestorUser, $route)->assertOk();
    [$pickup, $unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();
    awpogMakeGestor($s->subgestor);

    return [$route->fresh(), $pickup, $unload];
}

test('aclaración 16: residuo adicional en la planta de otro gestor -> 422 PLANT_NOT_TREATMENT_BRANCH, sin escribir nada', function () {
    [, $pickup, $unload] = awpogChainRouteToSubgestorPlant($this);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorC, WasteServiceRequest::FLOW_CHAIN);

    AdditionalWaste::add($this, $this->s->subgestorUser, $pickup, $approval->id, $unload->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'PLANT_NOT_TREATMENT_BRANCH')
        ->assertJsonValidationErrors('unload_stop_id');

    expect(WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $approval->id)->exists())->toBeFalse();
});

test('aclaración 16: el GET de elegibles no ofrece para ese residuo el descargue de otro gestor (unload_stop_ids vacío)', function () {
    [, $pickup, $unload] = awpogChainRouteToSubgestorPlant($this);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorC, WasteServiceRequest::FLOW_CHAIN);

    $entry = collect(AdditionalWaste::eligible($this, $this->s->subgestorUser, $pickup)->assertOk()->json('eligible'))
        ->firstWhere('waste_treatment_approval_id', $approval->id);

    expect($entry['unload_stop_ids'])->toBe([]);
});

test('aclaración 16: la delegada con la planta del Subgestor sigue permitida aunque el Subgestor trate residuos', function () {
    awpogMakeGestor($this->s->subgestor);
    $this->m->withDelegatedFlow();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorC, WasteServiceRequest::FLOW_DELEGATED);

    $entry = collect(AdditionalWaste::eligible($this, $this->s->subgestorUser, $this->m->pickupC)->assertOk()->json('eligible'))
        ->firstWhere('waste_treatment_approval_id', $approval->id);
    expect($entry['unload_stop_ids'])->toBe([$this->m->chainUnload->id]);

    AdditionalWaste::add($this, $this->s->subgestorUser, $this->m->pickupC, $approval->id, $this->m->chainUnload->id)->assertCreated();
});

test('aclaración 16: si el Subgestor no trata residuos, su planta sigue siendo solo advertencia', function () {
    $route = $this->s->confirmRoute($this, $this->s->subgestorUser, $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->subgestorPlant),
    ])));
    $this->s->depart($this, $this->s->subgestorUser, $route)->assertOk();
    [$pickup, $unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorC, WasteServiceRequest::FLOW_CHAIN);

    $entry = collect(AdditionalWaste::eligible($this, $this->s->subgestorUser, $pickup)->assertOk()->json('eligible'))
        ->firstWhere('waste_treatment_approval_id', $approval->id);
    expect($entry['unload_stop_ids'])->toBe([$unload->id]);

    $response = AdditionalWaste::add($this, $this->s->subgestorUser, $pickup, $approval->id, $unload->id)->assertCreated();
    expect(collect($response->json('warnings'))->pluck('code')->all())->toContain('PLANT_NOT_TREATMENT_BRANCH');
});

test('contracts §3: en el directo, unload_stop_ids trae el descargue del punto', function () {
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    $entry = collect(AdditionalWaste::eligible($this, $this->s->gestorUser, $this->m->pickupA)->assertOk()->json('eligible'))
        ->firstWhere('waste_treatment_approval_id', $approval->id);

    expect($entry['unload_stop_ids'])->toBe([$this->m->unload->id]);
});
