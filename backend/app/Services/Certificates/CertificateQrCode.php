<?php

namespace App\Services\Certificates;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * Spec 021 (research R8 y R12, FR-010, FR-023): QR de verificación pública
 * del certificado, impreso en el PDF.
 *
 * `chillerlan/php-qrcode` 6.0.1 (confirmada por el usuario el 2026-11-25):
 * salida PNG por GD (`QRGdImagePNG`), corrección M, escala 8 px por módulo y
 * zona de silencio de 4 módulos, en data-URI para el `<img>` de dompdf. No
 * se usa SVG: pasaría por php-svg-lib (CVE históricos de dompdf). Si GD no
 * estuviera en producción, el cambio es este envoltorio (R12, riesgo).
 */
class CertificateQrCode
{
    private const SCALE = 8;

    private const QUIET_ZONE = 4;

    /** `data:image/png;base64,…` con la URL de verificación. */
    public function dataUri(string $url): string
    {
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel' => EccLevel::M,
            'scale' => self::SCALE,
            'addQuietzone' => true,
            'quietzoneSize' => self::QUIET_ZONE,
            'outputBase64' => true,
        ]);

        return (new QRCode($options))->render($url);
    }
}
