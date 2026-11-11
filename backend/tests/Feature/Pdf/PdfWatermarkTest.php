<?php

use App\Services\PdfWatermark;

// Marca de agua en mosaico (2026-11-11): el logo de EcoLink, pequeño, girado
// 30° y repetido con filas intercaladas sobre toda la hoja carta. Reutilizable
// por los PDF de manifiestos y, a futuro, de certificados.

function watermarkImage(): GdImage
{
    return imagecreatefromstring(PdfWatermark::render());
}

function watermarkHasInk(GdImage $image, int $x, int $y): bool
{
    $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));

    return min($rgb['red'], $rgb['green'], $rgb['blue']) < 250;
}

test('genera un PNG opaco del tamaño de la hoja carta', function () {
    $bytes = PdfWatermark::render();
    [$width, $height, $type] = getimagesizefromstring($bytes);

    expect($type)->toBe(IMAGETYPE_PNG)
        ->and([$width, $height])->toBe([850, 1100])
        ->and(strlen($bytes))->toBeLessThan(60 * 1024);
});

test('el logo se repite por toda la página, no solo en el centro', function () {
    $image = watermarkImage();
    $width = imagesx($image);
    $height = imagesy($image);

    // Cuadrícula de 3×4: cada celda debe tener algo del logo.
    for ($row = 0; $row < 4; $row++) {
        for ($column = 0; $column < 3; $column++) {
            $found = false;

            for ($y = intdiv($row * $height, 4); $y < intdiv(($row + 1) * $height, 4) && ! $found; $y += 3) {
                for ($x = intdiv($column * $width, 3); $x < intdiv(($column + 1) * $width, 3); $x += 3) {
                    if (watermarkHasInk($image, $x, $y)) {
                        $found = true;
                        break;
                    }
                }
            }

            expect($found)->toBeTrue("celda fila {$row}, columna {$column} sin logo");
        }
    }
});

test('es casi transparente: ningún píxel es oscuro', function () {
    $image = watermarkImage();
    $darkest = 255;

    for ($y = 0; $y < imagesy($image); $y += 2) {
        for ($x = 0; $x < imagesx($image); $x += 2) {
            $rgb = imagecolorsforindex($image, imagecolorat($image, $x, $y));
            $darkest = min($darkest, $rgb['red'], $rgb['green'], $rgb['blue']);
        }
    }

    expect($darkest)->toBeGreaterThan(200)->toBeLessThan(250);
});

test('el logo va girado, no horizontal: el borde superior del trazo sube al avanzar en x', function () {
    $image = watermarkImage();
    $firstInk = function (int $x) use ($image): ?int {
        for ($y = 0; $y < imagesy($image); $y++) {
            if (watermarkHasInk($image, $x, $y)) {
                return $y;
            }
        }

        return null;
    };

    $values = array_map($firstInk, range(0, imagesx($image) - 1, 4));
    $longestRise = $current = 0;

    for ($i = 1; $i < count($values); $i++) {
        $current = ($values[$i] !== null && $values[$i - 1] !== null && $values[$i] < $values[$i - 1]) ? $current + 1 : 0;
        $longestRise = max($longestRise, $current);
    }

    expect($longestRise)->toBeGreaterThanOrEqual(5);
});

test('va como data-URI: el chroot de dompdf (solo resources/pdf) no tiene que abrirse', function () {
    $uri = PdfWatermark::dataUri();

    expect($uri)->toStartWith('data:image/png;base64,')
        ->and(base64_decode(substr($uri, strlen('data:image/png;base64,'))))->toBe(PdfWatermark::render())
        ->and(PdfWatermark::dataUri())->toBe($uri)
        ->and(config('dompdf.options.chroot'))->toBe([resource_path('pdf')]);
});

test('el parcial de Blade la deja fija y a página completa', function () {
    $html = view('pdf.partials.watermark', ['marginTop' => '28mm', 'marginLeft' => '14mm'])->render();

    expect($html)->toContain('position: fixed')
        ->toContain('top: -28mm')
        ->toContain('left: -14mm')
        ->toContain('width: 215.9mm')
        ->toContain('height: 279.4mm')
        ->toContain(PdfWatermark::dataUri())
        ->not->toContain('file://');
});
