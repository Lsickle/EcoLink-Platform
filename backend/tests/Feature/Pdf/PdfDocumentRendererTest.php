<?php

use App\Models\File;
use App\Models\ManifestUnload;
use App\Services\PdfDocumentRenderer;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PdfText;

// Spec 015 (T006, research R6): base común de los PDF de documentos, extraída
// de ManifestLoadPdfRenderer (013) para el manifiesto de descargue.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    Storage::fake('manifests');
});

test('T006: renderPdf() arma una hoja carta con "Página X de Y"', function () {
    $html = '<html><body>'.str_repeat('<p>Línea de prueba con tildes y ñ.</p>', 120).'</body></html>';

    $bytes = PdfDocumentRenderer::renderPdf($html);
    expect($bytes)->toStartWith('%PDF-');

    $pages = PdfText::pages($bytes);

    if ($pages === null) {
        $this->markTestSkipped('Ghostscript no está disponible.');
    }

    $total = count($pages);
    expect($total)->toBeGreaterThan(1)
        ->and($pages[0])->toContain("Página 1 de {$total}")
        ->and($pages[$total - 1])->toContain("Página {$total} de {$total}");
});

test('T006: store() parametriza entity_type y carpeta del documento, con huella', function () {
    $manifest = ManifestUnload::factory()->create();
    $bytes = '%PDF-1.7 descargue';

    $file = PdfDocumentRenderer::store(
        entityType: 'MANIFEST_UNLOAD', entityId: $manifest->id, tenantOrganizationId: $manifest->tenant_organization_id,
        folderOrganizationId: $manifest->receiving_organization_id, documentUuid: $manifest->uuid, documentCreatedAt: $manifest->created_at,
        category: 'MANIFEST_PDF', bytes: $bytes, prefix: 'manifiesto', extension: 'pdf', mime: 'application/pdf',
        originalName: 'MDE-2026-000001.pdf', metadata: ['template_version' => 'v1'],
    );

    $year = $manifest->created_at->format('Y');
    expect($file->storage_path)->toMatch("#^manifests/{$manifest->receiving_organization_id}/{$year}/{$manifest->uuid}/manifiesto-[0-9a-f-]{36}\.pdf$#")
        ->and($file->entity_type)->toBe('MANIFEST_UNLOAD')
        ->and($file->entity_id)->toBe($manifest->id)
        ->and($file->tenant_organization_id)->toBe($manifest->tenant_organization_id)
        ->and($file->file_hash_sha256)->toBe(hash('sha256', $bytes))
        ->and($file->metadata)->toBe(['template_version' => 'v1']);

    expect(PdfDocumentRenderer::verifiedBytes($file, hash('sha256', $bytes)))->toBe($bytes)
        ->and(PdfDocumentRenderer::verifiedBytes($file, str_repeat('0', 64)))->toBeNull()
        ->and(PdfDocumentRenderer::verifiedBytes($file, null))->toBeNull()
        ->and(PdfDocumentRenderer::verifiedBytes(null, hash('sha256', $bytes)))->toBeNull();

    Storage::disk('manifests')->put($file->storage_path, 'alterado');
    expect(PdfDocumentRenderer::verifiedBytes($file, hash('sha256', $bytes)))->toBeNull();
});

test('T006: si falla la fila files, el archivo escrito se borra', function () {
    $manifest = ManifestUnload::factory()->create();
    File::creating(fn () => throw new RuntimeException('falla simulada'));

    expect(fn () => PdfDocumentRenderer::store('MANIFEST_UNLOAD', $manifest->id, null, 1, $manifest->uuid, null, 'MANIFEST_PDF', '%PDF', 'manifiesto', 'pdf', 'application/pdf', 'x.pdf'))
        ->toThrow(RuntimeException::class);

    expect(Storage::disk('manifests')->allFiles())->toBe([]);
});

test('T006: local() muestra la hora de Bogotá y "—" sin valor', function () {
    expect(PdfDocumentRenderer::local('2026-11-12T15:05:00Z'))->toBe('12/11/2026 10:05')
        ->and(PdfDocumentRenderer::local(null))->toBe('—')
        ->and(PdfDocumentRenderer::local(''))->toBe('—');
});
