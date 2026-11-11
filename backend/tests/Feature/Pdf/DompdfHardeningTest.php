<?php

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Http;
use Tests\Support\PdfText;

// Spec 013 (research R1.4, T004): dompdf endurecido. Sin PHP, sin JavaScript,
// sin recursos remotos, chroot a resources/pdf, solo data:// y file://, y
// DejaVu Sans (sin subsetting, por rendimiento) para tildes y ñ.

test('R1.4: config de dompdf endurecida', function () {
    $options = config('dompdf.options');

    expect($options['enable_php'])->toBeFalse()
        ->and($options['enable_remote'])->toBeFalse()
        ->and($options['enable_javascript'])->toBeFalse()
        ->and($options['chroot'])->toBe([resource_path('pdf')])
        ->and(array_keys($options['allowed_protocols']))->toBe(['data://', 'file://'])
        ->and($options['default_font'])->toBe('DejaVu Sans')
        // Prueba en el navegador: el subsetting tardaba ~4 s por PDF; se desactiva (< 1 MB igual).
        ->and($options['enable_font_subsetting'])->toBeFalse();
});

test('R1.4: una imagen remota no dispara ninguna petición y el PDF se genera', function () {
    Http::preventStrayRequests();

    $bytes = Pdf::loadHTML('<p>Hola</p><img src="https://example.com/x.png"><img src="http://169.254.169.254/latest/meta-data">')->output();

    expect($bytes)->toStartWith('%PDF-');
});

test('R1.4: <?php ?> y <script> no se ejecutan', function () {
    $marker = storage_path('framework/testing/dompdf-php-'.uniqid().'.txt');

    $bytes = Pdf::loadHTML('<p>A</p><?php file_put_contents("'.$marker.'", "x"); ?><script type="text/php">file_put_contents("'.$marker.'", "y");</script><script>app.alert(1)</script>')->output();

    expect($bytes)->toStartWith('%PDF-')
        ->and(file_exists($marker))->toBeFalse()
        ->and($bytes)->not->toContain('/JavaScript')
        ->and($bytes)->not->toContain('/JS ');
});

test('R1.4: un file:// fuera del chroot no se incrusta', function () {
    $outside = Pdf::loadHTML('<p>x</p><img src="file:///etc/passwd"><img src="file://'.base_path('.env').'"><link rel="stylesheet" href="file://'.base_path('.env').'">')->output();
    $empty = Pdf::loadHTML('<p>x</p>')->output();

    expect($outside)->toStartWith('%PDF-')
        ->and($outside)->not->toContain('APP_KEY')
        ->and($outside)->not->toContain('root:x:0:0')
        ->and(abs(strlen($outside) - strlen($empty)))->toBeLessThan(2000);
});

test('R1.4: un PNG dentro del chroot sí se incrusta', function () {
    $bytes = Pdf::loadHTML('<img src="file://'.resource_path('pdf/ecolink-360-logo.png').'" width="200">')->output();

    expect($bytes)->toContain('/Image');
});

test('R1.4: DejaVu Sans renderiza ñ, tildes, € y ° y el texto se puede leer del PDF', function () {
    $bytes = Pdf::loadHTML('<html><body style="font-family: DejaVu Sans"><p>Señor Muñoz — Ibagué, Bogotá: 25 °C, 10 €, acción ÁÉÍÓÚÑ</p></body></html>')->output();

    expect($bytes)->toStartWith('%PDF-')
        ->and($bytes)->toContain('DejaVuSans');

    $text = PdfText::extract($bytes);

    if ($text === null) {
        $this->markTestSkipped('Ghostscript no está disponible para extraer el texto.');
    }

    expect($text)->toContain('Señor Muñoz')
        ->and($text)->toContain('Ibagué, Bogotá')
        ->and($text)->toContain('°C')
        ->and($text)->toContain('€')
        ->and($text)->toContain('ÁÉÍÓÚÑ');
});
