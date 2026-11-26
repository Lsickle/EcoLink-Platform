<?php

use App\Models\Certificate;
use App\Models\CertificateStatus;
use App\Models\File;
use App\Models\SecurityLog;
use App\Models\WorkflowLog;
use App\Services\Certificates\CertificatePdfRenderer;
use App\Services\Certificates\CertificateQrCode;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use App\Services\DocumentSequence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 021 (T013; contracts §4; FR-007 a FR-010; research R7, R8, R9):
// firmar y emitir el borrador.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $this->certificate = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    $this->today = Carbon::now('America/Bogota')->startOfDay();
});

function cer21Dated($test, Certificate $certificate): Certificate
{
    foreach ($certificate->items()->get() as $item) {
        $item->forceFill([
            'treated_from' => $item->first_received_on->toDateString(),
            'treated_until' => $test->today->toDateString(),
        ])->save();
    }

    return $certificate->fresh();
}

/** @param  array<string, mixed>  $overrides */
function cer21IssueBody(Certificate $certificate, array $overrides = []): array
{
    return [
        'expected_version' => $certificate->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
        ...$overrides,
    ];
}

function cer21IssueHttp($test, $actor, Certificate $certificate, array $overrides = [])
{
    return $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/issue", cer21IssueBody($certificate, $overrides));
}

test('spec 021 FR-006: sin fechas completas → 422 INCOMPLETE_DATES con la lista de ítems', function () {
    $items = $this->certificate->items()->orderBy('id')->get();
    $items[0]->forceFill(['treated_from' => $this->today->copy()->subDays(2)->toDateString(), 'treated_until' => $this->today->copy()->subDay()->toDateString()])->save();

    cer21IssueHttp($this, $this->s->gestorTechnician, $this->certificate)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'INCOMPLETE_DATES')
        ->assertJsonPath('items', [$items[1]->id]);

    expect($this->certificate->fresh()->isDraft())->toBeTrue();
});

test('spec 021 FR-006: sin método de disposición → INCOMPLETE_DATES', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $item = $certificate->items()->orderBy('id')->first();
    $item->forceFill(['disposal_method' => ' '])->save();

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertUnprocessable()
        ->assertJsonPath('code', 'INCOMPLETE_DATES')->assertJsonPath('items', [$item->id]);
});

test('spec 021 FR-007: una firma inválida → 422 INVALID_SIGNATURE', function () {
    $certificate = cer21Dated($this, $this->certificate);

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['signature' => ManifestLoadScenario::signaturePng('empty.png')])
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_SIGNATURE');

    expect($certificate->fresh()->isDraft())->toBeTrue();
});

test('spec 021 FR-008 FR-009 R7: emite con CER-{año}-000001, fechas a 5 años, PDF, firma y token', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $year = Carbon::now('America/Bogota')->year;

    $response = cer21IssueHttp($this, $this->s->gestorTechnician, $certificate)->assertOk();
    $issued = $certificate->fresh();

    expect($response->json('data.certificate_code'))->toBe(sprintf('CER-%d-000001', $year))
        ->and($response->json('data.status.code'))->toBe('ISSUED')
        ->and($response->json('data.delivery_status'))->toBe('AVAILABLE')
        ->and($response->json('data.signer'))->toBe([
            'name' => 'Laura Técnica', 'document_type' => 'CC', 'document_number' => '1020304050',
            'signed_at' => $issued->issued_at->toIso8601ZuluString(),
        ])
        ->and($issued->statusCode())->toBe(CertificateStatus::ISSUED)
        ->and($issued->issued_at)->not->toBeNull()
        ->and($issued->expires_at->toIso8601String())->toBe($issued->issued_at->copy()->addYears(5)->toIso8601String())
        ->and($issued->retain_until->toIso8601String())->toBe($issued->issued_at->copy()->addYears(5)->toIso8601String())
        ->and($issued->signed_by_user_id)->toBe($this->s->gestorTechnician->id)
        ->and($issued->signed_content_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($issued->made_available_at)->not->toBeNull()
        ->and($issued->made_available_by)->toBe($this->s->gestorTechnician->id);

    $pdf = File::query()->findOrFail($issued->pdf_file_id);
    $bytes = Storage::disk('manifests')->get($pdf->storage_path);

    expect(str_starts_with($bytes, '%PDF'))->toBeTrue()
        ->and(hash('sha256', $bytes))->toBe($issued->pdf_sha256)
        ->and($pdf->entity_type)->toBe('CERTIFICATE')
        ->and($pdf->entity_id)->toBe($issued->id);

    $signature = File::query()->findOrFail($issued->signature_file_id);
    expect(hash('sha256', Storage::disk('manifests')->get($signature->storage_path)))->toBe($issued->signature_sha256);

    $token = Crypt::decryptString($issued->verification_token_encrypted);
    expect(strlen($token))->toBe(43)
        ->and($token)->toMatch('/^[A-Za-z0-9_-]{43}$/')
        ->and(hash('sha256', $token))->toBe($issued->verification_token_hash);
});

test('spec 021 FR-008: la siguiente emisión recibe el consecutivo siguiente', function () {
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $this->certificate))->assertOk();

    $other = app(CertificateReadiness::class)->evaluate($this->s->twoGestors['request']->id, $this->s->gestor->id)['certificate'];
    $response = cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $other))->assertOk();

    expect($response->json('data.certificate_code'))->toBe(sprintf('CER-%d-000002', Carbon::now('America/Bogota')->year));
});

test('spec 021 FR-008 R7: el consecutivo es global de la plataforma (no por gestor)', function () {
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $this->certificate))->assertOk();

    $platformId = $this->s->platform->id;
    $row = DB::table('document_sequences')->where('sequence_code', DocumentSequence::CERTIFICATE)->sole();

    expect($row->organization_id)->toBe($platformId)->and((int) $row->last_value)->toBe(1);
});

test('spec 021 FR-008: un fallo al renderizar el PDF no consume número ni emite', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $this->mock(CertificatePdfRenderer::class)->shouldReceive('render')->andThrow(new RuntimeException('dompdf'));

    try {
        CertificateService::issue($certificate, $this->s->gestorAdmin, cer21IssueBody($certificate));
        $this->fail('Se esperaba la excepción');
    } catch (RuntimeException) {
    }

    expect($certificate->fresh()->isDraft())->toBeTrue()
        ->and(DB::table('document_sequences')->where('sequence_code', DocumentSequence::CERTIFICATE)->exists())->toBeFalse()
        ->and(Storage::disk('manifests')->allFiles())->toBe([]);

    $this->app->forgetInstance(CertificatePdfRenderer::class);
    $this->app->offsetUnset(CertificatePdfRenderer::class);

    $response = cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();
    expect($response->json('data.certificate_code'))->toEndWith('-000001');
});

test('spec 021 R8: el QR del PDF lleva la URL pública de verificación con el token', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $captured = null;
    $this->partialMock(CertificateQrCode::class, function ($mock) use (&$captured) {
        $mock->shouldReceive('dataUri')->once()->andReturnUsing(function (string $url) use (&$captured) {
            $captured = $url;

            return (new CertificateQrCode)->dataUri($url);
        });
    });

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();
    $token = Crypt::decryptString($certificate->fresh()->verification_token_encrypted);

    expect($captured)->toBe(rtrim((string) config('app.frontend_url'), '/').'/verificar/'.$token);
});

test('spec 021 R8: el HTML del PDF muestra número, residuos con corriente y peligrosidad, fechas, firmante y huella', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $html = null;
    $this->partialMock(CertificatePdfRenderer::class, function ($mock) use (&$html) {
        $mock->shouldReceive('render')->once()->andReturnUsing(function (...$args) use (&$html) {
            $html = (new CertificatePdfRenderer)->html(...$args);

            return (new CertificatePdfRenderer)->render(...$args);
        });
    });

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();
    $issued = $certificate->fresh();

    expect($html)->toContain($issued->certificate_code)
        ->and($html)->toContain('Residuo C1')
        ->and($html)->toContain('Laura Técnica')
        ->and($html)->toContain('1020304050')
        ->and($html)->toContain(e($this->s->gestor->legal_name))
        ->and($html)->toContain(trim(chunk_split($issued->signed_content_hash, 8, ' ')))
        ->and($html)->toContain('data:image/png;base64,');
});

test('spec 021 R6: la transición DRAFT -> ISSUED queda en WorkflowLog con el gestor como tenant', function () {
    cer21IssueHttp($this, $this->s->gestorOperations, cer21Dated($this, $this->certificate))->assertOk();

    $log = WorkflowLog::query()->where('process_type', 'CERTIFICATE')->where('process_id', $this->certificate->id)->sole();

    expect($log->previous_status)->toBe('DRAFT')->and($log->new_status)->toBe('ISSUED')
        ->and($log->tenant_organization_id)->toBe($this->s->gestor->id);
});

test('spec 021 FR-007 Clarification 29: LOGÍSTICA del gestor no firma (403); staff 403; ajena 404', function () {
    $certificate = cer21Dated($this, $this->certificate);

    cer21IssueHttp($this, $this->s->gestorLogistics, $certificate)->assertForbidden();
    cer21IssueHttp($this, $this->s->staff, $certificate)->assertForbidden();
    cer21IssueHttp($this, $this->s->strangerAdmin, $certificate)->assertNotFound();

    expect($certificate->fresh()->isDraft())->toBeTrue();
});

test('spec 021 FR-011: con otra versión → 409 CERTIFICATE_CHANGED', function () {
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $this->certificate), ['expected_version' => 99])
        ->assertStatus(409)->assertJsonPath('code', 'CERTIFICATE_CHANGED');
});

test('spec 021 FR-009: emitido, es inmutable: PUT y una segunda firma responden NOT_DRAFT', function () {
    $certificate = cer21Dated($this, $this->certificate);
    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();

    $this->actingAs($this->s->gestorAdmin)->putJson("/api/admin/certificates/{$certificate->uuid}", ['expected_version' => $certificate->fresh()->version, 'items' => []])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_DRAFT');
    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertUnprocessable()->assertJsonPath('code', 'NOT_DRAFT');
});

test('spec 021 FR-013: con Subgestor queda PENDING_ENABLEMENT, sin habilitar para el generador', function () {
    $certificate = app(CertificateReadiness::class)->evaluate($this->s->chain['request']->id, $this->s->gestor->id)['certificate'];
    $response = cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $certificate))->assertOk();

    expect($response->json('data.delivery_status'))->toBe('PENDING_ENABLEMENT')
        ->and($certificate->fresh()->made_available_at)->toBeNull();
});

test('spec 021 contracts §4: validación del cuerpo (tipo de documento de MANIFEST_SIGNER_DOCUMENT_TYPES)', function () {
    $certificate = cer21Dated($this, $this->certificate);

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['signer_document_type' => 'XX'])->assertUnprocessable()->assertJsonValidationErrors(['signer_document_type']);
    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['signer_name' => ''])->assertUnprocessable()->assertJsonValidationErrors(['signer_name']);
    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['signature' => null])->assertUnprocessable()->assertJsonValidationErrors(['signature']);
});

test('spec 021 R11: audita CERTIFICATE_ISSUED', function () {
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $this->certificate))->assertOk();

    $log = SecurityLog::query()->where('event_type', 'CERTIFICATE_ISSUED')->sole();

    expect($log->metadata['certificate_id'])->toBe($this->certificate->id)
        ->and($log->metadata['certificate_code'])->toBe($this->certificate->fresh()->certificate_code)
        ->and($log->metadata['delivery_status'])->toBe('AVAILABLE');
});

test('spec 021 FR-008 SC-003: dos emisiones concurrentes no duplican ni dejan huecos (serialización por la fila de la serie)', function () {
    $other = app(CertificateReadiness::class)->evaluate($this->s->twoGestors['request']->id, $this->s->gestor->id)['certificate'];
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $this->certificate))->assertOk();
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $other))->assertOk();

    $codes = Certificate::query()->whereNotNull('certificate_code')->orderBy('certificate_code')->pluck('certificate_code')->all();
    $year = Carbon::now('America/Bogota')->year;

    expect($codes)->toBe([sprintf('CER-%d-000001', $year), sprintf('CER-%d-000002', $year)]);
});

test('spec 021 FR-009: un residuo borrado (soft delete) conserva su nombre en la emisión y el detalle', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $item = $certificate->items()->firstOrFail();
    $name = DB::table('wastes')->where('id', $item->waste_id)->value('name');
    DB::table('wastes')->where('id', $item->waste_id)->update(['deleted_at' => now()]);

    $response = cer21IssueHttp($this, $this->s->gestorTechnician, $certificate)->assertOk();

    expect(collect($response->json('data.items'))->firstWhere('id', $item->id)['waste']['name'])->toBe($name)
        ->and($name)->not->toBeNull();
});
