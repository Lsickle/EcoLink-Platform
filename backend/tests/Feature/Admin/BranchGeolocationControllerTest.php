<?php

use App\Models\Branch;
use App\Models\Municipality;
use App\Models\SecurityLog;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\FakeGeocoder;
use Illuminate\Support\Facades\Cache;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US1, FR-001 a FR-007, contracts "Ubicación de sedes", T046).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create(['name' => 'Bogotá D.C.']);
    $this->s->branchA->forceFill([
        'address' => 'Cl 80 # 70-15',
        'municipality_id' => $this->municipality->id,
        'department_id' => $this->municipality->department_id,
    ])->save();
    $this->branch = $this->s->branchA->fresh();
    $this->url = "/api/admin/branches/{$this->branch->id}/location";
});

function geoBogotaCenter(Municipality $municipality): void
{
    Cache::put(BranchGeolocationService::municipalityCacheKey($municipality->id), ['latitude' => 4.7110, 'longitude' => -74.0721], now()->addYear());
}

test('US1-1: GET devuelve la forma del contrato; sin ubicación no hay coordenadas', function () {
    $data = $this->actingAs($this->s->generatorAUser)->getJson($this->url)->assertOk()->json('data');

    expect($data)->toHaveKeys(['branch_id', 'address', 'municipality', 'department', 'location', 'is_previous_location', 'suggested', 'source', 'confirmed', 'municipality_center', 'location_version', 'can_confirm', 'can_suggest', 'blocked_reason', 'attribution'])
        ->and($data['location'])->toBe(['status' => 'NONE', 'latitude' => null, 'longitude' => null])
        ->and($data['can_confirm'])->toBeTrue()
        ->and($data['attribution'])->toContain('proveedor de prueba');
});

test('US1-1/US1-3: suggest pasa NONE a PENDING con el primer candidato; sin resultado deja el estado y candidates []', function () {
    app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.6912345, -74.0823456, 'Calle 80, Engativá'), new GeocodeCandidate(4.689, -74.079, 'Calle 80, Barrios Unidos')]);

    $data = $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => 0])->assertOk()->json('data');

    expect($data['candidates'])->toHaveCount(2)
        ->and($data['candidates'][0])->toBe(['latitude' => 4.6912345, 'longitude' => -74.0823456, 'label' => 'Calle 80, Engativá', 'precision' => null, 'approximate' => false])
        ->and($data['location'])->toBe(['status' => 'PENDING', 'latitude' => null, 'longitude' => null])
        ->and($data['suggested']['status'])->toBe('FOUND')
        ->and($data['location_version'])->toBe(1)
        // B4 (revisión de seguridad 2026-11-10): `from_cache` solo va a los logs.
        ->and($data)->not->toHaveKey('from_cache');

    expect($this->branch->fresh()->suggested_latitude)->toBe(4.6912345);

    $other = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Vereda La Balsa', 'municipality_id' => $this->municipality->id]);
    app(FakeGeocoder::class)->willReturn([]);

    $empty = $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$other->id}/location/suggest", ['expected_location_version' => 0])->assertOk()->json('data');
    expect($empty['candidates'])->toBe([])
        ->and($empty['suggested']['status'])->toBe('NOT_FOUND')
        ->and($empty['location']['status'])->toBe('NONE');
});

test('suggest: una CONFIRMED no cambia de estado; 409 por versión; 422 sin dirección; 503 con el buscador caído', function () {
    $this->s->confirmLocation($this->branch, 4.69, -74.08);
    $version = $this->branch->fresh()->location_version;

    $data = $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => $version])->assertOk()->json('data');
    expect($data['location']['status'])->toBe('CONFIRMED')
        ->and($this->branch->fresh()->latitude)->toBe(4.69);

    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => 0])
        ->assertStatus(409)->assertJsonPath('location_version', $version + 1);

    $noAddress = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'municipality_id' => null]);
    $this->actingAs($this->s->generatorAUser)->postJson("/api/admin/branches/{$noAddress->id}/location/suggest", ['expected_location_version' => 0])
        ->assertStatus(422)->assertJsonValidationErrors('address');

    // Otra dirección (la anterior ya está en caché, R1.3).
    $this->branch->forceFill(['address' => 'Cl 81 # 70-15'])->save();
    app(FakeGeocoder::class)->failWith('unavailable');
    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => $version + 1])
        ->assertStatus(503)->assertJsonPath('code', 'GEOCODER_UNAVAILABLE');
});

test('US1-2: confirm guarda MANUAL si se movió y SUGGESTED si coincide; registra quién, de qué organización y cuándo', function () {
    $this->s->withPendingLocation($this->branch, 4.6912345, -74.0823456);
    geoBogotaCenter($this->municipality);

    $data = $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", [
        'expected_location_version' => 1, 'latitude' => 4.6915, 'longitude' => -74.0819,
    ])->assertOk()->json('data');

    $branch = $this->branch->fresh();
    expect($data['location'])->toBe(['status' => 'CONFIRMED', 'latitude' => 4.6915, 'longitude' => -74.0819])
        ->and($data['source'])->toBe('MANUAL')
        ->and($data['confirmed']['by']['id'])->toBe($this->s->generatorAUser->id)
        ->and($data['confirmed']['by_owner'])->toBeTrue()
        ->and($branch->location_confirmed_by)->toBe($this->s->generatorAUser->id)
        ->and($branch->location_confirmed_by_organization_id)->toBe($this->s->generatorA->id)
        ->and($branch->location_confirmed_at)->not->toBeNull()
        ->and($branch->location_version)->toBe(2);

    $this->s->withPendingLocation($branch, 4.6912345, -74.0823456);
    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", [
        'expected_location_version' => 3, 'latitude' => 4.6912345, 'longitude' => -74.0823456,
    ])->assertOk()->assertJsonPath('data.source', 'SUGGESTED');
});

test('confirm: lista blanca (otros campos se ignoran), 422 por rango y log de actividad con el punto anterior y el nuevo', function () {
    geoBogotaCenter($this->municipality);

    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", ['expected_location_version' => 0, 'latitude' => 95, 'longitude' => -74])
        ->assertStatus(422)->assertJsonValidationErrors('latitude');

    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", [
        'expected_location_version' => 0, 'latitude' => 4.70, 'longitude' => -74.08,
        'name' => 'Hackeada', 'address' => 'Otra', 'organization_id' => $this->s->gestor->id, 'location_confirmed_by_organization_id' => $this->s->gestor->id,
    ])->assertOk();

    $branch = $this->branch->fresh();
    expect($branch->name)->toBe('Sede A')
        ->and($branch->address)->toBe('Cl 80 # 70-15')
        ->and($branch->organization_id)->toBe($this->s->generatorA->id)
        ->and($branch->location_confirmed_by_organization_id)->toBe($this->s->generatorA->id);

    $log = SecurityLog::query()->where('event_type', 'BRANCH_LOCATION_CONFIRMED')->sole();
    expect($log->metadata['branch_id'])->toBe($this->branch->id)
        ->and($log->metadata['new'])->toBe(['latitude' => 4.70, 'longitude' => -74.08])
        ->and($log->metadata)->toHaveKey('previous');

    $activity = $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id))->getJson("/api/admin/branches/{$this->branch->id}/activity")->assertOk()->json('data');
    expect(collect($activity)->pluck('event_type'))->toContain('BRANCH_LOCATION_CONFIRMED');
});

test('FR-007: fuera de Colombia, lejos del municipio y sin referencia advierten con 422 y se aceptan con acknowledge_warnings', function (float $latitude, float $longitude, bool $withCenter, string $code) {
    if ($withCenter) {
        geoBogotaCenter($this->municipality);
    } else {
        // Revisión 2026-11-10: sin caché, confirmar busca el centro; queda
        // UNVERIFIED solo si el buscador no responde.
        app(FakeGeocoder::class)->failWith('unavailable');
    }

    $response = $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", ['expected_location_version' => 0, 'latitude' => $latitude, 'longitude' => $longitude])
        ->assertStatus(422);

    expect(collect($response->json('location.warnings'))->pluck('code'))->toContain($code);
    expect($this->branch->fresh()->location_status)->toBe('NONE');

    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", ['expected_location_version' => 0, 'latitude' => $latitude, 'longitude' => $longitude, 'acknowledge_warnings' => true])
        ->assertOk()->assertJsonPath('data.location.status', 'CONFIRMED');
})->with([
    'fuera de Colombia (Lima)' => [-12.0464, -77.0428, true, 'OUTSIDE_COLOMBIA'],
    'Tunja para una sede de Bogotá' => [5.5353, -73.3678, true, 'FAR_FROM_MUNICIPALITY'],
    'sin referencia del municipio' => [4.70, -74.08, false, 'MUNICIPALITY_DISTANCE_UNVERIFIED'],
]);

// Revisión 2026-11-10: confirmar puede buscar el centro del municipio (P5)
// si no está en caché; con el buscador caído la advertencia queda UNVERIFIED
// y la confirmación sigue (SC-004). Con el centro en caché, ninguna consulta.
test('SC-004: confirmar funciona con el buscador caído; solo consulta la referencia del municipio y nunca la dirección', function () {
    $fake = app(FakeGeocoder::class)->failWith('unavailable');

    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", ['expected_location_version' => 0, 'latitude' => 4.70, 'longitude' => -74.08, 'acknowledge_warnings' => true])
        ->assertOk();

    expect($fake->queries)->toHaveCount(1)
        ->and($fake->queries[0]->address)->toBeNull();

    geoBogotaCenter($this->municipality);
    $before = count($fake->queries);
    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/confirm", ['expected_location_version' => 1, 'latitude' => 4.70, 'longitude' => -74.08])
        ->assertOk();

    expect(count($fake->queries))->toBe($before);
});

test('Ley 1581: la programadora no ve la persona que confirmó (ni la organización, M1); un tercero sin relación recibe 404', function () {
    $this->s->confirmLocation($this->branch, 4.69, -74.08);
    $this->branch->forceFill(['location_confirmed_by' => $this->s->generatorAUser->id])->save();

    $data = $this->actingAs($this->s->gestorUser)->getJson($this->url)->assertOk()->json('data');
    expect($data['confirmed'])->not->toHaveKey('by')
        ->and($data['confirmed'])->not->toHaveKey('organization')
        ->and($data['confirmed']['by_owner'])->toBeTrue();

    $this->actingAs($this->s->subgestorUser)->getJson($this->url)->assertNotFound();
    $this->actingAs($this->s->generatorBUser)->getJson($this->url)->assertNotFound();
    $this->actingAs($this->s->subgestorUser)->postJson("{$this->url}/confirm", ['expected_location_version' => 1, 'latitude' => 4.7, 'longitude' => -74.08])->assertNotFound();
});

test('P1: con la dirección cambiada, la ubicación anterior se muestra como no vigente solo a quien puede confirmar', function () {
    $this->s->confirmLocation($this->branch, 4.69, -74.08);
    $this->branch->forceFill(['location_status' => 'PENDING'])->save();

    $data = $this->actingAs($this->s->generatorAUser)->getJson($this->url)->assertOk()->json('data');
    expect($data['location'])->toBe(['status' => 'PENDING', 'latitude' => 4.69, 'longitude' => -74.08])
        ->and($data['is_previous_location'])->toBeTrue();

    $reader = actorWithSeededRoles(['LOGÍSTICA'], $this->s->generatorA->id);
    $readerData = $this->actingAs($reader)->getJson($this->url)->assertOk()->json('data');
    expect($readerData['location']['latitude'])->toBeNull()
        ->and($readerData['is_previous_location'])->toBeFalse()
        ->and($readerData['can_confirm'])->toBeFalse();
});

test('contracts: throttle geocoding-suggest de 10 por minuto por usuario', function () {
    foreach (range(1, 10) as $attempt) {
        $version = $this->branch->fresh()->location_version;
        $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => $version])->assertOk();
    }

    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => $this->branch->fresh()->location_version])->assertStatus(429);
});

test('M1 (revisión de seguridad 2026-11-10): confirmed.organization solo a la dueña, al staff o a la organización que confirmó', function () {
    // Confirmó una tercera organización (ni la dueña ni la programadora que consulta).
    $this->s->confirmLocation($this->branch, 4.69, -74.08, $this->s->subgestor->id);

    $scheduler = $this->actingAs($this->s->gestorUser)->getJson($this->url)->assertOk()->json('data.confirmed');
    expect($scheduler)->not->toHaveKey('organization')
        ->and($scheduler)->not->toHaveKey('by')
        ->and($scheduler['by_owner'])->toBeFalse()
        ->and(json_encode($scheduler))->not->toContain($this->s->subgestor->legal_name);

    $owner = $this->actingAs($this->s->generatorAUser)->getJson($this->url)->assertOk()->json('data.confirmed');
    expect($owner['organization'])->toBe(['id' => $this->s->subgestor->id, 'legal_name' => $this->s->subgestor->legal_name]);

    $staff = $this->actingAs($this->s->staffUser())->getJson($this->url)->assertOk()->json('data.confirmed');
    expect($staff['organization']['id'])->toBe($this->s->subgestor->id);

    // La misma organización que confirmó sí se ve a sí misma.
    $this->s->confirmLocation($this->branch->fresh(), 4.69, -74.08, $this->s->gestor->id);
    $self = $this->actingAs($this->s->gestorUser)->getJson($this->url)->assertOk()->json('data.confirmed');
    expect($self['organization'])->toBe(['id' => $this->s->gestor->id, 'legal_name' => $this->s->gestor->legal_name])
        ->and($self['by_owner'])->toBeFalse();
});

test('M3 (revisión de seguridad 2026-11-10): confirm tiene throttle branch-location-confirm por usuario', function () {
    geoBogotaCenter($this->municipality);
    config(['services.geo.confirm_per_minute' => 3]);
    $confirm = fn ($user) => $this->actingAs($user)->postJson("{$this->url}/confirm", [
        'expected_location_version' => $this->branch->fresh()->location_version, 'latitude' => 4.6915, 'longitude' => -74.0819,
    ]);

    foreach (range(1, 3) as $attempt) {
        $confirm($this->s->generatorAUser)->assertOk();
    }

    $confirm($this->s->generatorAUser)->assertStatus(429);
    $confirm(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id))->assertOk();
});

test('Revisión 2026-11-10: GET location tiene el mismo limitador por organización que el buscador (puede geocodificar el centro del municipio)', function () {
    config(['services.geo.geocoding_per_minute_per_org' => 3]);

    foreach (range(1, 3) as $attempt) {
        $this->actingAs($this->s->generatorAUser)->getJson($this->url)->assertOk();
    }

    // Otro usuario de la MISMA organización: el tope es por organización.
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id))->getJson($this->url)->assertStatus(429);
    // Otra organización autorizada sigue pudiendo.
    $this->actingAs($this->s->gestorUser)->getJson($this->url)->assertOk();
});

test('precisión: una sugerencia de solo municipio o ciudad queda FOUND pero aproximada, guarda precision y no confirma', function () {
    app(FakeGeocoder::class)->willReturn([
        new GeocodeCandidate(4.7110, -74.0721, 'Bogotá, Colombia', 0.8, GeocodeCandidate::PRECISION_MUNICIPALITY),
        new GeocodeCandidate(4.6100, -74.1900, 'Calle 59 Sur, Bosa', 0.3, GeocodeCandidate::PRECISION_STREET),
    ]);

    $data = $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => 0])->assertOk()->json('data');

    expect($data['candidates'][0])->toMatchArray(['precision' => 'MUNICIPALITY', 'approximate' => true])
        ->and($data['candidates'][1])->toMatchArray(['precision' => 'STREET', 'approximate' => false])
        ->and($data['suggested'])->toMatchArray(['status' => 'FOUND', 'precision' => 'MUNICIPALITY', 'approximate' => true])
        ->and($data['location'])->toBe(['status' => 'PENDING', 'latitude' => null, 'longitude' => null]);

    expect($this->branch->fresh()->location_suggestion_precision)->toBe('MUNICIPALITY');

    $read = $this->actingAs($this->s->generatorAUser)->getJson($this->url)->assertOk()->json('data');
    expect($read['suggested'])->toMatchArray(['precision' => 'MUNICIPALITY', 'approximate' => true]);
});

test('precisión: cambiar la dirección limpia la precisión de la sugerencia vieja', function () {
    app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.6912345, -74.0823456, 'Calle 80 # 70-15', 0.5, GeocodeCandidate::PRECISION_ADDRESS)]);
    $this->actingAs($this->s->generatorAUser)->postJson("{$this->url}/suggest", ['expected_location_version' => 0])->assertOk()
        ->assertJsonPath('data.suggested.precision', 'ADDRESS')
        ->assertJsonPath('data.suggested.approximate', false);

    app(BranchGeolocationService::class)->resetForAddressChange($this->branch->fresh());

    expect($this->branch->fresh()->location_suggestion_precision)->toBeNull();
});
