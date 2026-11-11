<?php

namespace App\Services;

use GdImage;
use Illuminate\Validation\ValidationException;

/**
 * Spec 013 (research R3.2, FR-007): valida y recodifica la imagen de una
 * firma. Nunca se acepta SVG ni HTML.
 *
 *   - llega como `data:image/png;base64,...`, de hasta 400.000 caracteres;
 *   - decodificada, hasta 256 KB, con la firma `\x89PNG` y tipo PNG real;
 *   - entre 300×100 y 3000×1200 px;
 *   - con trazo: los píxeles con tinta (alfa GD < 100 y no blancos) suman al
 *     menos el 0,2 % del área y 150 px, en un recuadro de al menos 40×15 px;
 *   - se recodifica con GD en un lienzo nuevo: se descartan chunks y
 *     metadatos y se neutralizan archivos políglotas. Los bytes guardados y
 *     los del PDF son los recodificados.
 */
final class SignatureImageValidator
{
    public const MAX_DATA_URI_LENGTH = 400000;

    public const MAX_BYTES = 262144;

    private const PREFIX = 'data:image/png;base64,';

    private const PNG_SIGNATURE = "\x89PNG\r\n\x1a\n";

    private const MIN_WIDTH = 300;

    private const MIN_HEIGHT = 100;

    private const MAX_WIDTH = 3000;

    private const MAX_HEIGHT = 1200;

    private const MIN_INK_PIXELS = 150;

    private const MIN_INK_RATIO = 0.002;

    private const MIN_BOX_WIDTH = 40;

    private const MIN_BOX_HEIGHT = 15;

    /**
     * @return array{bytes: string, sha256: string, width: int, height: int}
     *
     * @throws ValidationException
     */
    public static function validate(string $dataUri): array
    {
        if (strlen($dataUri) > self::MAX_DATA_URI_LENGTH) {
            self::fail('La imagen de la firma es demasiado grande.');
        }

        if (! str_starts_with($dataUri, self::PREFIX)) {
            self::fail('La firma debe ser una imagen PNG.');
        }

        $bytes = base64_decode(substr($dataUri, strlen(self::PREFIX)), true);

        if ($bytes === false || ! str_starts_with($bytes, self::PNG_SIGNATURE)) {
            self::fail('La firma debe ser una imagen PNG.');
        }

        if (strlen($bytes) > self::MAX_BYTES) {
            self::fail('La imagen de la firma es demasiado grande.');
        }

        $info = @getimagesizefromstring($bytes);

        if ($info === false || $info[2] !== IMAGETYPE_PNG) {
            self::fail('La firma debe ser una imagen PNG.');
        }

        [$width, $height] = $info;

        if ($width < self::MIN_WIDTH || $height < self::MIN_HEIGHT || $width > self::MAX_WIDTH || $height > self::MAX_HEIGHT) {
            self::fail('Tamaño de imagen no válido.');
        }

        $source = @imagecreatefromstring($bytes);

        if (! $source instanceof GdImage) {
            self::fail('La firma debe ser una imagen PNG.');
        }

        if (! self::hasInk($source, $width, $height)) {
            self::fail('Dibuje la firma dentro del recuadro.');
        }

        $recoded = self::recode($source, $width, $height);

        return ['bytes' => $recoded, 'sha256' => hash('sha256', $recoded), 'width' => $width, 'height' => $height];
    }

    private static function hasInk(GdImage $image, int $width, int $height): bool
    {
        // Las imágenes grandes se muestrean cada 2 px (el conteo se escala).
        $step = $width * $height > 1_000_000 ? 2 : 1;
        $ink = 0;
        $minX = $width;
        $minY = $height;
        $maxX = -1;
        $maxY = -1;

        for ($y = 0; $y < $height; $y += $step) {
            for ($x = 0; $x < $width; $x += $step) {
                $color = imagecolorat($image, $x, $y);
                $alpha = ($color >> 24) & 0x7F;
                $red = ($color >> 16) & 0xFF;
                $green = ($color >> 8) & 0xFF;
                $blue = $color & 0xFF;

                if ($alpha < 100 && ! ($red > 240 && $green > 240 && $blue > 240)) {
                    $ink++;
                    $minX = min($minX, $x);
                    $minY = min($minY, $y);
                    $maxX = max($maxX, $x);
                    $maxY = max($maxY, $y);
                }
            }
        }

        $ink *= $step * $step;

        return $ink >= max(self::MIN_INK_PIXELS, (int) ceil($width * $height * self::MIN_INK_RATIO))
            && ($maxX - $minX + 1) >= self::MIN_BOX_WIDTH
            && ($maxY - $minY + 1) >= self::MIN_BOX_HEIGHT;
    }

    private static function recode(GdImage $source, int $width, int $height): string
    {
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopy($canvas, $source, 0, 0, 0, 0, $width, $height);

        ob_start();
        imagepng($canvas, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * @throws ValidationException
     */
    private static function fail(string $message): never
    {
        throw ValidationException::withMessages(['signature_png' => [$message]]);
    }
}
