<?php

use App\Models\Certificate;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;

// Spec 021: los Form Requests de certificados (y del certificado del tercero)
// responden su 403 de `authorize()` en español, no con el "This action is
// unauthorized." por defecto de Laravel.

const CER21_DENIED_MESSAGE = 'No tiene permiso para realizar esta acción.';

beforeEach(function () {
    Notification::fake();
    Storage::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $this->draft = app(CertificateReadiness::class)
        ->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
});

function cer21DeniedPost($test, $actor, Certificate $certificate, string $action, array $payload = [])
{
    return $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/{$action}", [
        'expected_version' => $certificate->fresh()->version,
        ...$payload,
    ]);
}

test('spec 021 FR-020: revocar como Operaciones del emisor → 403 con el mensaje en español', function () {
    cer21DeniedPost($this, $this->s->gestorOperations, $this->draft, 'revoke', ['reason' => 'Motivo.'])
        ->assertForbidden()
        ->assertJsonPath('message', CER21_DENIED_MESSAGE);
});

test('spec 021 FR-007: emitir como Conductor (sin certificates.manage) → 403 con el mensaje en español', function () {
    cer21DeniedPost($this, $this->s->gestorDriver, $this->draft, 'issue')
        ->assertForbidden()
        ->assertJsonPath('message', CER21_DENIED_MESSAGE);
});

test('spec 021 FR-005: guardar el borrador como Conductor (sin certificates.manage) → 403 con el mensaje en español', function () {
    $this->actingAs($this->s->gestorDriver)
        ->putJson("/api/admin/certificates/{$this->draft->uuid}", ['expected_version' => $this->draft->version, 'items' => []])
        ->assertForbidden()
        ->assertJsonPath('message', CER21_DENIED_MESSAGE);
});

test('spec 021 FR-014 FR-015: notas de entrega como Conductor (sin certificates.manage) → 403 con el mensaje en español', function (string $action) {
    cer21DeniedPost($this, $this->s->gestorDriver, $this->draft, $action, ['note' => 'Nota.'])
        ->assertForbidden()
        ->assertJsonPath('message', CER21_DENIED_MESSAGE);
})->with(['retain', 'request-correction', 'answer-correction']);

test('spec 021 FR-026: subir el certificado del tercero como Conductor del Subgestor (sin certificates.manage) → 403 con el mensaje en español', function () {
    $external = $this->s->externalCase();

    $this->actingAs($this->s->subgestorDriver)->post("/api/admin/service-requests/{$external['request']->uuid}/third-party-certificates", [
        'external_gestor_organization_id' => $this->s->externalGestor->id,
        'file' => UploadedFile::fake()->create('certificado.pdf', 10, 'application/pdf'),
        'external_certificate_number' => 'EXT-0042',
        'external_issued_on' => Carbon::now('America/Bogota')->subDay()->toDateString(),
        'external_gestor_name' => 'Incineradora Externa S.A.S.',
    ], ['Accept' => 'application/json'])
        ->assertForbidden()
        ->assertJsonPath('message', CER21_DENIED_MESSAGE);
});
