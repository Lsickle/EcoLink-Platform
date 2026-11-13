<?php

use App\Models\File;
use App\Models\ManifestLoad;
use App\Services\ManifestLoadPdfRenderer;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PdfText;

// Spec 013 (research R1, FR-009, FR-010, P1, P9, T026): plantilla del PDF
// y su guardado en el disco `manifests`. Spec 014 (T025): plantilla v3.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    Storage::fake('manifests');
});

/** @return array<string, mixed> */
function rendererSnapshot(array $overrides = []): array
{
    return array_replace([
        'template_version' => 'v1',
        'manifest_number' => 'MAN-2026-000123',
        'generator' => ['legal_name' => 'Clínica Norte Señorial S.A.S.', 'tax_id' => '900123456'],
        'branch' => ['name' => 'Sede Calle 80', 'address' => 'Cl 80 # 20-10', 'municipality' => 'Bogotá D.C.'],
        'carrier' => ['legal_name' => 'Gestor Ambiental Muñoz', 'tax_id' => '901000111'],
        'vehicle' => ['plate_number' => 'TSX123'],
        'driver' => ['full_name' => 'Pedro Gómez Ñañez', 'document_type' => 'CC', 'document_number' => '1012345678'],
        'destination_plant' => ['name' => 'Planta Mosquera', 'address' => 'Km 3 vía Funza'],
        'plant_masked' => false,
        'lines' => [[
            'line_number' => 1,
            'waste' => ['name' => 'Biosanitarios', 'code' => 'RES-01'],
            'classification' => ['stream' => 'Y1', 'hazard' => ['Infeccioso', 'Tóxico']],
            'quantity' => '120.000', 'unit' => 'KG', 'actual_weight_kg' => '120.000', 'actual_volume_m3' => null,
        ]],
        'collected_at' => '2026-11-12T15:20:00Z',
        'timezone' => 'America/Bogota',
    ], $overrides);
}

/** @return list<array<string, mixed>> */
function rendererSignatures(string $representativeMode = 'ON_SITE'): array
{
    $png = 'data:image/png;base64,'.base64_encode(file_get_contents(base_path('tests/Fixtures/signatures/valid.png')));

    return [
        ['role' => 'GENERATOR_REPRESENTATIVE', 'signer_name' => 'Ana Ruiz', 'signer_document_type' => 'CC', 'signer_document_number' => '52123456',
            'is_registered_contact' => false, 'signed_at' => '2026-11-12T15:24:10Z', 'capture_mode' => $representativeMode,
            'recorded_by_name' => 'María López', 'image_data_uri' => $png],
        ['role' => 'DRIVER', 'signer_name' => 'Pedro Gómez Ñañez', 'signer_document_type' => 'CC', 'signer_document_number' => '1012345678',
            'is_registered_contact' => true, 'signed_at' => '2026-11-12T15:25:02Z', 'capture_mode' => 'ON_SITE',
            'recorded_by_name' => 'Logística G', 'image_data_uri' => $png],
    ];
}

test('FR-009: el HTML trae encabezado, número, partes, residuos, fecha local, firmas y huella en grupos de 8', function () {
    $hash = str_repeat('0123abcd', 8);
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(), rendererSignatures(), $hash);

    expect($html)->toContain('EcoLink 360')
        ->toContain('MAN-2026-000123')
        ->toContain('Clínica Norte Señorial S.A.S.')
        ->toContain('Sede Calle 80')
        ->toContain('Gestor Ambiental Muñoz')
        ->toContain('TSX123')
        ->toContain('Pedro Gómez Ñañez')
        ->toContain('Planta Mosquera')
        ->toContain('Y1')
        ->toContain('Infeccioso, Tóxico')
        ->toContain('>120<')          // formato colombiano: 120.000 -> 120
        ->not->toContain('120.000')
        ->toContain('KG')
        ->toContain('12/11/2026 10:20')           // 15:20 UTC en Bogotá
        ->toContain('Ana Ruiz')
        ->toContain('52123456')
        ->toContain('12/11/2026 10:24')
        ->toContain('<img src="data:image/png;base64,')
        ->toContain('0123abcd 0123abcd 0123abcd');
});

test('P1: con la planta enmascarada el PDF no la nombra', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['destination_plant' => null, 'plant_masked' => true]), rendererSignatures(), str_repeat('a', 64));

    expect($html)->toContain('asignada por el transportador')
        ->not->toContain('Planta Mosquera')
        ->not->toContain('Km 3 vía Funza');
});

test('P9: una firma remota del encargado muestra "Firmado de forma remota por {usuario}"', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(), rendererSignatures('REMOTE'), str_repeat('a', 64));

    expect($html)->toContain('Firmado de forma remota por María López');

    expect(ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(), rendererSignatures(), str_repeat('a', 64)))
        ->not->toContain('Firmado de forma remota');
});

test('R1.4: el texto de otra organización sale escapado', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['generator' => ['legal_name' => '<img src=x onerror=alert(1)>', 'tax_id' => '1']]), rendererSignatures(), str_repeat('a', 64));

    expect($html)->not->toContain('<img src=x onerror')
        ->toContain('&lt;img src=x onerror=alert(1)&gt;');
});

test('FR-009: el PDF real deja leer las tildes y la ñ', function () {
    $bytes = ManifestLoadPdfRenderer::renderPdf(rendererSnapshot(), rendererSignatures(), str_repeat('0123abcd', 8));

    expect($bytes)->toStartWith('%PDF-')
        ->and(strlen($bytes))->toBeLessThan(1024 * 1024);

    $text = PdfText::extract($bytes);

    if ($text === null) {
        $this->markTestSkipped('Ghostscript no está disponible.');
    }

    expect($text)->toContain('Clínica Norte Señorial')
        ->toContain('Gestor Ambiental Muñoz')
        ->toContain('Pedro Gómez Ñañez')
        ->toContain('Bogotá')
        ->toContain('MAN-2026-000123')
        ->toContain('0123abcd 0123abcd');
});

test('R9: store() escribe en manifests/{org}/{yyyy}/{uuid}/ y registra la fila files', function () {
    $manifest = ManifestLoad::factory()->create();
    $bytes = '%PDF-1.7 prueba';

    $file = ManifestLoadPdfRenderer::store($manifest, $bytes, ['template_version' => 'v1', 'document_hash' => str_repeat('d', 64), 'content_hash' => str_repeat('c', 64)]);

    $year = $manifest->created_at->format('Y');
    expect($file->storage_path)->toMatch("#^manifests/{$manifest->carrier_organization_id}/{$year}/{$manifest->uuid}/manifiesto-[0-9a-f-]{36}\.pdf$#")
        ->and($file->entity_type)->toBe('MANIFEST_LOAD')
        ->and($file->entity_id)->toBe($manifest->id)
        ->and($file->file_category)->toBe('MANIFEST_PDF')
        ->and($file->storage_provider)->toBe('manifests')
        ->and($file->original_filename)->toBe("{$manifest->manifest_number}.pdf")
        ->and($file->file_hash_sha256)->toBe(hash('sha256', $bytes))
        ->and($file->metadata)->toMatchArray(['template_version' => 'v1', 'document_hash' => str_repeat('d', 64)]);

    Storage::disk('manifests')->assertExists($file->storage_path);
    expect(Storage::disk('manifests')->get($file->storage_path))->toBe($bytes);
});

test('R1.1: si falla la fila files, el archivo escrito se borra', function () {
    $manifest = ManifestLoad::factory()->create();
    File::creating(fn () => throw new RuntimeException('falla simulada'));

    expect(fn () => ManifestLoadPdfRenderer::store($manifest, '%PDF-1.7', []))->toThrow(RuntimeException::class);

    expect(Storage::disk('manifests')->allFiles())->toBe([]);
});

test('marca de agua: el logo de EcoLink en mosaico a 30° cubre cada página, de fondo', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(), rendererSignatures(), str_repeat('a', 64));

    // Un solo bloque fijo (dompdf lo repite en cada página) con la imagen en mosaico.
    expect($html)->toContain('class="watermark"')
        ->toContain(\App\Services\PdfWatermark::dataUri())
        ->toContain('top: -28mm')
        ->toContain('left: -14mm')
        ->and(substr_count($html, 'class="watermark"'))->toBe(1);

    $lines = array_map(fn (int $n) => [
        'line_number' => $n, 'waste' => ['name' => "Residuo {$n}", 'code' => "RES-{$n}"],
        'classification' => ['stream' => 'Y8', 'hazard' => ['Inflamable']],
        'quantity' => '10.000', 'unit' => 'KG', 'actual_weight_kg' => '10.000', 'actual_volume_m3' => null,
    ], range(1, 30));

    $bytes = ManifestLoadPdfRenderer::renderPdf(rendererSnapshot(['lines' => $lines]), rendererSignatures(), str_repeat('a', 64));

    // La imagen de la hoja completa (850×1100) quedó incrustada de verdad: si dompdf
    // no la puede leer (p. ej. por el chroot) dibuja una X gris en su lugar.
    // Varias páginas y el PDF sigue por debajo de 1 MB (la imagen se incrusta una sola vez).
    expect($bytes)->toMatch('#/Width 850\b[^>]*/Height 1100\b|/Height 1100\b[^>]*/Width 850\b#s')
        ->and(preg_match_all('#/Type\s*/Page\b#', $bytes))->toBeGreaterThan(1)
        ->and(strlen($bytes))->toBeLessThan(1024 * 1024);
});

test('formato colombiano en Cantidad real, Kg y m³', function () {
    $snapshot = rendererSnapshot(['lines' => [[
        'line_number' => 1, 'waste' => ['name' => 'X', 'code' => null], 'classification' => ['stream' => null, 'hazard' => []],
        'quantity' => '1234.125', 'unit' => 'KG', 'actual_weight_kg' => '24.500', 'actual_volume_m3' => '0.250',
    ]]]);

    $html = ManifestLoadPdfRenderer::renderHtml($snapshot, rendererSignatures(), str_repeat('a', 64));

    expect($html)->toContain('1.234,125')->toContain('24,5')->toContain('0,25')
        ->not->toContain('1234.125')->not->toContain('24.500');
});

test('rendimiento: el PDF usa solo DejaVu Sans (sin Mono), sin subsetting, y pesa menos de 1 MB', function () {
    $bytes = ManifestLoadPdfRenderer::renderPdf(rendererSnapshot(), rendererSignatures(), str_repeat('a', 64));

    expect($bytes)->not->toContain('DejaVuSansMono')
        ->and(strlen($bytes))->toBeLessThan(1024 * 1024);
});

/** @return list<array<string, mixed>> */
function rendererLines(int $count): array
{
    return array_map(fn (int $n) => [
        'line_number' => $n, 'waste' => ['name' => "Residuo {$n}", 'code' => "RES-{$n}"],
        'classification' => ['stream' => 'Y8', 'hazard' => ['Inflamable']],
        'quantity' => '10.000', 'unit' => 'KG', 'actual_weight_kg' => '10.000', 'actual_volume_m3' => null,
    ], range(1, $count));
}

test('plantilla v3 (spec 014): el pie dice la versión con la que se dibujó, no la de la emisión', function () {
    expect(ManifestLoad::TEMPLATE_VERSION)->toBe('v3');

    // Un manifiesto emitido con v1 o v2 y firmado después se dibuja con v3.
    foreach (['v1', 'v2'] as $issuedWith) {
        $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['template_version' => $issuedWith]), rendererSignatures(), str_repeat('a', 64));

        expect($html)->toContain('Plantilla v3')->not->toContain("Plantilla {$issuedWith}");
    }
});

test('spec 014 FR-012 / FR-027: filas "Hora de llegada al punto" y "Hora de generación del manifiesto" en hora de Bogotá', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['template_version' => 'v3', 'arrived_at' => '2026-11-12T15:05:00Z']), rendererSignatures(), str_repeat('a', 64));

    expect($html)->toMatch('#Hora de llegada al punto</td><td>12/11/2026 10:05#')
        ->toMatch('#Hora de generación del manifiesto</td><td>12/11/2026 10:20#')
        ->not->toContain('Fecha y hora de la recolección')
        ->not->toContain('hora local')
        ->not->toContain('Hora de salida');
});

test('spec 014 FR-027: las horas salen en Bogotá aunque la instantánea traiga otra timezone', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['timezone' => 'Asia/Tokyo', 'arrived_at' => '2026-11-12T15:05:00Z']), rendererSignatures(), str_repeat('a', 64));

    expect($html)->toMatch('#Hora de llegada al punto</td><td>12/11/2026 10:05#')
        ->toMatch('#Hora de generación del manifiesto</td><td>12/11/2026 10:20#')
        ->toContain('12/11/2026 10:24')          // firma: 15:24:10 UTC en Bogotá
        ->not->toContain('Asia/Tokyo')
        ->not->toContain('13/11/2026 00:20');    // lo que daría Tokio
});

test('spec 014 FR-012: sin arrived_at (manifiestos anteriores) la llegada es "—"', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(), rendererSignatures(), str_repeat('a', 64));

    expect($html)->toMatch('#Hora de llegada al punto</td><td>—#')
        ->toMatch('#Hora de generación del manifiesto</td><td>12/11/2026 10:20#');
});

test('v2: el pie numera "Página X de Y"', function () {
    $bytes = ManifestLoadPdfRenderer::renderPdf(rendererSnapshot(['lines' => rendererLines(30)]), rendererSignatures(), str_repeat('a', 64));
    $pages = PdfText::pages($bytes);

    if ($pages === null) {
        $this->markTestSkipped('Ghostscript no está disponible.');
    }

    $total = count($pages);
    expect($total)->toBeGreaterThan(1);

    foreach ($pages as $index => $text) {
        expect($text)->toContain('Página '.($index + 1)." de {$total}");
    }
});

test('v2: fila de totales de Kg y m³ al final de la tabla, en formato colombiano', function () {
    $lines = [
        ['line_number' => 1, 'waste' => ['name' => 'A', 'code' => null], 'classification' => ['stream' => null, 'hazard' => []],
            'quantity' => '1200.125', 'unit' => 'KG', 'actual_weight_kg' => '1200.125', 'actual_volume_m3' => '0.250'],
        ['line_number' => 2, 'waste' => ['name' => 'B', 'code' => null], 'classification' => ['stream' => null, 'hazard' => []],
            'quantity' => '3', 'unit' => 'GAL', 'actual_weight_kg' => '24.500', 'actual_volume_m3' => null],
        ['line_number' => 3, 'waste' => ['name' => 'C', 'code' => null], 'classification' => ['stream' => null, 'hazard' => []],
            'quantity' => '0.1', 'unit' => 'KG', 'actual_weight_kg' => '0.100', 'actual_volume_m3' => '0.125'],
    ];

    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['lines' => $lines]), rendererSignatures(), str_repeat('a', 64));

    // 1200,125 + 24,5 + 0,1 = 1224,725 kg; 0,25 + 0,125 = 0,375 m³ (sin errores de coma flotante).
    expect($html)->toMatch('#<tr class="totals">.*Total \(3 residuos\).*1\.224,725.*0,375.*</tr>#s');
});

test('v2: sin ningún m³ el total de m³ es "—"', function () {
    $html = ManifestLoadPdfRenderer::renderHtml(rendererSnapshot(['lines' => rendererLines(2)]), rendererSignatures(), str_repeat('a', 64));

    expect($html)->toMatch('#<tr class="totals">.*Total \(2 residuos\).*>20<.*>—<.*</tr>#s');
});

test('v2: el bloque de firmas nunca queda partido entre dos páginas', function (int $lineCount) {
    $bytes = ManifestLoadPdfRenderer::renderPdf(rendererSnapshot(['lines' => rendererLines($lineCount)]), rendererSignatures(), str_repeat('a', 64));
    $pages = PdfText::pages($bytes);

    if ($pages === null) {
        $this->markTestSkipped('Ghostscript no está disponible.');
    }

    $pageOf = function (string $needle) use ($pages): ?int {
        foreach ($pages as $index => $text) {
            if (str_contains($text, $needle)) {
                return $index;
            }
        }

        return null;
    };

    $heading = $pageOf('Encargado del Generador');
    expect($heading)->not->toBeNull()
        ->and($pageOf('Firmas'))->toBe($heading)
        ->and($pageOf('Ana Ruiz'))->toBe($heading)
        ->and($pageOf('Firmó: 12/11/2026 10:25'))->toBe($heading)
        ->and($pageOf('identidad declarada'))->toBe($heading);
})->with([
    // Con la plantilla v1 estos casos dejaban "Firmas" solo al pie de una página.
    'título huérfano en la página 1' => 10,
    'título huérfano en la página 2' => 27,
]);
