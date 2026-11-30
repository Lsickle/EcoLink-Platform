<?php

use App\Models\Certificate;
use App\Models\CertificateItem;
use App\Models\CertificateSignature;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Services\Certificates\CertificatePdfRenderer;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 029 (T003; US1; FR-002 a FR-005, FR-011; Clarifications 1 a 4): tres
// casillas de firma; la última emite.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $this->certificate = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    $this->director = actorWithSeededRoles(['DIRECCION_PLANTA'], $this->s->gestor->id);
    // Clarification 15: el firmante es la persona del usuario.
    $this->s->gestorOperations->person->update(['first_name' => 'Firmante', 'last_name' => 'OPERATIONS', 'document_type' => 'CC', 'document_number' => '10203040']);
    $this->sign = fn ($actor, string $slot, array $overrides = []) => $this->actingAs($actor)->postJson("/api/admin/certificates/{$this->certificate->uuid}/issue", [
        'expected_version' => $this->certificate->fresh()->version,
        'slot' => $slot,
        'signature' => ManifestLoadScenario::signaturePng(),
        'content_hash' => CertificateService::draftContentHash($this->certificate->fresh()),
        ...$overrides,
    ]);
});

test('spec 029 FR-003 FR-004 US1-1: una firma queda registrada y el borrador dice las casillas que faltan', function () {
    $response = ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    $signatures = collect($response->json('data.signatures'))->keyBy('slot');

    expect($response->json('data.status.code'))->toBe('DRAFT')
        ->and($response->json('data.certificate_code'))->toBeNull()
        ->and($signatures->keys()->all())->toBe(['OPERATIONS', 'PLANT_DIRECTION', 'LOGISTICS'])
        ->and($signatures['OPERATIONS'])->toMatchArray(['label' => 'Operaciones', 'signed' => true, 'signer' => ['name' => 'Firmante OPERATIONS', 'document' => 'CC 10203040'], 'can_sign' => false])
        ->and($signatures['OPERATIONS']['signed_at'])->not->toBeNull()
        ->and($signatures['PLANT_DIRECTION'])->toMatchArray(['label' => 'Dirección de planta', 'signed' => false, 'signer' => null, 'signed_at' => null, 'can_sign' => false])
        ->and($signatures['LOGISTICS']['signed'])->toBeFalse();

    $row = CertificateSignature::query()->sole();
    expect($row->only(['slot', 'user_id', 'signer_document_number']))->toBe(['slot' => 'OPERATIONS', 'user_id' => $this->s->gestorOperations->id, 'signer_document_number' => '10203040'])
        ->and($row->signed_content_hash)->toMatch('/^[0-9a-f]{64}$/')
        ->and($row->signature_file_id)->not->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNED')->sole()->metadata)->toMatchArray(['certificate_id' => $this->certificate->id, 'slot' => 'OPERATIONS']);

    // El detalle dice a cada quien qué puede firmar.
    $forDirector = collect($this->actingAs($this->director)->getJson("/api/admin/certificates/{$this->certificate->uuid}")->assertOk()->json('data.signatures'))->keyBy('slot');
    expect($forDirector['PLANT_DIRECTION']['can_sign'])->toBeTrue()
        ->and($forDirector['LOGISTICS']['can_sign'])->toBeFalse();
});

test('spec 029 FR-005 US1-2: la tercera firma emite con número, PDF y las tres firmas', function () {
    TreatmentScenario::treatCertificate($this->certificate);

    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk()->assertJsonPath('data.status.code', 'DRAFT');
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk()->assertJsonPath('data.status.code', 'DRAFT');
    $response = ($this->sign)($this->director, 'PLANT_DIRECTION')->assertOk();
    $issued = $this->certificate->fresh();

    expect($response->json('data.status.code'))->toBe('ISSUED')
        ->and($response->json('data.certificate_code'))->toMatch('/^CER-\d{4}-000001$/')
        ->and(collect($response->json('data.signatures'))->pluck('signed')->all())->toBe([true, true, true])
        ->and(collect($response->json('data.signatures'))->pluck('can_sign')->all())->toBe([false, false, false])
        ->and($issued->pdf_file_id)->not->toBeNull()
        ->and($issued->expires_at)->toBeNull()
        ->and($issued->retain_until->toIso8601String())->toBe($issued->issued_at->copy()->addYears(5)->toIso8601String())
        ->and(CertificateSignature::query()->where('certificate_id', $issued->id)->count())->toBe(3)
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNED')->count())->toBe(3)
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_ISSUED')->count())->toBe(1);
});

test('spec 029 Clarification 3 US1-3: quien tiene los permisos de dos casillas firma ambas', function () {
    ($this->sign)($this->s->gestorAdmin, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorAdmin, 'LOGISTICS')->assertOk()->assertJsonPath('data.status.code', 'DRAFT');

    expect(CertificateSignature::query()->where('user_id', $this->s->gestorAdmin->id)->pluck('slot')->sort()->values()->all())->toBe(['LOGISTICS', 'OPERATIONS']);
});

test('spec 029 FR-002 US1-4 US1-5: sin el permiso de la casilla, 403; casilla ya firmada, 422 SLOT_ALREADY_SIGNED', function () {
    ($this->sign)($this->s->gestorTechnician, 'OPERATIONS')->assertForbidden();
    ($this->sign)($this->s->gestorOperations, 'LOGISTICS')->assertForbidden();
    ($this->sign)($this->s->staff, 'OPERATIONS')->assertForbidden();
    ($this->sign)($this->s->strangerAdmin, 'OPERATIONS')->assertNotFound();

    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorAdmin, 'OPERATIONS')->assertUnprocessable()->assertJsonPath('code', 'SLOT_ALREADY_SIGNED');

    ($this->sign)($this->s->gestorAdmin, 'TECHNICAL')->assertUnprocessable()->assertJsonValidationErrors(['slot']);
    ($this->sign)($this->s->gestorAdmin, 'LOGISTICS', ['slot' => null])->assertUnprocessable()->assertJsonValidationErrors(['slot']);
    expect(CertificateSignature::query()->count())->toBe(1);
});

test('spec 029 FR-004 US1-6: si el contenido del borrador cambia, las firmas parciales se descartan', function () {
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();

    // Guardar el borrador sin cambiar el contenido conserva la firma (code-review 4, B1).
    $this->actingAs($this->s->gestorAdmin)->putJson("/api/admin/certificates/{$this->certificate->uuid}", ['expected_version' => $this->certificate->fresh()->version, 'items' => []])->assertOk();
    expect(CertificateSignature::query()->pluck('slot')->all())->toBe(['OPERATIONS']);

    // Un cambio del contenido por otra vía: la firma firmada sobre el contenido viejo ya no cuenta.
    CertificateItem::query()->where('certificate_id', $this->certificate->id)->orderBy('id')->firstOrFail()->forceFill(['quantity_kg' => '1.000'])->save();
    $response = ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();

    expect(collect($response->json('data.signatures'))->keyBy('slot')['OPERATIONS']['signed'])->toBeFalse()
        ->and(CertificateSignature::query()->pluck('slot')->all())->toBe(['LOGISTICS'])
        ->and(SecurityLog::query()->where('event_type', 'CERTIFICATE_SIGNATURES_DISCARDED')->sole()->metadata)->toMatchArray(['certificate_id' => $this->certificate->id, 'slots' => ['OPERATIONS'], 'reason' => 'CONTENT_CHANGED']);

    // Descartar el borrador: sus firmas caen con él.
    $this->certificate->delete();
    expect(CertificateSignature::query()->count())->toBe(0);
});

test('spec 029 FR-005 US1-7: si la emisión falla en la última firma, las anteriores se conservan', function () {
    TreatmentScenario::treatCertificate($this->certificate);
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();

    // El PDF falla al emitir: se revierte solo la tercera firma.
    $this->partialMock(CertificatePdfRenderer::class, fn ($mock) => $mock->shouldReceive('render')->andThrow(new RuntimeException('dompdf')));
    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertServerError();

    expect($this->certificate->fresh()->isDraft())->toBeTrue()
        ->and(CertificateSignature::query()->pluck('slot')->sort()->values()->all())->toBe(['LOGISTICS', 'OPERATIONS']);
});

test('spec 029 FR-005 US1-7 Clarification 14: sin lo tratado, la última firma responde TREATMENT_PENDING y las anteriores siguen', function () {
    ($this->sign)($this->s->gestorOperations, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorLogistics, 'LOGISTICS')->assertOk();

    ($this->sign)($this->director, 'PLANT_DIRECTION')->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_PENDING');

    expect($this->certificate->fresh()->isDraft())->toBeTrue()
        ->and(CertificateSignature::query()->pluck('slot')->sort()->values()->all())->toBe(['LOGISTICS', 'OPERATIONS']);
});

test('spec 029 Clarification 11: un rol propio de la organización con el permiso de una casilla la firma (sin roles del motor)', function () {
    $role = Role::factory()->create(['tenant_organization_id' => $this->s->gestor->id]);
    foreach (['certificates.read', 'certificates.sign_operations'] as $code) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => Permission::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }
    $signer = User::factory()->create(['tenant_organization_id' => $this->s->gestor->id]);
    UserRole::query()->create(['user_id' => $signer->id, 'role_id' => $role->id, 'is_active' => true]);

    ($this->sign)($signer, 'OPERATIONS')->assertOk();
    ($this->sign)($signer, 'LOGISTICS')->assertForbidden();

    // Y si es la última casilla, emite (el motor no exige su rol).
    TreatmentScenario::treatCertificate($this->certificate);
    ($this->sign)($this->s->gestorAdmin, 'PLANT_DIRECTION')->assertOk();
    CertificateSignature::query()->where('slot', 'OPERATIONS')->delete();
    ($this->sign)($this->s->gestorAdmin, 'LOGISTICS')->assertOk()->assertJsonPath('data.status.code', 'DRAFT');
    ($this->sign)($signer, 'OPERATIONS')->assertOk()->assertJsonPath('data.status.code', 'ISSUED');
});

test('spec 029 SC-001: ningún certificado se emite con menos de tres firmas', function () {
    TreatmentScenario::treatCertificate($this->certificate);
    ($this->sign)($this->s->gestorAdmin, 'OPERATIONS')->assertOk();
    ($this->sign)($this->s->gestorAdmin, 'PLANT_DIRECTION')->assertOk()->assertJsonPath('data.status.code', 'DRAFT');

    expect(Certificate::query()->whereNotNull('issued_at')->count())->toBe(0);
});

test('spec 029 Clarification 12: responde una corrección quien puede firmar (sin certificates.manage), del gestor emisor', function () {
    // Con Subgestor: la corrección la pide el Subgestor.
    $chain = app(CertificateReadiness::class)->evaluate($this->s->chain['request']->id, $this->s->gestor->id)['certificate'];
    TreatmentScenario::treatCertificate($chain);
    CertificateService::issue($chain->fresh(), $this->s->gestorAdmin, [
        'expected_version' => $chain->fresh()->version, 'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Ana', 'signer_document_type' => 'CC', 'signer_document_number' => '1',
    ]);
    $issued = $chain->fresh();
    $issued->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();

    expect($this->director->hasPermission('certificates.manage'))->toBeFalse();

    $this->actingAs($this->s->gestorTechnician)->postJson("/api/admin/certificates/{$issued->uuid}/answer-correction", ['expected_version' => $issued->fresh()->version, 'note' => 'x'])->assertForbidden();
    $this->actingAs($this->director)->postJson("/api/admin/certificates/{$issued->uuid}/answer-correction", ['expected_version' => $issued->fresh()->version, 'note' => 'Revisado'])->assertOk();
});
