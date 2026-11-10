<?php

use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use App\Services\Geo\NominatimGeocoder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// Spec 012b (R1.3, R3, FR-023, FR-025, T019): adaptador de Nominatim con
// `Http::fake()`; ninguna consulta real.

beforeEach(function () {
    Sleep::fake(syncWithCarbon: true);
    config(['services.nominatim.email' => 'ops@ecolink.test', 'services.nominatim.base_url' => 'https://nominatim.openstreetmap.org']);
});

test('R1.3/FR-025: GET /search solo con dirección, municipio, departamento y país, User-Agent propio y email', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([
        ['lat' => '4.6912345', 'lon' => '-74.0823456', 'display_name' => 'Calle 80, Engativá, Bogotá', 'importance' => 0.41],
        ['lat' => '4.6890000', 'lon' => '-74.0790000', 'display_name' => 'Calle 80, Barrios Unidos, Bogotá', 'importance' => 0.3],
    ])]);

    $candidates = app(NominatimGeocoder::class)->search(new GeocodeQuery('Cl 80 # 70-15', 'Bogotá D.C.', 'Bogotá D.C.'));

    expect($candidates)->toHaveCount(2)
        ->and($candidates[0]->latitude)->toBe(4.6912345)
        ->and($candidates[0]->longitude)->toBe(-74.0823456)
        ->and($candidates[0]->label)->toBe('Calle 80, Engativá, Bogotá');

    Http::assertSent(function (Request $request) {
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

        return str_starts_with($request->url(), 'https://nominatim.openstreetmap.org/search')
            && $query['q'] === 'Cl 80 # 70-15, Bogotá D.C., Bogotá D.C., Colombia'
            && $query['countrycodes'] === 'co'
            && $query['format'] === 'jsonv2'
            && $query['limit'] === '5'
            && $query['addressdetails'] === '0'
            && $query['email'] === 'ops@ecolink.test'
            && $request->header('User-Agent')[0] === 'EcoLink360/1.0 (+ops@ecolink.test)'
            && array_keys($query) === ['q', 'countrycodes', 'format', 'limit', 'addressdetails', 'email'];
    });
});

test('R1.3: una respuesta vacía es "sin resultado"', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([])]);

    expect(app(NominatimGeocoder::class)->search(new GeocodeQuery('Vereda La Balsa km 3', 'Chía', 'Cundinamarca')))->toBe([]);
});

test('R8: 429 es cuota agotada y abre el circuit breaker de 10 min', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([], 429)]);
    $geocoder = app(NominatimGeocoder::class);

    expect(fn () => $geocoder->search(new GeocodeQuery('Cl 80', 'Bogotá D.C.', 'Bogotá D.C.')))->toThrow(GeoQuotaExceeded::class);
    expect(fn () => $geocoder->search(new GeocodeQuery('Cl 81', 'Bogotá D.C.', 'Bogotá D.C.')))->toThrow(GeoServiceUnavailable::class);

    Http::assertSentCount(1);
});

test('R8: 5xx y fallo de conexión son servicio no disponible', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response('boom', 500)]);
    expect(fn () => app(NominatimGeocoder::class)->search(new GeocodeQuery('Cl 80', 'Bogotá D.C.', 'Bogotá D.C.')))->toThrow(GeoServiceUnavailable::class);
});

test('R8: timeout o conexión fallida es servicio no disponible', function () {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::failedConnection()]);
    expect(fn () => app(NominatimGeocoder::class)->search(new GeocodeQuery('Cl 80', 'Bogotá D.C.', 'Bogotá D.C.')))->toThrow(GeoServiceUnavailable::class);
});

// Precisión del resultado (hallazgo web 2026-11-10): Nominatim suele devolver
// solo el centro del municipio o de la ciudad para direcciones colombianas.
dataset('nominatim_precision', [
    'casa con número (place/house)' => [['category' => 'place', 'type' => 'house', 'addresstype' => 'place', 'place_rank' => 30], 'ADDRESS', false],
    'edificio' => [['category' => 'building', 'type' => 'yes', 'addresstype' => 'building', 'place_rank' => 30], 'ADDRESS', false],
    'calle (highway)' => [['category' => 'highway', 'type' => 'residential', 'addresstype' => 'road', 'place_rank' => 26], 'STREET', false],
    'barrio' => [['category' => 'place', 'type' => 'neighbourhood', 'addresstype' => 'neighbourhood', 'place_rank' => 20], 'NEIGHBOURHOOD', false],
    'localidad de Bogotá (límite administrativo)' => [['category' => 'boundary', 'type' => 'administrative', 'addresstype' => 'suburb', 'place_rank' => 18], 'NEIGHBOURHOOD', false],
    'municipio (Chía)' => [['category' => 'boundary', 'type' => 'administrative', 'addresstype' => 'town', 'place_rank' => 16], 'MUNICIPALITY', true],
    'ciudad (Bogotá)' => [['category' => 'place', 'type' => 'city', 'addresstype' => 'city', 'place_rank' => 16], 'MUNICIPALITY', true],
    'departamento' => [['category' => 'boundary', 'type' => 'administrative', 'addresstype' => 'state', 'place_rank' => 8], 'MUNICIPALITY', true],
    'formato json clásico con class' => [['class' => 'highway', 'type' => 'primary'], 'STREET', false],
    'solo place_rank' => [['place_rank' => 30], 'ADDRESS', false],
    'sin datos de tipo: aproximada' => [[], 'MUNICIPALITY', true],
]);

test('precisión: clasifica addresstype/type/class de Nominatim y marca aproximado municipio o ciudad', function (array $fields, string $precision, bool $approximate) {
    Http::fake(['nominatim.openstreetmap.org/*' => Http::response([
        ['lat' => '4.6', 'lon' => '-74.1', 'display_name' => 'Resultado', ...$fields],
    ])]);

    $candidate = app(NominatimGeocoder::class)->search(new GeocodeQuery('Cl 59 Sur # 80-12', 'Bogotá D.C.', 'Bogotá D.C.'))[0];

    expect($candidate->precision)->toBe($precision)
        ->and($candidate->isApproximate())->toBe($approximate)
        ->and($candidate->toArray())->toMatchArray(['precision' => $precision]);
})->with('nominatim_precision');
