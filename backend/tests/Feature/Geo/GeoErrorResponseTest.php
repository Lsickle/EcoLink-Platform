<?php

use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoNotConfigured;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceBusy;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use Illuminate\Support\Facades\Route;

// Spec 012b (R8, contracts "Convenciones", T029): traducción de errores de
// servicios externos; nunca datos crudos del proveedor ni la clave.

test('R8: cada excepción geo se traduce a su código y estado', function (Closure $make, int $status, string $code, ?int $retryAfter) {
    Route::get('/api/test-geo-error', fn () => throw $make());

    $response = $this->getJson('/api/test-geo-error')->assertStatus($status)->assertJsonPath('code', $code);

    expect($response->json('message'))->toBeString()->not->toBeEmpty();

    if ($retryAfter !== null) {
        $response->assertJsonPath('retry_after', $retryAfter)->assertHeader('Retry-After', (string) $retryAfter);
    }
})->with([
    'rutas caídas' => [fn () => GeoServiceUnavailable::for(GeoException::SERVICE_ROUTING), 503, 'ROUTING_UNAVAILABLE', null],
    'buscador caído' => [fn () => GeoServiceUnavailable::for(GeoException::SERVICE_GEOCODER), 503, 'GEOCODER_UNAVAILABLE', null],
    'cuota de rutas' => [fn () => GeoQuotaExceeded::for(GeoException::SERVICE_ROUTING, 120), 503, 'ROUTING_QUOTA_EXCEEDED', 120],
    'cuota del buscador' => [fn () => GeoQuotaExceeded::for(GeoException::SERVICE_GEOCODER, 60), 503, 'GEOCODER_QUOTA_EXCEEDED', 60],
    'sin clave' => [fn () => GeoNotConfigured::routing(), 503, 'ROUTING_NOT_CONFIGURED', null],
    'buscador ocupado' => [fn () => GeoServiceBusy::geocoder(), 503, 'GEOCODER_BUSY', null],
    'punto sin vía' => [fn () => GeoRequestRejected::unroutable(2), 422, 'UNROUTABLE_POINT', null],
]);

test('R8: los mensajes van en español y sin datos del proveedor', function () {
    Route::get('/api/test-geo-error', fn () => throw GeoNotConfigured::routing());

    $this->getJson('/api/test-geo-error')
        ->assertJsonPath('message', 'El cálculo de km y Sugerir orden no están disponibles (servicio sin configurar).')
        ->assertJsonMissingPath('exception')
        ->assertJsonMissingPath('trace');
});
