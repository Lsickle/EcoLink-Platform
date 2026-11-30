<?php

use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\CertificateStatus;
use App\Models\File;
use App\Models\SecurityLog;
use App\Models\WasteTreatmentExecution;
use App\Models\WeightDistributionLine;
use App\Models\WorkflowLog;
use App\Services\Certificates\CertificatePdfRenderer;
use App\Services\Certificates\CertificateQrCode;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use App\Services\DocumentSequence;
use Database\Factories\WasteTreatmentExecutionFactory;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 021 (T013; contracts §4; FR-007 a FR-010; research R7, R8, R9):
// firmar y emitir el borrador.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $this->certificate = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    $this->today = Carbon::now('America/Bogota')->startOfDay();
    // Spec 029 (Clarification 15): el firmante es la persona del usuario.
    $this->s->gestorAdmin->person->update(['first_name' => 'Laura', 'last_name' => 'Técnica', 'document_type' => 'CC', 'document_number' => '1020304050']);
});

/**
 * Spec 025 (T014, FR-011/FR-012): antes escribía a mano las fechas de
 * tratamiento del borrador; ahora emitir exige los residuos tratados y las
 * fechas y el método salen de los tratamientos, así que trata todas sus
 * fuentes (inicio = primera recepción, fin = hoy).
 */
function cer21Dated($test, Certificate $certificate): Certificate
{
    return TreatmentScenario::treatCertificate($certificate);
}

/** @param  array<string, mixed>  $overrides */
function cer21IssueBody(Certificate $certificate, array $overrides = []): array
{
    return [
        'expected_version' => $certificate->fresh()->version,
        'content_hash' => CertificateService::draftContentHash($certificate->fresh()),
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
        ...$overrides,
    ];
}

/** Spec 029 (FR-003): firma las tres casillas con el actor (o solo `slot` si viene en `$overrides`). */
function cer21IssueHttp($test, $actor, Certificate $certificate, array $overrides = [])
{
    if (array_key_exists('expected_version', $overrides)) {
        return $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/issue", cer21IssueBody($certificate, ['slot' => 'OPERATIONS', ...$overrides]));
    }

    return certificateSignAllHttp($test, $actor, $certificate, array_diff_key(cer21IssueBody($certificate, $overrides), ['expected_version' => true]));
}

// Spec 025 (T014): este test pedía fechas completas (INCOMPLETE_DATES). Desde
// la 025 (FR-011) se exige el residuo tratado: con uno solo tratado, 422
// TREATMENT_PENDING con el que falta y su saldo.
test('spec 021 FR-006 spec 025 FR-011: con un residuo sin tratar → 422 TREATMENT_PENDING con la lista', function () {
    $items = $this->certificate->items()->orderBy('id')->get();
    $lineIds = DB::table('certificate_item_sources')->where('certificate_item_id', $items[0]->id)->pluck('weight_distribution_line_id');
    $branchTreatment = $items[0]->treatment_id === $this->s->treatmentA->id ? $this->s->branchTreatments['A'] : $this->s->branchTreatments['B'];
    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($branchTreatment, $this->s->gestorOperations)->create();
    foreach ($lineIds as $lineId) {
        // Spec 028 (research R3): la entrada es el lote recibido de la línea.
        $line = WeightDistributionLine::query()->findOrFail($lineId);
        DB::table('waste_treatment_execution_inputs')->insert(['waste_treatment_execution_id' => $execution->id, 'received_lot_id' => TreatmentScenario::lotOfLine($line)->id, 'quantity_kg' => $line->quantity_kg, 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('waste_treatment_executions')->where('id', $execution->id)->update([
        'treatment_execution_status_id' => WasteTreatmentExecutionFactory::statusId('FINALIZED'),
        'finished_on' => $this->today->toDateString(), 'finalized_at' => now(), 'finalized_by' => $this->s->gestorOperations->id,
    ]);

    cer21IssueHttp($this, $this->s->gestorAdmin, $this->certificate)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'TREATMENT_PENDING')
        ->assertJsonCount(1, 'pending')
        ->assertJsonPath('pending.0.waste.id', $items[1]->waste_id);

    expect($this->certificate->fresh()->isDraft())->toBeTrue();
});

// Spec 025 (T014): este test pedía el método escrito a mano (INCOMPLETE_DATES
// sin método). Desde la 025 (FR-012) el método sale de los tratamientos; si el
// tratamiento no registró método, el certificado conserva el precargado del
// catálogo (Clarification 10 de la 021), nunca vacío.
test('spec 021 FR-006 spec 025 FR-012: sin método aplicado en el tratamiento se conserva el método precargado', function () {
    $preloaded = $this->certificate->items()->orderBy('id')->pluck('disposal_method', 'id');
    $certificate = TreatmentScenario::treatCertificate($this->certificate, '');

    $response = cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();

    expect(collect($response->json('data.items'))->pluck('disposal_method', 'id')->all())->toBe($preloaded->all());
});

test('spec 025 FR-012: el método del certificado es el aplicado en los tratamientos', function () {
    $certificate = TreatmentScenario::treatCertificate($this->certificate, 'Incineración controlada');

    $response = cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();

    expect(collect($response->json('data.items'))->pluck('disposal_method')->unique()->values()->all())->toBe(['Incineración controlada']);
});

test('spec 021 FR-007: una firma inválida → 422 INVALID_SIGNATURE', function () {
    $certificate = cer21Dated($this, $this->certificate);

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['signature' => ManifestLoadScenario::signaturePng('empty.png')])
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_SIGNATURE');

    expect($certificate->fresh()->isDraft())->toBeTrue();
});

// Spec 029 (FR-003, FR-009): sin vigencia (retención de 5 años) y tres firmas en `signatures`.
test('spec 021 FR-008 FR-009 R7 spec 029: emite con CER-{año}-000001, retención a 5 años, PDF, tres firmas y token', function () {
    $certificate = cer21Dated($this, $this->certificate);
    $year = Carbon::now('America/Bogota')->year;

    $response = cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();
    $issued = $certificate->fresh();

    expect($response->json('data.certificate_code'))->toBe(sprintf('CER-%d-000001', $year))
        ->and($response->json('data.status.code'))->toBe('ISSUED')
        ->and($response->json('data.delivery_status'))->toBe('AVAILABLE')
        ->and($response->json('data.signer'))->toBeNull()
        ->and(collect($response->json('data.signatures'))->pluck('signer.name')->all())->toBe(['Laura Técnica', 'Laura Técnica', 'Laura Técnica'])
        ->and($issued->statusCode())->toBe(CertificateStatus::ISSUED)
        ->and($issued->issued_at)->not->toBeNull()
        ->and($issued->expires_at)->toBeNull()
        ->and($issued->retain_until->toIso8601String())->toBe($issued->issued_at->copy()->addYears(5)->toIso8601String())
        ->and($issued->signed_by_user_id)->toBe($this->s->gestorAdmin->id)
        ->and($issued->signed_content_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($issued->made_available_at)->not->toBeNull()
        ->and($issued->made_available_by)->toBe($this->s->gestorAdmin->id);

    $pdf = File::query()->findOrFail($issued->pdf_file_id);
    $bytes = Storage::disk('manifests')->get($pdf->storage_path);

    expect(str_starts_with($bytes, '%PDF'))->toBeTrue()
        ->and(hash('sha256', $bytes))->toBe($issued->pdf_sha256)
        ->and($pdf->entity_type)->toBe('CERTIFICATE')
        ->and($pdf->entity_id)->toBe($issued->id);

    foreach ($issued->signatures as $row) {
        $signature = File::query()->findOrFail($row->signature_file_id);
        expect(hash('sha256', Storage::disk('manifests')->get($signature->storage_path)))->toBe($row->signature_sha256);
    }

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

    // Spec 029 (FR-005): las dos primeras firmas quedan (con sus trazos); la emisión no.
    expect($certificate->fresh()->isDraft())->toBeTrue()
        ->and(DB::table('document_sequences')->where('sequence_code', DocumentSequence::CERTIFICATE)->exists())->toBeFalse()
        ->and($certificate->signatures()->count())->toBe(2)
        ->and(File::query()->where('entity_type', 'CERTIFICATE')->where('file_category', CertificatePdfRenderer::CATEGORY_PDF)->count())->toBe(0)
        ->and(count(Storage::disk('manifests')->allFiles()))->toBe(2);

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

// Spec 029 (FR-006): sin corriente ni peligrosidad (ver Spec029PdfTest).
test('spec 021 R8: el HTML del PDF muestra número, residuos, fechas, firmante y huella', function () {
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
    cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $this->certificate))->assertOk();

    $log = WorkflowLog::query()->where('process_type', 'CERTIFICATE')->where('process_id', $this->certificate->id)->sole();

    expect($log->previous_status)->toBe('DRAFT')->and($log->new_status)->toBe('ISSUED')
        ->and($log->tenant_organization_id)->toBe($this->s->gestor->id);
});

// Spec 029 (FR-002): el Técnico ambiental ya no firma; LOGÍSTICA firma su casilla (Spec029SigningTest).
test('spec 021 FR-007 spec 029 FR-002: el Técnico ambiental no firma (403); staff 403; ajena 404', function () {
    $certificate = cer21Dated($this, $this->certificate);

    cer21IssueHttp($this, $this->s->gestorTechnician, $certificate)->assertForbidden();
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
    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['slot' => 'OPERATIONS'])->assertUnprocessable()->assertJsonPath('code', 'NOT_DRAFT');
});

test('spec 021 FR-013: con Subgestor queda PENDING_ENABLEMENT, sin habilitar para el generador', function () {
    $certificate = app(CertificateReadiness::class)->evaluate($this->s->chain['request']->id, $this->s->gestor->id)['certificate'];
    $response = cer21IssueHttp($this, $this->s->gestorAdmin, cer21Dated($this, $certificate))->assertOk();

    expect($response->json('data.delivery_status'))->toBe('PENDING_ENABLEMENT')
        ->and($certificate->fresh()->made_available_at)->toBeNull();
});

// Spec 029 (Clarification 15): el cuerpo ya no valida nombre ni documento (se ignoran; salen de la persona).
test('spec 021 contracts §4 spec 029 Clarification 15: validación del cuerpo; nombre y documento del cuerpo se ignoran', function () {
    $certificate = cer21Dated($this, $this->certificate);

    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['signature' => null])->assertUnprocessable()->assertJsonValidationErrors(['signature']);
    cer21IssueHttp($this, $this->s->gestorAdmin, $certificate, ['expected_version' => $certificate->fresh()->version, 'signer_document_type' => 'XX', 'signer_name' => ''])
        ->assertOk()->assertJsonMissingValidationErrors(['signer_document_type', 'signer_name']);

    expect(CertificateSignature::query()->where('certificate_id', $certificate->id)->sole()->only(['signer_name', 'signer_document_type']))->toBe(['signer_name' => 'Laura Técnica', 'signer_document_type' => 'CC']);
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

    $response = cer21IssueHttp($this, $this->s->gestorAdmin, $certificate)->assertOk();

    expect(collect($response->json('data.items'))->firstWhere('id', $item->id)['waste']['name'])->toBe($name)
        ->and($name)->not->toBeNull();
});
