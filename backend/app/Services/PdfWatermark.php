<?php

namespace App\Services;

use RuntimeException;

/**
 * Marca de agua en mosaico para los PDF de EcoLink (manifiestos y, a futuro,
 * certificados): el logo pequeño, girado 30°, repetido con filas intercaladas
 * sobre toda la hoja carta.
 *
 * La imagen sale ya aclarada sobre blanco y opaca (sin canal alfa): dompdf
 * procesa píxel a píxel los PNG con transparencia, y una hoja completa con alfa
 * haría cada PDF varios segundos más lento. Como va detrás del contenido de una
 * hoja blanca, el resultado se ve igual.
 *
 * Se genera con GD (~70 ms, ~21 KB) una vez por proceso y se reutiliza (el
 * worker de la cola atiende muchos PDF con la misma imagen). Va como data-URI:
 * el chroot endurecido de dompdf solo deja leer `resources/pdf` y no se abre.
 */
final class PdfWatermark
{
    /** Grados de giro del logo (antihorario: sube hacia la derecha). */
    public const ANGLE = 30;

    /** Intensidad del logo sobre el blanco (0 = invisible, 1 = logo pleno). */
    public const OPACITY = 0.08;

    /** Resolución de la imagen: hoja carta (8,5 × 11 in) a 100 ppp. */
    private const DPI = 100;

    /** Ancho de cada logo en la hoja, en milímetros. */
    private const LOGO_WIDTH_MM = 42;

    /** Separación entre logos (de centro a centro), en milímetros. */
    private const SPACING_X_MM = 64;

    private const SPACING_Y_MM = 40;

    private static ?string $dataUri = null;

    public static function logoPath(): string
    {
        return resource_path('pdf/ecolink-360-logo.png');
    }

    /** `data:image/png;base64,…` de la hoja en mosaico, generada una vez por proceso. */
    public static function dataUri(): string
    {
        return self::$dataUri ??= 'data:image/png;base64,'.base64_encode(self::render());
    }

    /** Bytes del PNG en mosaico. */
    public static function render(): string
    {
        $width = (int) round(8.5 * self::DPI);
        $height = (int) round(11 * self::DPI);
        $millimetre = self::DPI / 25.4;

        $source = imagecreatefrompng(self::logoPath());

        if ($source === false) {
            throw new RuntimeException('No se pudo leer el logo de la marca de agua.');
        }

        $logoWidth = (int) round(self::LOGO_WIDTH_MM * $millimetre);
        $logoHeight = (int) round(imagesy($source) * $logoWidth / imagesx($source));
        $logo = imagecreatetruecolor($logoWidth, $logoHeight);
        imagealphablending($logo, false);
        imagesavealpha($logo, true);
        imagefill($logo, 0, 0, imagecolorallocatealpha($logo, 0, 0, 0, 127));
        imagecopyresampled($logo, $source, 0, 0, 0, 0, $logoWidth, $logoHeight, imagesx($source), imagesy($source));

        $rotated = imagerotate($logo, self::ANGLE, imagecolorallocatealpha($logo, 0, 0, 0, 127));
        imagesavealpha($rotated, true);

        $canvas = imagecreatetruecolor($width, $height);
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);

        $stepX = self::SPACING_X_MM * $millimetre;
        $stepY = self::SPACING_Y_MM * $millimetre;
        $rotatedWidth = imagesx($rotated);
        $rotatedHeight = imagesy($rotated);

        // Filas intercaladas (cada fila impar corrida medio paso) y un margen
        // extra para que los logos cortados en los bordes también aparezcan.
        for ($row = -1; $row * $stepY < $height + $stepY; $row++) {
            $offset = ($row % 2 === 0) ? 0.0 : $stepX / 2;

            for ($column = -1; $column * $stepX < $width + $stepX; $column++) {
                $centerX = $column * $stepX + $offset;
                $centerY = $row * $stepY;
                imagecopy($canvas, $rotated, (int) round($centerX - $rotatedWidth / 2), (int) round($centerY - $rotatedHeight / 2), 0, 0, $rotatedWidth, $rotatedHeight);
            }
        }

        // Aclara todo hacia el blanco: resultado = logo · OPACITY + blanco · (1 − OPACITY).
        $white = imagecreatetruecolor($width, $height);
        imagefill($white, 0, 0, imagecolorallocate($white, 255, 255, 255));
        imagecopymerge($canvas, $white, 0, 0, 0, 0, $width, $height, (int) round((1 - self::OPACITY) * 100));

        // Paleta corta: la imagen pesa decenas de KB en vez de cientos.
        imagetruecolortopalette($canvas, false, 64);

        ob_start();
        imagepng($canvas, null, 9);

        return (string) ob_get_clean();
    }
}
