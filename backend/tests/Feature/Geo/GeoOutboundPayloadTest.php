<?php

use App\Models\Municipality;
use App\Models\Person;
use App\Models\WasteServiceRequestItem;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Polyline5;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Sleep;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (FR-025, research R7, T085/T090): con los adaptadores REALES y
// `Http::fake()`, ninguna petición saliente lleva nombres de sedes, razón
// social, NIT, personas ni residuos. Solo direcciones o coordenadas.

beforeEach(function () {
    Notification::fake();
    Sleep::fake(syncWithCarbon: true);
    config([
        'services.geo.geocoder' => 'nominatim', 'services.geo.routing' => 'ors', 'services.geo.optimizer' => 'ors',
        'services.ors.api_key' => 'clave-de-prueba', 'services.nominatim.email' => 'ops@ecolink.test',
    ]);

    Http::fake([
        'nominatim.openstreetmap.org/*' => Http::response([['lat' => '4.69', 'lon' => '-74.08', 'display_name' => 'Calle 80, Bogotá', 'importance' => 0.4]]),
        'api.heigit.org/openrouteservice/v2/directions/*' => function (Request $request) {
            $points = array_map(fn (array $pair) => new GeoPoint($pair[1], $pair[0]), $request->data()['coordinates']);

            return Http::response(['routes' => [[
                'segments' => array_map(fn () => ['distance' => 1500, 'duration' => 300], range(1, count($points) - 1)),
                'geometry' => Polyline5::encode($points),
                'way_points' => range(0, count($points) - 1),
            ]]]);
        },
        'api.heigit.org/vroom/v0/optimization' => Http::response(['code' => 0, 'unassigned' => [], 'routes' => [['distance' => 1000, 'duration' => 100, 'steps' => [
            ['type' => 'start'], ['type' => 'pickup', 'id' => 1], ['type' => 'pickup', 'id' => 2], ['type' => 'delivery', 'id' => 1], ['type' => 'delivery', 'id' => 2], ['type' => 'end'],
        ]]]]),
    ]);

    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

test('FR-025: sugerir sede, buscar en el alta, centro del municipio, km y optimización no envían nombres', function () {
    $s = $this->s;
    $municipality = Municipality::factory()->create(['name' => 'Bogotá D.C.']);
    $s->branchB->forceFill(['address' => 'Cl 80 # 70-15', 'municipality_id' => $municipality->id])->save();
    $s->withoutLocation($s->branchB);

    $this->actingAs($s->generatorBUser)->getJson("/api/admin/branches/{$s->branchB->id}/location")->assertOk();
    $this->actingAs($s->generatorBUser)->postJson("/api/admin/branches/{$s->branchB->id}/location/suggest", ['expected_location_version' => $s->branchB->fresh()->location_version])->assertOk();
    $this->actingAs($s->generatorBUser)->postJson('/api/admin/geocoding/search', ['address' => 'Cra 7 # 72-41', 'municipality_id' => $municipality->id, 'name' => $s->branchB->name])->assertOk();
    $s->confirmLocation($s->branchB, 4.7069, -74.1146);

    $route = $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->pickupPayload($s->requestB),
        $s->unloadPayload($s->plant1),
    ]));
    $this->actingAs($s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/suggest-order", ['expected_version' => $route->fresh()->version])->assertOk();

    $recorded = collect(Http::recorded());
    expect($recorded->filter(fn ($pair) => str_contains($pair[0]->url(), 'nominatim'))->count())->toBeGreaterThanOrEqual(2)
        ->and($recorded->filter(fn ($pair) => str_contains($pair[0]->url(), 'directions'))->count())->toBeGreaterThanOrEqual(1)
        ->and($recorded->filter(fn ($pair) => str_contains($pair[0]->url(), 'optimization'))->count())->toBe(1);

    $forbidden = collect([
        $s->branchA->name, $s->branchB->name, $s->plant1->name, $s->base->name,
        $s->generatorA->legal_name, $s->generatorB->legal_name, $s->gestor->legal_name,
        $s->generatorA->tax_id, $s->generatorB->tax_id,
        ...Person::query()->pluck('full_name')->all(),
        ...WasteServiceRequestItem::query()->with('waste')->get()->pluck('waste.name')->all(),
    ])->filter(fn ($value) => is_string($value) && mb_strlen($value) >= 4)->unique();

    foreach ($recorded as [$request]) {
        $payload = urldecode($request->url()).' '.$request->body();

        foreach ($forbidden as $value) {
            expect(mb_stripos($payload, $value))->toBeFalse("La petición a {$request->url()} contiene '{$value}'");
        }
    }

    $optimization = $recorded->first(fn ($pair) => str_contains($pair[0]->url(), 'optimization'))[0]->data();
    expect(collect($optimization['shipments'])->pluck('id')->all())->toBe([1, 2])
        ->and(json_encode($optimization))->not->toContain('description');
});
