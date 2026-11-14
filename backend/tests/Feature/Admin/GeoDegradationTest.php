<?php

use App\Models\Municipality;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Services\Geo\FakeGeocoder;
use App\Services\Geo\FakeRoutingService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 012b (FR-022, SC-004, research R8, T087): con los servicios externos
// caídos, sin cuota o sin clave, el ciclo completo de un recorrido funciona.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

/** Crear -> guardar -> confirmar -> En ruta -> Recogido / No recogido -> Descargado -> Finalizar. */
function geoFullCycle($test): TransportRoute
{
    $s = $test->s;

    $route = $s->createRoute($test, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->pickupPayload($s->requestB),
        $s->unloadPayload($s->plant1),
    ]));
    [$a, $b, $unload] = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->get()->all();

    $test->actingAs($s->gestorUser)->putJson("/api/admin/collection-routes/{$route->id}", $s->routePayload([
        $s->pickupPayload($s->requestB, ['transport_schedule_id' => $b->transport_schedule_id]),
        $s->pickupPayload($s->requestA, ['transport_schedule_id' => $a->transport_schedule_id]),
        $s->unloadPayload($s->plant1, ['id' => $unload->id]),
    ], ['expected_version' => $route->fresh()->version]))->assertOk();

    $act = function (string $path, array $body = []) use ($test, $s, $route) {
        // Spec 014 (FR-006, T023): las acciones del punto exigen la llegada.
        ManifestLoadScenario::arriveBeforeOutcome($test, $route, $path, $s->gestorUser);

        return $test->actingAs($s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/{$path}", ['expected_version' => $route->fresh()->version, ...$body]);
    };

    $act('confirm')->assertOk();
    $act('start')->assertOk();
    $items = TransportScheduleItem::query()->where('transport_schedule_id', $a->transport_schedule_id)->get()
        ->map(fn ($item) => ['transport_schedule_item_id' => $item->id, 'actual_quantity' => (float) $item->scheduled_quantity])->all();
    $act("stops/{$a->id}/collect", ['items' => $items])->assertOk();
    $act("stops/{$b->id}/not-collected", ['reason' => 'Cerrado'])->assertOk();
    // Spec 013 (RN-193): el descargue exige el manifiesto firmado.
    ManifestLoadScenario::signCollected($test, $a, $s->gestorUser);
// Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($test, $unload, $s->gestorUser);
    // Spec 014 (FR-010): la salida del último punto finaliza.
    ManifestLoadScenario::departAll($test, $s->gestorUser, $a, $b, $unload)->assertJsonPath('collection_route.status.code', 'FIN');

    return $route->fresh();
}

test('SC-004: con el servicio de rutas caído (unavailable) el ciclo completo funciona y el cálculo queda UNAVAILABLE', function () {
    app(FakeRoutingService::class)->failWith('unavailable');

    $route = geoFullCycle($this);

    expect($route->km_calc_status)->toBe('UNAVAILABLE');
});

test('SC-004: con la cuota agotada el ciclo funciona y el breaker responde enseguida sin llamar', function () {
    app(FakeRoutingService::class)->failWith('quota');

    $route = geoFullCycle($this);

    expect($route->km_calc_status)->toBe('QUOTA_EXCEEDED')
        ->and(count(app(FakeRoutingService::class)->calls))->toBe(1);
});

test('SC-004: sin ORS_API_KEY el ciclo funciona y el cálculo queda NOT_CONFIGURED', function () {
    config(['services.geo.routing' => 'ors', 'services.geo.optimizer' => 'ors', 'services.ors.api_key' => null]);

    $route = geoFullCycle($this);

    expect($route->km_calc_status)->toBe('NOT_CONFIGURED');
});

test('SC-004: con timeout real del adaptador de ORS (Http::fake) el ciclo funciona', function () {
    config(['services.geo.routing' => 'ors', 'services.ors.api_key' => 'clave']);
    Http::fake(['*' => Http::failedConnection()]);

    $route = geoFullCycle($this);

    expect($route->km_calc_status)->toBe('UNAVAILABLE');
});

test('R8: sugerir ubicación degrada con 503 GEOCODER_* y confirmar sigue funcionando', function () {
    Sleep::fake(syncWithCarbon: true);
    $branch = $this->s->branchA;
    $branch->forceFill(['address' => 'Cl 80', 'municipality_id' => Municipality::factory()->create()->id])->save();
    app(FakeGeocoder::class)->failWith('timeout');

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$branch->id}/location/suggest", ['expected_location_version' => $branch->fresh()->location_version])
        ->assertStatus(503)->assertJsonPath('code', 'GEOCODER_UNAVAILABLE');

    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$branch->id}/location/confirm", [
        'expected_location_version' => $branch->fresh()->location_version, 'latitude' => 4.74, 'longitude' => -74.08, 'acknowledge_warnings' => true,
    ])->assertOk();
});
