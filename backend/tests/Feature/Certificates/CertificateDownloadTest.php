<?php

use App\Models\Certificate;
use App\Models\CertificateDownload;
use App\Models\SecurityLog;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 021 (T025; contracts §5; FR-019, RN-136, RN-CER-016): descarga del
// PDF emitido, registrada por usuario y organización.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
});

function cer21Emit($test, array $case): Certificate
{
    $certificate = app(CertificateReadiness::class)->evaluate($case['request']->id, $test->s->gestor->id)['certificate'];

    // Spec 025 (T014, FR-011/FR-012): emitir exige los residuos tratados; las fechas y el
    // método salen de los tratamientos (antes se escribían a mano en el borrador).
    TreatmentScenario::treatCertificate($certificate);

    return CertificateService::issue($certificate->fresh(), $test->s->gestorAdmin, [
        'expected_version' => $certificate->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

function cer21Pdf($test, $actor, Certificate $certificate)
{
    return $test->actingAs($actor)->get("/api/admin/certificates/{$certificate->uuid}/pdf", ['Accept' => 'application/json']);
}

test('spec 021 FR-019: descargan el PDF el gestor, el generador, la matriz y el staff; queda registrado', function () {
    $certificate = cer21Emit($this, $this->s->direct);

    foreach (['gestorLogistics', 'generatorOperations', 'parentAdmin', 'staff'] as $actorKey) {
        $response = cer21Pdf($this, $this->s->{$actorKey}, $certificate)->assertOk();

        expect($response->headers->get('Content-Type'))->toBe('application/pdf')
            ->and($response->headers->get('Content-Disposition'))->toBe('attachment; filename="'.$certificate->certificate_code.'.pdf"')
            ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
            ->and(hash('sha256', $response->getContent()))->toBe($certificate->pdf_sha256);
    }

    $downloads = CertificateDownload::query()->where('certificate_id', $certificate->id)->orderBy('id')->get();

    expect($downloads->pluck('user_id')->all())->toBe([$this->s->gestorLogistics->id, $this->s->generatorOperations->id, $this->s->parentAdmin->id, $this->s->staff->id])
        ->and($downloads->pluck('organization_id')->all())->toBe([$this->s->gestor->id, $this->s->generator->id, $this->s->parent->id, $this->s->platform->id])
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_DOWNLOADED')->count())->toBe(4);
});

test('spec 021 FR-018: la descarga aparece en la línea de tiempo', function () {
    $certificate = cer21Emit($this, $this->s->direct);
    cer21Pdf($this, $this->s->generatorAdmin, $certificate)->assertOk();

    $timeline = collect($this->actingAs($this->s->gestorAdmin)->getJson("/api/admin/certificates/{$certificate->uuid}")->json('data.timeline'));

    expect($timeline->pluck('type')->all())->toContain('DOWNLOADED')
        ->and($timeline->firstWhere('type', 'DOWNLOADED')['organization']['name'])->toBe($this->s->generator->legal_name);
});

test('spec 021 FR-013 FR-019: el Subgestor descarga un por habilitar; el generador sin habilitar → 404', function () {
    $certificate = cer21Emit($this, $this->s->chain);

    cer21Pdf($this, $this->s->subgestorAdmin, $certificate)->assertOk();
    cer21Pdf($this, $this->s->generator2Admin, $certificate)->assertNotFound();

    expect(CertificateDownload::query()->where('certificate_id', $certificate->id)->count())->toBe(1);
});

test('spec 021 contracts §5: borrador → 404; ajena y transportador sin rol Subgestor → 404; sin read → 403', function () {
    $draft = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];

    cer21Pdf($this, $this->s->gestorAdmin, $draft)->assertNotFound();

    $certificate = cer21Emit($this, $this->s->twoGestors);
    cer21Pdf($this, $this->s->strangerAdmin, $certificate)->assertNotFound();
    cer21Pdf($this, $this->s->carrierAdmin, $certificate)->assertNotFound();
    cer21Pdf($this, $this->s->gestorDriver, $certificate)->assertForbidden();

    expect(CertificateDownload::query()->count())->toBe(0);
});

test('spec 021 D-CER-05: si el PDF guardado no coincide con su huella, 409 y no se registra la descarga', function () {
    $certificate = cer21Emit($this, $this->s->direct);
    Storage::disk('manifests')->put($certificate->pdfFile->storage_path, '%PDF alterado');

    cer21Pdf($this, $this->s->gestorAdmin, $certificate)->assertStatus(409);

    expect(CertificateDownload::query()->count())->toBe(0);
});
