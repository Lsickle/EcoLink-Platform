<?php

use App\Events\CertificateCorrectionRequested;
use App\Http\Resources\CertificateResource;
use App\Jobs\WriteInboxNotifications;
use App\Listeners\NotifyCertificateCorrectionRequested;
use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\CertificateSignature;
use App\Models\File;
use App\Models\SecurityLog;
use App\Notifications\CertificateCorrectionRequestedNotification;
use App\Services\Certificates\CertificatePdfRenderer;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use App\Services\PdfWatermark;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 029, arreglos de la revisión de seguridad y del code-review
// (Clarifications 14 y 15; M1, M2, B1 a B8, I1, I2).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake('local');
    $this->s = CertificateScenario::make($this);
    $this->certificate = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    $this->director = actorWithSeededRoles(['DIRECCION_PLANTA'], $this->s->gestor->id);
    $this->sign = fn ($actor, string $slot, array $overrides = []) => $this->actingAs($actor)->postJson("/api/admin/certificates/{$this->certificate->uuid}/issue", [
        'expected_version' => $this->certificate->fresh()->version,
        'slot' => $slot,
        'signature' => ManifestLoadScenario::signaturePng(),
        // N1: la huella del detalle es obligatoria.
        'content_hash' => CertificateService::draftContentHash($this->certificate->fresh()),
        ...$overrides,
    ]);
});

test('spec 029 Clarification 14 (M1): la huella firmada incluye las fechas y métodos que tomaría la asignación', function () {
    $before = CertificateService::draftContentHash($this->certificate->fresh());
    TreatmentScenario::treatCertificate($this->certificate);

    expect(CertificateService::draftContentHash($this->certificate->fresh()))->not->toBe($before);
});

test('spec 029 Clarification 14 (M1): se firma, se registra un tratamiento nuevo y la última firma se rechaza con SIGNED_CONTENT_CHANGED', function () {
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();
    $earlier = CertificateSignature::query()->orderBy('id')->pluck('id')->all();

    // Un tratamiento nuevo cambia las fechas y el método que se imprimirían.
    TreatmentScenario::treatCertificate($this->certificate);
    $version = $this->certificate->fresh()->version;

    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertConflict()->assertJsonPath('code', 'SIGNED_CONTENT_CHANGED');

    $draft = $this->certificate->fresh();
    $discarded = SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNATURES_DISCARDED')->sole()->metadata;
    expect($draft->isDraft())->toBeTrue()
        ->and($draft->version)->toBeGreaterThan($version)
        ->and(CertificateSignature::query()->count())->toBe(0)
        ->and($discarded)->toMatchArray(['certificate_id' => $draft->id, 'slots' => ['LOGISTICS', 'OPERATIONS'], 'reason' => 'SIGNED_CONTENT_CHANGED'])
        ->and(collect($discarded['signature_ids'])->sort()->values()->all())->toBe($earlier)
        // B2: el rechazo queda registrado aunque la transacción se revierta.
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGN_REJECTED')->sole()->metadata)->toMatchArray(['certificate_id' => $draft->id, 'slot' => 'PLANT_DIRECTION', 'code' => 'SIGNED_CONTENT_CHANGED']);

    // Hay que volver a firmar las tres: con lo tratado ya visible, emite.
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();
    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertOk()->assertJsonPath('data.status.code', 'ISSUED');
});

test('spec 029 Clarification 15 (M2): nombre y documento salen de la persona del usuario; los del cuerpo se ignoran', function () {
    $person = $this->s->gestorOperations->person;
    $person->update(['first_name' => 'Olga', 'last_name' => 'Operaciones', 'document_type' => 'CE', 'document_number' => '5550001']);

    $response = ($this->sign)($this->s->gestorOperations, 'OPERATIONS', ['signer_name' => 'Otra persona', 'signer_document_type' => 'CC', 'signer_document_number' => '1'])->assertOk();

    expect(CertificateSignature::query()->sole()->only(['signer_name', 'signer_document_type', 'signer_document_number']))
        ->toBe(['signer_name' => 'Olga Operaciones', 'signer_document_type' => 'CE', 'signer_document_number' => '5550001'])
        ->and(collect($response->json('data.signatures'))->keyBy('slot')['OPERATIONS']['signer'])->toBe(['name' => 'Olga Operaciones', 'document' => 'CE 5550001']);
});

test('spec 029 Clarification 15 (M2): sin persona con documento, 422 SIGNER_IDENTITY_REQUIRED (y queda registrado)', function () {
    $user = $this->s->gestorOperations;
    $user->forceFill(['person_id' => null])->save();

    ($this->sign)($user->fresh(), 'OPERATIONS')->assertUnprocessable()->assertJsonPath('code', 'SIGNER_IDENTITY_REQUIRED')
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'complete su ficha'));

    expect(CertificateSignature::query()->count())->toBe(0)
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGN_REJECTED')->sole()->metadata)->toMatchArray(['slot' => 'OPERATIONS', 'code' => 'SIGNER_IDENTITY_REQUIRED']);
});

test('spec 029 code-review 4 (B1): firmar una casilla sube la versión; guardar con la vieja es CERTIFICATE_CHANGED; guardar no descarta firmas vigentes', function () {
    $old = $this->certificate->fresh()->version;
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();

    expect($this->certificate->fresh()->version)->toBe($old + 1);

    $this->actingAs($this->s->gestorAdmin)->putJson("/api/admin/certificates/{$this->certificate->uuid}", ['expected_version' => $old, 'items' => []])
        ->assertConflict()->assertJsonPath('code', 'CERTIFICATE_CHANGED');
    $this->actingAs($this->s->gestorAdmin)->putJson("/api/admin/certificates/{$this->certificate->uuid}", ['expected_version' => $old + 1, 'items' => []])->assertOk();

    expect(CertificateSignature::query()->pluck('slot')->all())->toBe(['OPERATIONS'])
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNATURES_DISCARDED')->count())->toBe(0);
});

test('spec 029 N2: un trazo que no se puede leer al emitir es 503 SIGNATURE_STORAGE_UNAVAILABLE y no descarta nada', function () {
    TreatmentScenario::treatCertificate($this->certificate);
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();

    $operations = CertificateSignature::query()->where('slot', 'OPERATIONS')->sole();
    $path = $operations->signatureFile->storage_path;
    $bytes = Storage::disk('manifests')->get($path);
    Storage::disk('manifests')->delete($path);

    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertStatus(503)->assertJsonPath('code', 'SIGNATURE_STORAGE_UNAVAILABLE');

    expect($this->certificate->fresh()->isDraft())->toBeTrue()
        ->and(CertificateSignature::query()->orderBy('slot')->pluck('slot')->all())->toBe(['LOGISTICS', 'OPERATIONS'])
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNATURES_DISCARDED')->count())->toBe(0)
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGN_REJECTED')->sole()->metadata)->toMatchArray(['code' => 'SIGNATURE_STORAGE_UNAVAILABLE']);

    // El almacenamiento vuelve: reintentar emite sin volver a firmar.
    Storage::disk('manifests')->put($path, $bytes);
    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertOk()->assertJsonPath('data.status.code', 'ISSUED');
});

test('spec 029 code-review 5 (B4): un trazo alterado (sha256 distinto) tampoco se incrusta', function () {
    TreatmentScenario::treatCertificate($this->certificate);
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();

    $logistics = CertificateSignature::query()->where('slot', 'LOGISTICS')->sole();
    Storage::disk('manifests')->put($logistics->signatureFile->storage_path, base64_decode(substr(ManifestLoadScenario::signaturePng(), strlen('data:image/png;base64,'))).'x');

    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertUnprocessable()->assertJsonPath('code', 'SIGNATURE_TRACE_INVALID');
    expect(CertificateSignature::query()->pluck('slot')->all())->toBe(['OPERATIONS'])
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNATURES_DISCARDED')->sole()->metadata)->toMatchArray(['slots' => ['LOGISTICS'], 'signature_ids' => [$logistics->id], 'reason' => 'SIGNATURE_TRACE_INVALID']);

    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();
    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertOk()->assertJsonPath('data.status.code', 'ISSUED');
});

test('spec 029 B5: el trigger no deja emitir un certificado del formato nuevo sin las tres firmas', function () {
    TreatmentScenario::treatCertificate($this->certificate);
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    $file = File::factory()->create();

    expect(fn () => DB::transaction(fn () => DB::table('certificates')->where('id', $this->certificate->id)->update([
        'issued_at' => now(), 'certificate_code' => 'CER-2099-999999', 'retain_until' => now()->addYears(5),
        'pdf_file_id' => $file->id, 'verification_token_hash' => str_repeat('a', 64), 'delivery_status' => Certificate::DELIVERY_AVAILABLE,
    ])))->toThrow(QueryException::class, 'tres firmas');

    // N4: también con un firmante único en la fila (el formato anterior a la 029).
    expect(fn () => DB::transaction(fn () => DB::table('certificates')->where('id', $this->certificate->id)->update([
        'issued_at' => now(), 'certificate_code' => 'CER-2099-999998', 'retain_until' => now()->addYears(5),
        'pdf_file_id' => $file->id, 'verification_token_hash' => str_repeat('b', 64), 'delivery_status' => Certificate::DELIVERY_AVAILABLE,
        'signer_name' => 'Firmante único', 'signer_document_type' => 'CC', 'signer_document_number' => '1',
    ])))->toThrow(QueryException::class, 'tres firmas');
});

test('spec 029 code-review 7: signed_slots de la bandeja usa el filtro de huella del detalle', function () {
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();

    $row = fn () => collect($this->actingAs($this->s->gestorAdmin)->getJson('/api/admin/certificates?tab=drafts')->assertOk()->json('data'))->firstWhere('uuid', $this->certificate->uuid);
    expect($row()['signed_slots'])->toBe(['OPERATIONS']);

    TreatmentScenario::treatCertificate($this->certificate);
    expect($row()['signed_slots'])->toBe([]);
});

test('spec 029 code-review 10: CertificateSignature tiene factory', function () {
    $signature = CertificateSignature::factory()->create(['certificate_id' => $this->certificate->id, 'slot' => CertificateSignature::LOGISTICS]);

    expect($signature->certificate->is($this->certificate))->toBeTrue()
        ->and($signature->signed_content_hash)->toMatch('/^[0-9a-f]{64}$/');
});

test('spec 029 B3: descartar un borrador por la anulación de su distribución registra sus casillas y firmas', function () {
    $chain = app(CertificateReadiness::class)->evaluate($this->s->chain['request']->id, $this->s->gestor->id)['certificate'];
    CertificateService::sign($chain, $this->s->gestorOperations, ['expected_version' => $chain->version, 'slot' => 'OPERATIONS', 'signature' => ManifestLoadScenario::signaturePng(), 'content_hash' => CertificateService::draftContentHash($chain)]);
    $signatureId = CertificateSignature::query()->where('certificate_id', $chain->id)->sole()->id;
    $distribution = $this->s->chain['distribution']->fresh();

    $this->actingAs($this->s->subgestorOperations)->postJson("/api/admin/weight-distributions/{$distribution->uuid}/annul", [
        'expected_version' => $distribution->version, 'reason' => 'Error de reparto entre sedes.',
    ])->assertOk();

    expect(SecurityLog::query()->where('event_type', 'CERTIFICATE_DRAFT_DISCARDED')->sole()->metadata)
        ->toMatchArray(['certificate_id' => $chain->id, 'slots' => ['OPERATIONS'], 'signature_ids' => [$signatureId]]);
});

test('spec 029 B7: un logo demasiado grande no se decodifica; sale la razón social', function () {
    $image = imagecreatetruecolor(CertificatePdfRenderer::LOGO_MAX_DIMENSION_PX + 1, 10);
    ob_start();
    imagepng($image);
    Storage::disk('local')->put('logos/grande.png', (string) ob_get_clean());
    $file = File::factory()->create(['mime_type' => 'image/png', 'storage_provider' => 'local', 'storage_path' => 'logos/grande.png', 'file_extension' => 'png']);
    DB::table('organizations')->where('id', $this->s->gestor->id)->update(['logo_file_id' => $file->id]);

    expect(CertificatePdfRenderer::gestorLogoDataUri($this->s->gestor->id))->toBeNull();

    Storage::disk('local')->put('logos/grande.png', str_repeat('x', CertificatePdfRenderer::LOGO_MAX_BYTES + 1));
    expect(CertificatePdfRenderer::gestorLogoDataUri($this->s->gestor->id))->toBeNull();
});

test('spec 029 code-review 3: la marca de agua del certificado es apaisada; la de los PDF verticales no cambia', function () {
    $landscape = PdfWatermark::render(279.4, 215.9);
    $portrait = PdfWatermark::render();

    expect(imagesx(imagecreatefromstring($landscape)))->toBeGreaterThan(imagesy(imagecreatefromstring($landscape)))
        ->and(imagesx(imagecreatefromstring($portrait)))->toBeLessThan(imagesy(imagecreatefromstring($portrait)))
        ->and(view('pdf.partials.watermark', ['marginTop' => '26mm', 'marginLeft' => '14mm', 'pageWidth' => '279.4mm', 'pageHeight' => '215.9mm'])->render())->toContain('width: 279.4mm; height: 215.9mm')
        ->and(view('pdf.partials.watermark', ['marginTop' => '28mm', 'marginLeft' => '14mm'])->render())->toContain('width: 215.9mm; height: 279.4mm')
        ->and(file_get_contents(resource_path('views/pdf/certificate.blade.php')))->toContain('\'pageWidth\' => $portrait ? \'215.9mm\' : \'279.4mm\'');
});

test('spec 029 I2: el aviso de corrección pedida llega también a quien solo puede firmar', function () {
    $certificate = Certificate::factory()->issued()->create(['gestor_organization_id' => $this->s->gestor->id, 'tenant_organization_id' => $this->s->gestor->id]);
    $certificate->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    $event = CertificateDeliveryEvent::query()->create([
        'certificate_id' => $certificate->id, 'event_type' => CertificateDeliveryEvent::CORRECTION_REQUESTED,
        'user_id' => $this->s->gestorAdmin->id, 'organization_id' => $this->s->gestor->id, 'note' => 'x',
    ]);

    (new NotifyCertificateCorrectionRequested)->handle(new CertificateCorrectionRequested($certificate->id, $this->s->gestor->id, 'certificates.manage', $event->id));

    expect($this->director->hasPermission('certificates.manage'))->toBeFalse();
    Notification::assertSentTo($this->director, CertificateCorrectionRequestedNotification::class);
    Notification::assertSentToTimes($this->s->gestorAdmin, CertificateCorrectionRequestedNotification::class, 1);
});

test('spec 029 Clarification 14: el detalle del borrador expone content_hash (huella vigente); el emitido no', function () {
    $hash = $this->actingAs($this->s->gestorOperations)->getJson("/api/admin/certificates/{$this->certificate->uuid}")->assertOk()->json('data.content_hash');

    expect($hash)->toBe(CertificateService::draftContentHash($this->certificate->fresh()));

    TreatmentScenario::treatCertificate($this->certificate);
    $after = $this->actingAs($this->s->gestorOperations)->getJson("/api/admin/certificates/{$this->certificate->uuid}")->assertOk()->json('data.content_hash');
    expect($after)->not->toBe($hash);

    $issued = Certificate::factory()->issued()->create(['gestor_organization_id' => $this->s->gestor->id, 'tenant_organization_id' => $this->s->gestor->id]);
    expect((new CertificateResource($issued->fresh(CertificateResource::RELATIONS)))->resolve(request())['content_hash'])->toBeNull();
});

test('spec 029 Clarification 14: cada firma envía content_hash; si no es la vigente, 409 SIGNED_CONTENT_CHANGED sin guardar nada (cualquier casilla)', function () {
    $seen = $this->actingAs($this->s->gestorOperations)->getJson("/api/admin/certificates/{$this->certificate->uuid}")->json('data.content_hash');
    $version = $this->certificate->fresh()->version;

    // Se registra un tratamiento después de que el firmante cargó el borrador.
    TreatmentScenario::treatCertificate($this->certificate);

    ($this->sign)($this->s->gestorOperations, 'OPERATIONS', ['content_hash' => $seen])->assertConflict()->assertJsonPath('code', 'SIGNED_CONTENT_CHANGED');

    expect(CertificateSignature::query()->count())->toBe(0)
        ->and($this->certificate->fresh()->version)->toBe($version)
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGN_REJECTED')->sole()->metadata)->toMatchArray(['slot' => 'OPERATIONS', 'code' => 'SIGNED_CONTENT_CHANGED']);

    // Con la huella vigente, firma.
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS', ['content_hash' => CertificateService::draftContentHash($this->certificate->fresh())])->assertOk();
    expect(CertificateSignature::query()->pluck('slot')->all())->toBe(['OPERATIONS']);
});

test('spec 029 N1: content_hash es obligatorio y es una huella sha256', function () {
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS', ['content_hash' => 'x'])->assertUnprocessable()->assertJsonValidationErrors(['content_hash']);
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS', ['content_hash' => null])->assertUnprocessable()->assertJsonValidationErrors(['content_hash']);
    $body = ['expected_version' => $this->certificate->fresh()->version, 'slot' => 'OPERATIONS', 'signature' => ManifestLoadScenario::signaturePng()];
    $this->actingAs($this->s->gestorOperations)->postJson("/api/admin/certificates/{$this->certificate->uuid}/issue", $body)->assertUnprocessable()->assertJsonValidationErrors(['content_hash']);
    expect(CertificateSignature::query()->count())->toBe(0);

    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    expect(CertificateSignature::query()->sole()->signed_content_hash)->toBe(CertificateService::draftContentHash($this->certificate->fresh()));
});

test('spec 029 N1: el ayudante interno issue() calcula la huella por dentro', function () {
    TreatmentScenario::treatCertificate($this->certificate);

    $issued = CertificateService::issue($this->certificate->fresh(), $this->s->gestorAdmin, ['expected_version' => $this->certificate->fresh()->version, 'signature' => ManifestLoadScenario::signaturePng()]);

    expect($issued->isIssued())->toBeTrue();
});

test('spec 029 avisos repetidos: quien tiene varios permisos recibe la corrección pedida una sola vez (bandeja y correo)', function () {
    $this->seed(NotificationEventSeeder::class);
    Queue::fake();
    $certificate = Certificate::factory()->issued()->create(['gestor_organization_id' => $this->s->gestor->id, 'tenant_organization_id' => $this->s->gestor->id]);
    $certificate->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    $event = CertificateDeliveryEvent::query()->create([
        'certificate_id' => $certificate->id, 'event_type' => CertificateDeliveryEvent::CORRECTION_REQUESTED,
        'user_id' => $this->s->gestorAdmin->id, 'organization_id' => $this->s->gestor->id, 'note' => 'x',
    ]);

    (new NotifyCertificateCorrectionRequested)->handle(new CertificateCorrectionRequested($certificate->id, $this->s->gestor->id, 'certificates.manage', $event->id));

    $inbox = collect(Queue::pushed(WriteInboxNotifications::class))
        ->flatMap(fn ($job) => collect($job->recipients)->map(fn (array $recipient) => [$recipient['user_id'], $job->permissionCode]));
    $byUser = $inbox->groupBy(0);

    expect($byUser->get($this->s->gestorAdmin->id))->toHaveCount(1)
        ->and($byUser->get($this->s->gestorAdmin->id)[0][1])->toBe('certificates.manage')
        ->and($byUser->get($this->director->id))->toHaveCount(1)
        ->and($byUser->get($this->director->id)[0][1])->toBe('certificates.sign_plant_direction')
        ->and($byUser->every(fn ($rows) => count($rows) === 1))->toBeTrue();
    Notification::assertSentToTimes($this->s->gestorAdmin, CertificateCorrectionRequestedNotification::class, 1);
});
