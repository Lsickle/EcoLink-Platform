<?php

use App\Models\Certificate;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use App\Services\PdfDocumentRenderer;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 029 (T004; US3; FR-009; Clarifications 6 y 10): los certificados no
// vencen: sin fecha de vencimiento ni estado Vencido en la bandeja, el
// detalle, la verificación pública y la revocación. Retención de 5 años.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $draft = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    TreatmentScenario::treatCertificate($draft);
    $this->issued = CertificateService::issue($draft->fresh(), $this->s->gestorAdmin, [
        'expected_version' => $draft->fresh()->version, 'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Ana Gestora', 'signer_document_type' => 'CC', 'signer_document_number' => '123',
    ]);
    // Emitido hace 6 años con la vigencia de la 021 (ya vencida): simula un certificado viejo.
    DB::statement('ALTER TABLE certificates DISABLE TRIGGER certificates_immutable');
    DB::table('certificates')->where('id', $this->issued->id)->update(['issued_at' => now()->subYears(6), 'expires_at' => now()->subYear(), 'retain_until' => now()->subYear()]);
    DB::statement('ALTER TABLE certificates ENABLE TRIGGER certificates_immutable');
});

test('spec 029 FR-009 US3-1: la bandeja y el detalle no traen vencimiento', function () {
    $detail = $this->actingAs($this->s->gestorAdmin)->getJson("/api/admin/certificates/{$this->issued->uuid}")->assertOk()->json('data');
    $row = collect($this->actingAs($this->s->gestorAdmin)->getJson('/api/admin/certificates?tab=issued')->assertOk()->json('data'))->firstWhere('uuid', $this->issued->uuid);

    expect($this->issued->isIssued())->toBeTrue()
        ->and($detail)->not->toHaveKeys(['expires_at', 'is_expired'])
        ->and($row)->not->toBeNull()
        ->and($row)->not->toHaveKeys(['expires_at', 'is_expired']);
});

test('spec 029 FR-009 Clarification 10 US3-1: la verificación pública dice Vigente, sin vencimiento, con la emisión con hora', function () {
    $token = Crypt::decryptString($this->issued->fresh()->verification_token_encrypted);
    $response = $this->getJson("/api/public/certificates/verify/{$token}")->assertOk();

    expect($response->json('status'))->toBe('VALID')
        ->and($response->json())->not->toHaveKey('expires_at')
        ->and($response->json('issued_at_label'))->toBe(PdfDocumentRenderer::local($this->issued->fresh()->issued_at))
        ->and($response->json('issued_at_label'))->toMatch('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#');
});

test('spec 029 FR-009 US3-2: el Administrador revoca un certificado emitido hace años', function () {
    $issued = $this->issued->fresh();

    $this->actingAs($this->s->gestorAdmin)->postJson("/api/admin/certificates/{$issued->uuid}/revoke", ['expected_version' => $issued->version, 'reason' => 'Error en cantidades'])
        ->assertOk()->assertJsonPath('data.status.code', 'REVOKED');
});

test('spec 029 FR-009 US3-3: un emitido nuevo no tiene vencimiento y conserva 5 años de retención', function () {
    $draft = app(CertificateReadiness::class)->evaluate($this->s->twoGestors['request']->id, $this->s->gestor->id)['certificate'];
    TreatmentScenario::treatCertificate($draft);
    $issued = CertificateService::issue($draft->fresh(), $this->s->gestorAdmin, [
        'expected_version' => $draft->fresh()->version, 'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Ana Gestora', 'signer_document_type' => 'CC', 'signer_document_number' => '123',
    ]);

    expect($issued->expires_at)->toBeNull()
        ->and($issued->retain_until->toIso8601String())->toBe($issued->issued_at->copy()->addYears(Certificate::RETENTION_YEARS)->toIso8601String())
        ->and(method_exists(Certificate::class, 'isExpired'))->toBeFalse();
});
