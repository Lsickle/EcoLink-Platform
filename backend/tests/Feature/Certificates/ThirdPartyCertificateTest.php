<?php

use App\Models\File;
use App\Models\SecurityLog;
use App\Models\ThirdPartyCertificate;
use App\Models\WeightDistributionStatus;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CertificateScenario;

// Spec 021 (T038; contracts §8 y §1 fila `third_party`; FR-026, FR-027;
// research R3; Clarification 4): la transportadora de un descargue EXTERNAL
// sube el certificado del gestor externo; el generador (y su matriz) y el
// Subgestor lo consultan.

beforeEach(function () {
    Notification::fake();
    Storage::fake();
    $this->s = CertificateScenario::make($this);
    // G1, recepción EXTERNAL de S (transportadora y Subgestor) en la planta del gestor externo E.
    $this->external = $this->s->externalCase();
    $this->request = $this->external['request'];
});

/**
 * Archivo REAL (no el fake de Laravel, que deduce el tipo del nombre): así
 * `mimes`/`mimetypes` miran el contenido con fileinfo.
 */
function cer21ThirdPartyFile(string $name, string $content): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'tpc');
    file_put_contents($path, $content);

    return new UploadedFile($path, $name, null, null, true);
}

function cer21ThirdPartyPdf(string $name = 'certificado-tercero.pdf'): UploadedFile
{
    return cer21ThirdPartyFile($name, "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");
}

function cer21Upload($test, $actor, $request, array $overrides = []): TestResponse
{
    return $test->actingAs($actor)->post("/api/admin/service-requests/{$request->uuid}/third-party-certificates", [
        'external_gestor_organization_id' => $test->s->externalGestor->id,
        'file' => cer21ThirdPartyPdf(),
        'external_certificate_number' => 'EXT-0042',
        'external_issued_on' => Carbon::now('America/Bogota')->subDay()->toDateString(),
        'external_gestor_name' => 'Incineradora Externa S.A.S.',
        ...$overrides,
    ], ['Accept' => 'application/json']);
}

function cer21ThirdParty($test, $actor, $request): TestResponse
{
    return $test->actingAs($actor)->getJson("/api/admin/service-requests/{$request->uuid}/third-party-certificates");
}

test('spec 021 FR-026: ADMINISTRADOR, OPERACIONES y LOGÍSTICA de la transportadora suben el PDF → 201', function () {
    $response = cer21Upload($this, $this->s->subgestorLogistics, $this->request)->assertCreated();
    $stored = ThirdPartyCertificate::query()->sole();

    expect($response->json('data.uuid'))->toBe($stored->uuid)
        ->and($response->json('data.external_gestor'))->toBe(['id' => $this->s->externalGestor->id, 'name' => $this->s->externalGestor->legal_name])
        ->and($response->json('data.external_certificate_number'))->toBe('EXT-0042')
        ->and($response->json('data.external_gestor_name'))->toBe('Incineradora Externa S.A.S.')
        ->and($response->json('data.is_current'))->toBeTrue()
        ->and($response->json('data.replacement_reason'))->toBeNull()
        ->and($response->json('data.permissions'))->toBe(['replace' => true, 'download' => true])
        ->and(array_keys($response->json('data')))->toEqualCanonicalizing([
            'uuid', 'external_gestor', 'external_certificate_number', 'external_issued_on', 'external_gestor_name', 'is_current',
            'replacement_reason', 'uploaded_by', 'created_at', 'permissions',
        ]);

    expect($stored->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($stored->generator_organization_id)->toBe($this->s->generator->id)
        ->and($stored->generator_branch_id)->toBe($this->s->branch->id)
        ->and($stored->uploaded_by)->toBe($this->s->subgestorLogistics->id);

    $file = File::query()->findOrFail($stored->file_id);
    expect($file->file_category)->toBe('THIRD_PARTY_CERTIFICATE')
        ->and($file->mime_type)->toBe('application/pdf')
        ->and($file->tenant_organization_id)->toBe($this->s->subgestor->id);
    Storage::disk($file->storage_provider)->assertExists($file->storage_path);

    $log = SecurityLog::query()->where('event_type', 'THIRD_PARTY_CERTIFICATE_UPLOADED')->sole();
    expect($log->metadata['third_party_certificate_id'])->toBe($stored->id);

    foreach ([$this->s->subgestorAdmin, $this->s->subgestorOperations] as $actor) {
        cer21Upload($this, $actor, $this->request, ['replacement_reason' => 'Corrección del número.'])->assertCreated();
    }
});

test('spec 021 FR-026: sin rol de carga, generador, staff → 403; ajena o sin relación → 404', function () {
    cer21Upload($this, $this->s->subgestorDriver, $this->request)->assertForbidden();
    cer21Upload($this, $this->s->generatorAdmin, $this->request)->assertForbidden();
    cer21Upload($this, $this->s->staff, $this->request)->assertForbidden();

    cer21Upload($this, $this->s->strangerAdmin, $this->request)->assertNotFound();
    cer21Upload($this, $this->s->gestorAdmin, $this->request)->assertNotFound();
    cer21Upload($this, $this->s->carrierAdmin, $this->request)->assertNotFound();
    $this->actingAs($this->s->subgestorAdmin)->post('/api/admin/service-requests/no-es-uuid/third-party-certificates', [
        'external_gestor_organization_id' => $this->s->externalGestor->id,
        'file' => cer21ThirdPartyPdf(),
        'external_certificate_number' => 'EXT-1',
        'external_issued_on' => Carbon::now('America/Bogota')->toDateString(),
        'external_gestor_name' => 'Externo',
    ], ['Accept' => 'application/json'])->assertNotFound();

    expect(ThirdPartyCertificate::query()->count())->toBe(0);
});

test('spec 021 R3: NOT_EXTERNAL si la solicitud no tiene residuos en recepciones EXTERNAL de ese gestor y esa transportadora', function () {
    // T transportó el caso directo a una planta en plataforma.
    cer21Upload($this, $this->s->carrierAdmin, $this->s->direct['request'], ['external_gestor_organization_id' => $this->s->gestor->id])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_EXTERNAL');

    // S, sobre la solicitud externa, pero con otro gestor.
    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['external_gestor_organization_id' => $this->s->gestor->id])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_EXTERNAL');
});

test('spec 021 FR-026: NOT_READY si la distribución del descargue externo no está confirmada', function () {
    DB::table('weight_distributions')->where('id', $this->external['distribution']->id)->update([
        'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::ANNULLED),
        'annulled_at' => now(),
        'annulled_by_user_id' => $this->s->subgestorAdmin->id,
        'annulment_reason' => 'Error de reparto',
        'version' => $this->external['distribution']->version + 1,
        'updated_at' => now(),
    ]);

    cer21Upload($this, $this->s->subgestorAdmin, $this->request)->assertUnprocessable()->assertJsonPath('code', 'NOT_READY');
});

test('spec 021 FR-027: reemplazar exige motivo (REASON_REQUIRED) y conserva el anterior en el historial', function () {
    cer21Upload($this, $this->s->subgestorAdmin, $this->request)->assertCreated();
    $first = ThirdPartyCertificate::query()->sole();

    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['external_certificate_number' => 'EXT-0043'])
        ->assertUnprocessable()->assertJsonPath('code', 'REASON_REQUIRED');

    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['external_certificate_number' => 'EXT-0043', 'replacement_reason' => 'El gestor externo corrigió el número.'])
        ->assertCreated()
        ->assertJsonPath('data.is_current', true)
        ->assertJsonPath('data.replacement_reason', 'El gestor externo corrigió el número.');

    $second = ThirdPartyCertificate::query()->where('is_current', true)->sole();
    expect($first->fresh()->is_current)->toBeFalse()
        ->and($second->replaces_id)->toBe($first->id)
        ->and(ThirdPartyCertificate::query()->count())->toBe(2);

    $list = cer21ThirdParty($this, $this->s->subgestorAdmin, $this->request)->assertOk();
    expect(collect($list->json('data'))->pluck('uuid')->all())->toBe([$second->uuid, $first->uuid])
        ->and($list->json('data.1.is_current'))->toBeFalse()
        ->and($list->json('data.1.permissions.replace'))->toBeFalse();

    $log = SecurityLog::query()->where('event_type', 'THIRD_PARTY_CERTIFICATE_REPLACED')->sole();
    expect($log->metadata['replaces_id'])->toBe($first->id)
        ->and(json_encode($log->metadata))->not->toContain('corrigió');
});

test('spec 021 FR-026: archivo no PDF, de más de 10 MB, fecha futura o datos faltantes → 422', function () {
    $png = cer21ThirdPartyFile('foto.pdf', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['file' => $png])->assertUnprocessable()->assertJsonValidationErrors(['file']);

    $big = cer21ThirdPartyFile('grande.pdf', "%PDF-1.4\n".str_repeat('0', 10 * 1024 * 1024));
    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['file' => $big])->assertUnprocessable()->assertJsonValidationErrors(['file']);

    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['external_issued_on' => Carbon::now('America/Bogota')->addDay()->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors(['external_issued_on']);

    cer21Upload($this, $this->s->subgestorAdmin, $this->request, ['external_certificate_number' => '', 'external_gestor_name' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors(['external_certificate_number', 'external_gestor_name']);

    expect(ThirdPartyCertificate::query()->count())->toBe(0)
        ->and(File::query()->where('file_category', 'THIRD_PARTY_CERTIFICATE')->count())->toBe(0);
});

test('spec 021 FR-026: lo ven el generador, su matriz y el Subgestor, en solo lectura salvo la transportadora; ajena → 404', function () {
    cer21Upload($this, $this->s->subgestorAdmin, $this->request)->assertCreated();
    $uuid = ThirdPartyCertificate::query()->value('uuid');

    foreach ([$this->s->generatorAdmin, $this->s->generatorOperations, $this->s->parentAdmin] as $actor) {
        cer21ThirdParty($this, $actor, $this->request)->assertOk()
            ->assertJsonPath('data.0.uuid', $uuid)
            ->assertJsonPath('data.0.permissions', ['replace' => false, 'download' => true]);
    }

    cer21ThirdParty($this, $this->s->subgestorAdmin, $this->request)->assertOk()->assertJsonPath('data.0.permissions.replace', true);
    cer21ThirdParty($this, $this->s->staff, $this->request)->assertOk()->assertJsonPath('data.0.permissions.replace', false);

    foreach ([$this->s->strangerAdmin, $this->s->gestorAdmin, $this->s->carrierAdmin, $this->s->generator2Admin] as $actor) {
        cer21ThirdParty($this, $actor, $this->request)->assertNotFound();
        $this->actingAs($actor)->get("/api/admin/third-party-certificates/{$uuid}/file")->assertNotFound();
    }

    cer21ThirdParty($this, $this->s->gestorDriver, $this->request)->assertForbidden();
});

test('spec 021 FR-026: la descarga devuelve el PDF como adjunto y queda registrada', function () {
    cer21Upload($this, $this->s->subgestorAdmin, $this->request)->assertCreated();
    $certificate = ThirdPartyCertificate::query()->sole();

    $response = $this->actingAs($this->s->generatorAdmin)->get("/api/admin/third-party-certificates/{$certificate->uuid}/file")->assertOk();

    expect($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->streamedContent())->toStartWith('%PDF-');

    $log = SecurityLog::query()->where('event_type', 'THIRD_PARTY_CERTIFICATE_DOWNLOADED')->sole();
    expect($log->metadata['third_party_certificate_id'])->toBe($certificate->id)
        ->and($log->user_id)->toBe($this->s->generatorAdmin->id);

    $this->actingAs($this->s->generatorAdmin)->get('/api/admin/third-party-certificates/no-es-uuid/file')->assertNotFound();
});

test('spec 021 contracts §1: pestaña third_party de la transportadora y del generador', function () {
    $carrier = $this->actingAs($this->s->subgestorAdmin)->getJson('/api/admin/certificates?tab=third_party')->assertOk();

    expect($carrier->json('meta.perspectives'))->toBe(['SUBGESTOR', 'TRANSPORTER'])
        ->and($carrier->json('meta.counts.third_party'))->toBe(1)
        ->and($carrier->json('data'))->toBe([[
            'service_request' => ['id' => $this->request->id, 'uuid' => $this->request->uuid, 'code' => $this->request->request_code],
            'generator' => ['id' => $this->s->generator->id, 'name' => $this->s->generator->legal_name],
            'branch' => ['id' => $this->s->branch->id, 'name' => $this->s->branch->name],
            'external_gestors' => [['id' => $this->s->externalGestor->id, 'name' => $this->s->externalGestor->legal_name, 'has_current_certificate' => false]],
            'last_uploaded_at' => null,
            'can_upload' => true,
        ]]);

    // El generador no ve la fila hasta que haya un certificado del tercero subido.
    expect($this->actingAs($this->s->generatorAdmin)->getJson('/api/admin/certificates?tab=third_party')->json('data'))->toBe([]);

    cer21Upload($this, $this->s->subgestorAdmin, $this->request)->assertCreated();
    $uploadedAt = ThirdPartyCertificate::query()->value('created_at');

    $after = $this->actingAs($this->s->subgestorAdmin)->getJson('/api/admin/certificates?tab=third_party')->assertOk();
    expect($after->json('data.0.external_gestors.0.has_current_certificate'))->toBeTrue()
        ->and($after->json('data.0.last_uploaded_at'))->toBe($uploadedAt->toIso8601ZuluString());

    foreach ([$this->s->generatorAdmin, $this->s->parentAdmin] as $actor) {
        $generator = $this->actingAs($actor)->getJson('/api/admin/certificates?tab=third_party')->assertOk();
        expect($generator->json('meta.counts.third_party'))->toBe(1)
            ->and($generator->json('data.0.service_request.uuid'))->toBe($this->request->uuid)
            ->and($generator->json('data.0.external_gestors.0.has_current_certificate'))->toBeTrue()
            ->and($generator->json('data.0.can_upload'))->toBeFalse();
    }

    // Filtros de la bandeja y ajenos.
    expect($this->actingAs($this->s->subgestorAdmin)->getJson('/api/admin/certificates?tab=third_party&generator_id='.$this->s->generator2->id)->json('data'))->toBe([])
        ->and($this->actingAs($this->s->strangerAdmin)->getJson('/api/admin/certificates?tab=third_party')->json('data'))->toBe([])
        ->and($this->actingAs($this->s->carrierAdmin)->getJson('/api/admin/certificates?tab=third_party')->json('data'))->toBe([]);
});
