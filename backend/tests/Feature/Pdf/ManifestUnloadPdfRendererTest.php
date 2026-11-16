<?php

use App\Models\File;
use App\Services\ManifestUnloadIssuer;
use App\Services\ManifestUnloadPdfRenderer;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PdfText;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US2, T018, aclaración 6, FR-014, research R6): plantilla del
// manifiesto de descargue `pdf.manifest-unload`, con la base común de la 013
// (`PdfDocumentRenderer`): marca de agua en mosaico, "Página X de Y", grupos
// con cargado, declarado, recibido, diferencia y conciliación, hora de Bogotá.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
});

/** @return array<string, mixed> */
function umpSnapshot(int $groups = 2): array
{
    return [
        'template_version' => 'v1',
        'manifest_number' => 'MDE-2026-000007',
        'plant' => ['name' => 'Planta Mosquera P1', 'address' => 'Calle 1 # 2-3, Mosquera'],
        'receiving_organization' => ['legal_name' => 'Gestor Ñandú S.A.S.', 'tax_id' => '900123456'],
        'carrier' => ['legal_name' => 'Transportes Andinos', 'tax_id' => '800999888'],
        'vehicle' => ['plate_number' => 'ABC123'],
        'driver' => ['full_name' => 'José Pérez', 'document_type' => 'CC', 'document_number' => '101010'],
        'route' => ['route_code' => 'REC-2026-0001'],
        'arrived_at' => '2026-11-12T15:05:00Z',
        'weighed_at' => '2026-11-12T15:40:00Z',
        'requires_conciliation' => true,
        'groups' => array_map(fn (int $i) => [
            'treatment' => ['name' => "Incineración {$i}"],
            'gestor' => ['legal_name' => 'Gestor Ñandú S.A.S.'],
            'waste_count' => 3, 'generator_count' => 2,
            'loaded_weight_kg' => '100.000', 'declared_unload_kg' => '100.000', 'partial_reason' => null,
            'received_weight_kg' => $i === 0 ? '103.000' : '100.500',
            'discrepancy_kg' => $i === 0 ? '3.000' : '0.500', 'discrepancy_percentage' => $i === 0 ? '3.00' : '0.50',
            'tolerance_percent' => '2.00', 'requires_conciliation' => $i === 0, 'missing_weight_count' => 0,
        ], range(0, $groups - 1)),
        'timezone' => 'America/Bogota',
    ];
}

test('T018: grupos con cargado, declarado, recibido, diferencia y la marca de conciliación; hora de Bogotá', function () {
    $html = ManifestUnloadPdfRenderer::renderHtml(umpSnapshot(), [], str_repeat('ab', 32));

    expect($html)->toContain('Manifiesto de descargue')
        ->toContain('MDE-2026-000007')
        ->toContain('Planta Mosquera P1')
        ->toContain('Incineración 0')
        ->toContain('Pendiente de conciliación')
        ->toContain('103,000')
        ->toContain('3,00 %')
        ->toContain('2,00 %')
        ->toContain('12/11/2026 10:05')
        ->toContain('class="watermark"')
        ->not->toContain('15:05');
});

test('T018: el PDF real trae "Página X de Y", marca de agua y el texto legible', function () {
    $bytes = ManifestUnloadPdfRenderer::renderPdf(umpSnapshot(40), [], str_repeat('ab', 32));
    expect($bytes)->toStartWith('%PDF-');

    $pages = PdfText::pages($bytes);

    if ($pages === null) {
        $this->markTestSkipped('Ghostscript no está disponible.');
    }

    $total = count($pages);
    expect($total)->toBeGreaterThan(1)
        ->and($pages[0])->toContain("Página 1 de {$total}")
        ->and($pages[0])->toContain('Gestor Ñandú')
        ->and($pages[$total - 1])->toContain("Página {$total} de {$total}");
});

test('T018: una firma con imagen que no sea data-URI PNG del servidor se rechaza', function () {
    expect(fn () => ManifestUnloadPdfRenderer::renderHtml(umpSnapshot(), [['role' => 'RECEIVER', 'image_data_uri' => 'javascript:alert(1)']], str_repeat('ab', 32)))
        ->toThrow(InvalidArgumentException::class);
});

test('T018, D9/D10: el PDF del flujo real no lleva Generadores, sus sedes ni otras plantas; firmas y huella', function () {
    $r = UnloadReceptionScenario::make($this);
    $reception = $r->unloadStop($r->loadOnlyA(100)->m->unload);
    $manifest = $reception->manifestUnload()->first();
    $bytes = Storage::disk('manifests')->get(File::query()->findOrFail($manifest->pdf_file_id)->storage_path);
    $text = PdfText::extract($bytes);

    if ($text === null) {
        $this->markTestSkipped('Ghostscript no está disponible.');
    }

    expect($text)->toContain($manifest->manifest_number)
        ->toContain($r->m->s->plant1->name)
        ->toContain('Recibe')
        ->toContain('Conductor')
        ->not->toContain($r->m->s->generatorA->legal_name)
        ->not->toContain($r->m->s->branchA->name)
        ->not->toContain($r->m->s->plant2->name);
});

test('spec 016 (aclaración 10): un MDE ya emitido conserva su versión de plantilla en el PDF; uno nuevo sale en la vigente', function () {
    expect(ManifestUnloadPdfRenderer::renderHtml(umpSnapshot(), [], str_repeat('ab', 32)))->toContain('Plantilla v1')
        ->and(ManifestUnloadPdfRenderer::renderHtml([...umpSnapshot(), 'template_version' => null], [], str_repeat('ab', 32)))
        ->toContain('Plantilla '.ManifestUnloadIssuer::TEMPLATE_VERSION);
});

test('spec 016 (aclaración 10): un snapshot v1 con motivo en el transbordo no lo imprime', function () {
    $snapshot = [...umpSnapshot(), 'transfers' => [[
        'from_plate' => 'ABC123', 'to_plate' => 'XYZ987', 'at' => '2026-11-12T14:00:00Z',
        'reason' => 'Motor averiado en la vía', 'new_driver_name' => 'Ana Ruiz',
    ]]];

    expect(ManifestUnloadPdfRenderer::renderHtml($snapshot, [], str_repeat('ab', 32)))
        ->toContain('Transbordo')->toContain('XYZ987')->not->toContain('Motor averiado en la vía');
});
