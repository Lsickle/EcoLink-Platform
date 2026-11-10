<?php

use App\Services\Geo\CachedGeocoder;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\FakeGeocoder;
use App\Services\Geo\NominatimGeocoder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

// Spec 012b (R1.3, T021): caché obligatoria por consulta normalizada.

test('R1.3: la normalización unifica tildes, mayúsculas, espacios y "#", "No.", "N°"', function () {
    $a = new GeocodeQuery('Calle  80 No. 70-15', 'Bogotá D.C.', 'Bogotá');
    $b = new GeocodeQuery('calle 80 # 70-15', 'BOGOTA D.C.', 'bogota');
    $c = new GeocodeQuery('Calle 80 N° 70-15', 'Bogota D.C.', 'Bogotá');

    expect($a->normalized())->toBe($b->normalized())
        ->and($c->normalized())->toBe($b->normalized());
});

test('R1.3: una dirección repetida no llama al proveedor (from_cache), 90 días con resultado y 7 sin él', function () {
    $fake = app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.69, -74.08, 'Calle 80')]);
    $geocoder = app(Geocoder::class);
    expect($geocoder)->toBeInstanceOf(CachedGeocoder::class);

    $geocoder->search(new GeocodeQuery('Cl 80 # 70-15', 'Bogotá D.C.', 'Bogotá D.C.'));
    expect($geocoder->lastResultFromCache())->toBeFalse();

    $again = $geocoder->search(new GeocodeQuery('cl 80 No. 70-15', 'Bogota D.C.', 'Bogota D.C.'));

    expect($geocoder->lastResultFromCache())->toBeTrue()
        ->and($again[0]->label)->toBe('Calle 80')
        ->and($fake->queries)->toHaveCount(1);

    $this->travel(89)->days();
    $geocoder->search(new GeocodeQuery('Cl 80 # 70-15', 'Bogotá D.C.', 'Bogotá D.C.'));
    expect($geocoder->lastResultFromCache())->toBeTrue();

    $fake->willReturn([]);
    $geocoder->search(new GeocodeQuery('Vereda La Balsa', 'Chía', 'Cundinamarca'));
    $this->travel(8)->days();
    $geocoder->search(new GeocodeQuery('Vereda La Balsa', 'Chía', 'Cundinamarca'));
    expect($geocoder->lastResultFromCache())->toBeFalse();
});

test('R8: con el circuit breaker del buscador abierto responde sin llamar', function () {
    Sleep::fake(syncWithCarbon: true);
    config(['services.geo.geocoder' => 'nominatim']);
    Http::fake(['*' => Http::response([], 503)]);
    $geocoder = app(Geocoder::class);

    expect(fn () => $geocoder->search(new GeocodeQuery('Cl 80', 'Bogotá D.C.', 'Bogotá D.C.')))->toThrow(Exception::class);
    expect(Cache::has('geo:nominatim:unavailable'))->toBeTrue();
    expect(fn () => $geocoder->search(new GeocodeQuery('Cl 99', 'Bogotá D.C.', 'Bogotá D.C.')))->toThrow(Exception::class);

    Http::assertSentCount(1);
    expect(app(Geocoder::class)->inner())->toBeInstanceOf(NominatimGeocoder::class);
});

test('precisión: la caché la conserva y una entrada anterior sin precision se vuelve a consultar', function () {
    $fake = app(FakeGeocoder::class)->willReturn([new GeocodeCandidate(4.86, -74.05, 'Chía', null, GeocodeCandidate::PRECISION_MUNICIPALITY)]);
    $geocoder = app(Geocoder::class);
    $query = new GeocodeQuery('Cl 12 # 4-30', 'Chía', 'Cundinamarca');

    $geocoder->search($query);
    $again = $geocoder->search($query);
    expect($geocoder->lastResultFromCache())->toBeTrue()
        ->and($again[0]->precision)->toBe('MUNICIPALITY')
        ->and($again[0]->isApproximate())->toBeTrue()
        ->and($fake->queries)->toHaveCount(1);

    $legacy = new GeocodeQuery('Cl 80 # 70-15', 'Bogotá D.C.', 'Bogotá D.C.');
    Cache::put('geo:fake:'.hash('sha256', $legacy->normalized()), [['latitude' => 4.71, 'longitude' => -74.07, 'label' => 'Bogotá', 'importance' => null]], now()->addDays(90));

    $geocoder->search($legacy);
    expect($geocoder->lastResultFromCache())->toBeFalse()
        ->and($fake->queries)->toHaveCount(2);
});
