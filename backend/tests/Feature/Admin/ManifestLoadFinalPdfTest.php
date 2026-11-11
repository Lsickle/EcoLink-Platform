<?php

use App\Models\File;
use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Services\ManifestLoadCanonical;
use App\Services\ManifestLoadPdfRenderer;
use App\Services\ManifestLoadSignatureService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\PdfText;

// Spec 013 (US1-3, FR-008, SC-003, research R1.1, RN-MAN-019, T040): la
// segunda firma produce el PDF final, una sola vez, con su huella.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA, [120]);
});

afterEach(fn () => Carbon::setTestNow());

test('FR-008: la segunda firma deja SIGNED con huella, fecha, conservación y el PDF registrado', function () {
    Carbon::setTestNow('2026-11-12 15:25:02 UTC');
    $signed = $this->m->signBoth($this->manifest);
    $file = $signed->pdfFile;
    $bytes = Storage::disk('manifests')->get($file->storage_path);

    expect($signed->statusCode())->toBe('SIGNED')
        ->and($signed->document_hash)->toHaveLength(64)
        ->and($signed->signed_at->toJSON())->toBe('2026-11-12T15:25:02.000000Z')
        ->and($signed->retention_until->toDateString())->toBe('2031-11-12')
        ->and($file->entity_type)->toBe('MANIFEST_LOAD')
        ->and($file->file_category)->toBe('MANIFEST_PDF')
        ->and($file->file_hash_sha256)->toBe(hash('sha256', $bytes))
        ->and($file->metadata['document_hash'])->toBe($signed->document_hash)
        ->and($bytes)->toStartWith('%PDF-');
});

test('R1.4: el document_hash impreso coincide con el que se recalcula desde la base de datos', function () {
    $signed = $this->m->signBoth($this->manifest);
    $signatures = $signed->signatures()->with('recordedBy.person', 'signatureFile')->get();
    $recomputed = ManifestLoadCanonical::documentHash($signed->content_hash, $signatures->map(fn (ManifestLoadSignature $signature) => ManifestLoadCanonical::signaturePayload($signature))->all());

    expect($recomputed)->toBe($signed->document_hash);

    $html = ManifestLoadPdfRenderer::renderHtml($signed->content_snapshot, ManifestLoadSignatureService::pdfSignatures($signatures), $signed->document_hash);
    expect($html)->toContain(trim(chunk_split($signed->document_hash, 8, ' ')));

    $text = PdfText::extract(Storage::disk('manifests')->get($signed->pdfFile->storage_path));
    if ($text !== null) {
        expect($text)->toContain(substr($signed->document_hash, 0, 8))
            ->toContain($signed->manifest_number)
            ->toContain('120')
            ->not->toContain('120.000');
    }
});

test('R1.1: si falla guardar el PDF, el manifiesto sigue PARTIALLY_SIGNED, sin firma del conductor ni archivos huérfanos', function () {
    $this->m->signAsRepresentative($this->manifest)->assertOk();
    $before = Storage::disk('manifests')->allFiles();

    File::creating(function (File $file) {
        if ($file->file_category === 'MANIFEST_PDF') {
            throw new RuntimeException('falla simulada del PDF');
        }
    });

    $this->withoutExceptionHandling();
    expect(fn () => $this->m->signAsDriver($this->manifest))->toThrow(RuntimeException::class);

    $manifest = $this->manifest->fresh();
    expect($manifest->statusCode())->toBe('PARTIALLY_SIGNED')
        ->and($manifest->pdf_file_id)->toBeNull()
        ->and($manifest->signatures()->where('signer_role', 'DRIVER')->exists())->toBeFalse()
        ->and(Storage::disk('manifests')->allFiles())->toBe($before);
});

test('RN-MAN-019: después de firmado, cambiar pdf_file_id lanza la excepción del trigger', function () {
    $signed = $this->m->signBoth($this->manifest);
    $other = File::factory()->create(['entity_type' => 'MANIFEST_LOAD', 'entity_id' => $signed->id]);

    expect(fn () => ManifestLoad::query()->whereKey($signed->id)->update(['pdf_file_id' => $other->id]))
        ->toThrow(QueryException::class, 'RN-MAN-019');
});
