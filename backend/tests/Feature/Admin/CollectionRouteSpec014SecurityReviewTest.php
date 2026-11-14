<?php

use App\Models\Branch;
use App\Models\GestorCarrierAuthorization;
use App\Models\ManifestStatus;
use App\Models\SecurityLog;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\Vehicle;
use App\Models\WasteServiceRequestItem;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AdditionalWaste;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (T049): hallazgos técnicos de la revisión de seguridad (T048,
// research "Revisión de seguridad"): H2, H7 y H8. H3 está en
// TransportPersonnelUserLinkTest.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Recorrido En ruta de un transportador de Modalidad 3 autorizado por el
 * Gestor del escenario (mismo armado que BAJO 6 de la 012).
 *
 * @return array{0: TransportRoute, 1: TransportRouteStop, 2: TransportRouteStop, 3: GestorCarrierAuthorization, 4: \App\Models\User}
 */
function s14srCarrierRoute($test): array
{
    $s = $test->s;
    $carrier = CollectionRouteScenario::organization('TRANSPORTER');
    $vehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $driver = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    // Spec 014 (T066, aclaración 30): la ficha necesita su cuenta activa para confirmar.
    CollectionRouteScenario::crewAccount($driver);
    $base = Branch::factory()->create(['organization_id' => $carrier->id]);
    $actor = actorWithSeededRoles(['LOGÍSTICA'], $carrier->id);
    $authorization = GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $s->gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $route = $s->createRoute($test, $actor, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($base),
    ], ['vehicle_id' => $vehicle->id, 'transport_personnel_id' => $driver->id, 'assistant_personnel_id' => null, 'start_branch_id' => $base->id]));
    $route = $s->confirmRoute($test, $actor, $route);
    $s->depart($test, $actor, $route)->assertOk();
    [$pickup, $unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();

    return [$route->fresh(), $pickup->fresh(), $unload->fresh(), $authorization, $actor];
}

// --- H2: Modalidad 3 revocada y residuo adicional ----------------------------

test('H2 (T049): con la Modalidad 3 revocada en plena ruta, GET y POST de additional-wastes responden 422 CARRIER_NOT_AUTHORIZED sin crear ítems', function () {
    $this->s = CollectionRouteScenario::make($this);
    [, $pickup, $unload, $authorization, $actor] = s14srCarrierRoute($this);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);

    // Control: autorizado, el residuo es elegible.
    expect(collect(AdditionalWaste::eligible($this, $actor, $pickup)->assertOk()->json('eligible'))->pluck('waste_treatment_approval_id')->all())
        ->toContain($approval->id);

    $authorization->forceFill(['is_active' => false])->save();
    $itemsBefore = WasteServiceRequestItem::query()->count();
    $scheduleItemsBefore = TransportScheduleItem::query()->count();

    AdditionalWaste::eligible($this, $actor, $pickup)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CARRIER_NOT_AUTHORIZED')
        ->assertJsonMissingPath('eligible');

    AdditionalWaste::add($this, $actor, $pickup, $approval->id, $unload->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CARRIER_NOT_AUTHORIZED')
        ->assertJsonValidationErrors('stop');

    expect(WasteServiceRequestItem::query()->count())->toBe($itemsBefore)
        ->and(TransportScheduleItem::query()->count())->toBe($scheduleItemsBefore)
        ->and(WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $approval->id)->exists())->toBeFalse();
});

test('H2 (T049): con la Modalidad 3 revocada, retirar un residuo adicional también responde 422 CARRIER_NOT_AUTHORIZED y no lo toca', function () {
    $this->s = CollectionRouteScenario::make($this);
    [, $pickup, $unload, $authorization, $actor] = s14srCarrierRoute($this);
    $approval = AdditionalWaste::approval($this->s, $this->s->generatorA);
    AdditionalWaste::add($this, $actor, $pickup, $approval->id, $unload->id)->assertCreated();
    $added = WasteServiceRequestItem::query()->where('waste_treatment_approval_id', $approval->id)->sole();

    $authorization->forceFill(['is_active' => false])->save();

    AdditionalWaste::withdraw($this, $actor, $pickup->fresh(), $added->id)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CARRIER_NOT_AUTHORIZED');

    expect($added->fresh()->withdrawn_at)->toBeNull()
        ->and(TransportScheduleItem::query()->where('waste_service_request_item_id', $added->id)->sole()->is_active)->toBeTrue();
});

// --- H7: manifiesto sin estado -----------------------------------------------

test('H7 (T049): la salida con un manifiesto cuyo estado no se encuentra responde 422 MANIFEST_NOT_SIGNED, no 500', function () {
    $m = ManifestLoadScenario::make($this);
    $this->s = $m->s;
    $manifest = $m->collect($m->pickupA);
    ManifestStatus::query()->whereKey($manifest->manifest_status_id)->delete();

    $m->depart($m->pickupA)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'MANIFEST_NOT_SIGNED')
        ->assertJsonPath('manifest_load.id', $manifest->id)
        ->assertJsonPath('manifest_load.status', null);
});

// --- H8: evento de finalización ----------------------------------------------

test('H8 (T049): la salida del último punto que finaliza el recorrido registra COLLECTION_ROUTE_FINISHED; las demás salidas no', function () {
    $m = ManifestLoadScenario::make($this);
    $this->s = $m->s;
    $actor = $this->s->gestorUser;

    $manifestA = $m->collect($m->pickupA, actor: $actor);
    $m->signBoth($manifestA);
    $manifestB = $m->collect($m->pickupB, actor: $actor);
    $m->signBoth($manifestB);
    ManifestLoadScenario::departAll($this, $actor, $m->pickupA, $m->pickupB);

    expect(SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_FINISHED')->exists())->toBeFalse();

    ManifestLoadScenario::ensureArrived($this, $m->unload, $actor);
// Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $m->unload, $actor);
    ManifestLoadScenario::departAll($this, $actor, $m->unload->fresh());

    $route = $m->route->fresh();
    expect($route->statusCode())->toBe('FIN');

    $event = SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_FINISHED')->sole();
    expect($event->user_id)->toBe($actor->id)
        ->and($event->result)->toBe('SUCCESS')
        ->and($event->metadata['transport_route_id'])->toBe($route->id)
        ->and($event->metadata['organization_id'])->toBe($route->organization_id)
        ->and($event->metadata['stop_id'])->toBe($m->unload->id);
});
