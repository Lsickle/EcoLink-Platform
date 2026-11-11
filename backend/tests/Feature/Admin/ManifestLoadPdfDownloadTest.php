<?php

use App\Models\SecurityLog;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US1-5, SC-003, research R7.4, T043): descarga del PDF guardado.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
});

test('404 antes de firmar', function () {
    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$this->manifest->id}/pdf")->assertNotFound();
});

test('SC-003: dos descargas devuelven los mismos bytes, con la huella del archivo y las cabeceras', function () {
    $signed = $this->m->signBoth($this->manifest);

    $first = $this->actingAs($this->m->s->generatorAUser)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertOk();
    $second = $this->actingAs($this->m->s->gestorUser)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertOk();

    expect($first->getContent())->toBe($second->getContent())
        ->and(hash('sha256', $first->getContent()))->toBe($signed->pdfFile->file_hash_sha256);

    $first->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('Content-Disposition', 'attachment; filename="'.$signed->manifest_number.'.pdf"')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Document-Hash', $signed->document_hash);
    expect($first->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');

    expect(SecurityLog::query()->where('event_type', 'MANIFEST_LOAD_PDF_DOWNLOADED')->count())->toBe(2);
});

test('si se alteran los bytes en el disco -> 409 y report()', function () {
    Exceptions::fake();
    $signed = $this->m->signBoth($this->manifest);
    Storage::disk('manifests')->put($signed->pdfFile->storage_path, '%PDF-1.7 alterado');

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$signed->id}/pdf")->assertStatus(409);

    Exceptions::assertReported(RuntimeException::class);
});

test('SC-005: otro Generador -> 403', function () {
    $signed = $this->m->signBoth($this->manifest);

    $this->actingAs($this->m->s->generatorBUser)->getJson("/api/admin/manifest-loads/{$signed->id}/pdf")->assertForbidden();
});
