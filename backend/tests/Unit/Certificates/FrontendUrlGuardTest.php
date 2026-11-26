<?php

use App\Providers\AppServiceProvider;

// Spec 021 (T042 H3; research R9): el QR del certificado apunta a
// `app.frontend_url`. En producción debe ser https y no local, o la app no
// arranca (mismo criterio que `assertManifestDiskIsSafe`).

test('spec 021 T042 H3: en producción FRONTEND_URL inseguro o local impide arrancar', function (?string $url) {
    config(['app.frontend_url' => $url]);

    expect(fn () => AppServiceProvider::assertFrontendUrlIsSafe(true))->toThrow(RuntimeException::class, 'FRONTEND_URL');

    // Fuera de producción no se exige.
    AppServiceProvider::assertFrontendUrlIsSafe(false);
})->with([
    'vacía' => '',
    'nula' => null,
    'http' => 'http://app.ecolink.co',
    'localhost' => 'https://localhost:3000',
    'subdominio localhost' => 'https://app.localhost',
    '127.0.0.1' => 'https://127.0.0.1',
    '127.x' => 'https://127.4.5.6:8443',
    'ipv6 local' => 'https://[::1]',
    '0.0.0.0' => 'https://0.0.0.0',
    'sin host' => 'https://',
]);

test('spec 021 T042 H3: en producción una URL https pública pasa', function () {
    config(['app.frontend_url' => 'https://app.ecolink.co']);

    AppServiceProvider::assertFrontendUrlIsSafe(true);

    expect(true)->toBeTrue();
});
