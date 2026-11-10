<?php

use App\Services\Geo\Exceptions\GeoServiceBusy;
use App\Services\Geo\GeocoderThrottle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

// Spec 012b (R3, T021): 1 consulta por segundo para TODA la aplicación, con
// candado en cache (sugerencia individual, lote y municipio).

test('R3: dos consultas seguidas quedan separadas por al menos min_interval_ms', function () {
    Sleep::fake(syncWithCarbon: true);
    config(['services.nominatim.min_interval_ms' => 1100]);
    $throttle = app(GeocoderThrottle::class);
    $times = [];

    $throttle->run(function () use (&$times) {
        $times[] = Carbon::now()->getTimestampMs();
    });
    $throttle->run(function () use (&$times) {
        $times[] = Carbon::now()->getTimestampMs();
    });

    expect($times[1] - $times[0])->toBeGreaterThanOrEqual(1100);
    Sleep::assertSleptTimes(1);
});

test('R3: con el candado ocupado más de 3 s responde GEOCODER_BUSY', function () {
    Sleep::fake(syncWithCarbon: true);
    $held = Cache::lock(GeocoderThrottle::LOCK_KEY, 10);
    $held->get();

    expect(fn () => app(GeocoderThrottle::class)->run(fn () => 'no se ejecuta'))->toThrow(GeoServiceBusy::class);

    $held->release();
});
