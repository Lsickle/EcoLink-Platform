<?php

use App\Services\Certificates\CertificateQrCode;
use chillerlan\QRCode\QRCode;

// Spec 021 (T002, research R12, FR-023): QR de verificación del certificado,
// `chillerlan/php-qrcode` 6.0.1, PNG por GD, corrección M, escala 8, en
// data-URI para el `<img>` del PDF.

test('spec 021 FR-023: dataUri devuelve un PNG en data-URI decodificable', function () {
    $uri = (new CertificateQrCode)->dataUri('https://app.ecolink.test/verificar/'.str_repeat('A', 43));

    expect($uri)->toStartWith('data:image/png;base64,');

    $bytes = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);

    expect($bytes)->not->toBeFalse()
        ->and(substr($bytes, 0, 8))->toBe("\x89PNG\r\n\x1a\n");

    $image = imagecreatefromstring($bytes);

    expect($image)->not->toBeFalse()
        ->and(imagesx($image))->toBe(imagesy($image))
        // Escala 8: cada módulo ocupa 8 px.
        ->and(imagesx($image) % 8)->toBe(0);
});

test('spec 021 FR-023: el QR se lee de vuelta con la URL exacta', function () {
    // URL fija y no aleatoria: el lector de chillerlan (port de ZXing) falla en
    // ~0,5 % de los símbolos válidos. Se verificó el 2026-11-25 con jsQR 1.4.0
    // que esos mismos PNG se leen bien, así que el fallo es del lector, no del QR.
    $url = 'https://app.ecolink.test/verificar/ab3D-e_9fGhIjKlMnOpQrStUvWxYz0123456789AbCdEf';
    $uri = (new CertificateQrCode)->dataUri($url);
    $bytes = base64_decode(substr($uri, strlen('data:image/png;base64,')), true);

    expect((string) (new QRCode)->readFromBlob($bytes))->toBe($url);
});

test('spec 021 FR-023: la misma URL produce el mismo QR y una distinta, otro', function () {
    $qr = new CertificateQrCode;

    expect($qr->dataUri('https://app.ecolink.test/verificar/uno'))
        ->toBe($qr->dataUri('https://app.ecolink.test/verificar/uno'))
        ->not->toBe($qr->dataUri('https://app.ecolink.test/verificar/dos'));
});
