<?php

use App\Models\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (research R6, R7.4, hallazgo 4, T028): los archivos MANIFEST_LOAD
// no se suben ni se borran por el endpoint genérico; la imagen de una firma
// no se descarga nunca (solo vive dentro del PDF).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->signed = $this->m->signBoth($this->m->collect($this->m->pickupA));
    $this->pdf = $this->signed->pdfFile;
    $this->signatureFile = File::query()->where('entity_type', 'MANIFEST_LOAD')->where('file_category', 'SIGNATURE')->firstOrFail();
});

test('POST /files con entity_type MANIFEST_LOAD -> 422', function () {
    $this->actingAs($this->m->s->gestorUser)->post('/api/admin/files', [
        'entity_type' => 'MANIFEST_LOAD', 'entity_id' => $this->signed->id, 'file_category' => 'MANIFEST_PDF',
        'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
    ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file_category');
});

test('hallazgo 4: DELETE de un MANIFEST_PDF o de una SIGNATURE -> 422 "no se pueden borrar"', function (string $which) {
    $file = $which === 'pdf' ? $this->pdf : $this->signatureFile;

    $this->actingAs($this->m->s->gestorUser)->deleteJson("/api/admin/files/{$file->id}")
        ->assertUnprocessable()->assertJsonPath('errors.file.0', 'Los archivos del manifiesto no se pueden borrar (RN-MAN-019).');

    expect($file->fresh()->deleted_at)->toBeNull()
        ->and($file->fresh()->is_active)->toBeTrue();
})->with(['pdf', 'signature']);

test('R7.4: la imagen de una firma -> 403, incluso para el transportador', function () {
    $this->actingAs($this->m->s->gestorUser)->get("/api/admin/files/{$this->signatureFile->id}/download")->assertForbidden();
    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/files/{$this->signatureFile->id}")->assertForbidden();
});

test('R7.4: el MANIFEST_PDF se descarga para quien ve el manifiesto; otro Generador -> 403', function () {
    $this->actingAs($this->m->s->generatorAUser)->get("/api/admin/files/{$this->pdf->id}/download")->assertOk();
    $this->actingAs($this->m->s->generatorBUser)->get("/api/admin/files/{$this->pdf->id}/download")->assertForbidden();
});
