<?php

use App\Models\Branch;
use App\Models\Certificate;
use App\Models\CertificateStatus;
use App\Models\File;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\ThirdPartyCertificate;
use App\Models\User;
use App\Models\UserRole;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Models\Workflow;
use App\Models\WorkflowTransitionRole;
use App\Policies\CertificatePolicy;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Database\Factories\CertificateSignatureFactory;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 021 (T042): correcciones de la revisión de seguridad del 2026-11-25
// (H1, H2, H4, H9, H10, H11 y la matriz que también es generadora).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake();
    $this->s = CertificateScenario::make($this);
});

function t042Draft(CertificateScenario $s, array $case): Certificate
{
    // Spec 025 (T014): ya no se le escriben fechas a mano. Se trata en
    // `t042Sign()`, al emitir: con tratamientos la distribución ya no se puede
    // anular (FR-013), y los tests de H1 anulan sobre un borrador sin tratar.
    return app(CertificateReadiness::class)->evaluate($case['request']->id, $s->gestor->id)['certificate'];
}

function t042IssueBody(Certificate $certificate): array
{
    return [
        'expected_version' => $certificate->fresh()->version,
        'content_hash' => CertificateService::draftContentHash($certificate->fresh()),
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ];
}

function t042Sign(CertificateScenario $s, Certificate $draft): Certificate
{
    // Spec 025 (T014, FR-011/FR-012): emitir exige los residuos tratados; las fechas y el
    // método salen de los tratamientos (antes se escribían a mano en el borrador).
    TreatmentScenario::treatCertificate($draft);

    // Spec 029: el ADMINISTRADOR firma las tres casillas (antes, el Técnico).
    return CertificateService::issue($draft->fresh(), $s->gestorAdmin, t042IssueBody($draft));
}

/** Anula por SQL directo (sin el servicio): con solo un borrador el trigger de ECO-441 la deja pasar. */
function t042AnnulBySql(WeightDistribution $distribution, User $actor): void
{
    DB::table('weight_distributions')->where('id', $distribution->id)->update([
        'weight_distribution_status_id' => WeightDistributionStatus::idFor(WeightDistributionStatus::ANNULLED),
        'version' => $distribution->fresh()->version + 1,
        'updated_at' => now(),
        'annulled_at' => now(),
        'annulled_by_user_id' => $actor->id,
        'annulment_reason' => 'Anulada por SQL directo.',
    ]);
}

/** Emite por SQL directo (sin el servicio), con lo mínimo que exigen los CHECK. */
function t042IssueBySql(Certificate $certificate): void
{
    $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    // Spec 029 (B5): el trigger exige las tres casillas firmadas.
    CertificateSignatureFactory::completeSlots($certificate->id);

    DB::table('certificates')->where('id', $certificate->id)->update([
        'certificate_status_id' => CertificateStatus::idFor(CertificateStatus::ISSUED),
        'certificate_code' => 'CER-2099-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'issued_at' => now(),
        'expires_at' => now()->addYears(5),
        'retain_until' => now()->addYears(5),
        'pdf_file_id' => File::factory()->create(['tenant_organization_id' => $certificate->gestor_organization_id])->id,
        'verification_token_hash' => hash('sha256', $token),
        'verification_token_encrypted' => Crypt::encryptString($token),
        'delivery_status' => Certificate::DELIVERY_PENDING_ENABLEMENT,
        'version' => $certificate->fresh()->version + 1,
        'updated_at' => now(),
    ]);
}

// --- H1: carreras que saltan ECO-441 ---------------------------------------

test('spec 021 T042 H1 ECO-441: borrador con fuentes en una distribución anulada → 422 SOURCES_NOT_CONFIRMED sin consumir número ni dejar archivos', function () {
    $draft = t042Draft($this->s, $this->s->direct);
    t042AnnulBySql($this->s->direct['distributions'][0], $this->s->subgestorAdmin);

    certificateSignAllHttp($this, $this->s->gestorAdmin, $draft, array_diff_key(t042IssueBody($draft), ['expected_version' => true]))
        ->assertUnprocessable()
        ->assertJsonPath('code', 'SOURCES_NOT_CONFIRMED');

    expect($draft->fresh()->isDraft())->toBeTrue()
        ->and(Storage::disk('manifests')->allFiles())->toBe([])
        ->and(File::query()->where('entity_type', 'CERTIFICATE')->count())->toBe(0);

    // El número no se consumió: la siguiente emisión recibe el 000001.
    $other = t042Sign($this->s, t042Draft($this->s, $this->s->twoGestors));
    expect($other->certificate_code)->toBe(sprintf('CER-%d-000001', Carbon::now('America/Bogota')->year));
});

test('spec 021 T042 H1: el trigger impide emitir por SQL directo con fuentes en una distribución anulada', function () {
    $draft = t042Draft($this->s, $this->s->direct);
    t042AnnulBySql($this->s->direct['distributions'][0], $this->s->subgestorAdmin);

    expect(fn () => DB::transaction(fn () => t042IssueBySql($draft)))
        ->toThrow(QueryException::class, 'distribución anulada o sin confirmar');

    expect($draft->fresh()->isDraft())->toBeTrue();

    // Con las fuentes confirmadas, el mismo UPDATE pasa.
    $ok = t042Draft($this->s, $this->s->twoGestors);
    t042IssueBySql($ok);
    expect($ok->fresh()->issued_at)->not->toBeNull();
});

test('spec 021 T042 H1 ECO-441: la anulación bloquea los certificados y revalida después del bloqueo', function () {
    $draft = t042Draft($this->s, $this->s->chain);
    $distribution = $this->s->chain['distribution'];
    $fired = false;

    // Simula que la emisión concurrente confirmó justo antes de que la
    // anulación obtuviera el bloqueo de los certificados.
    DB::listen(function ($query) use (&$fired, $draft) {
        if ($fired || ! str_contains($query->sql, 'from "certificates"') || ! str_ends_with(trim($query->sql), 'for update')) {
            return;
        }

        $fired = true;
        t042IssueBySql($draft);
    });

    $this->actingAs($this->s->subgestorOperations)->postJson("/api/admin/weight-distributions/{$distribution->uuid}/annul", [
        'expected_version' => $distribution->fresh()->version,
        'reason' => 'Error de reparto.',
    ])->assertUnprocessable()->assertJsonPath('code', 'CERTIFIED');

    expect($fired)->toBeTrue()
        ->and($distribution->fresh()->annulled_at)->toBeNull();
});

// --- H2 y H4: replaced_by_url ----------------------------------------------

test('spec 021 T042 H2: replaced_by_url solo cuando la versión nueva ya quedó disponible al generador', function () {
    $v1 = t042Sign($this->s, t042Draft($this->s, $this->s->chain));
    $token = $v1->verificationToken();
    CertificateService::revoke($v1->fresh(), $this->s->gestorAdmin, $v1->fresh()->version, 'Fecha errada.');
    $v2 = t042Sign($this->s, Certificate::query()->where('replaces_certificate_id', $v1->id)->sole());

    expect($v2->made_available_at)->toBeNull();
    $this->getJson('/api/public/certificates/verify/'.$token)->assertOk()
        ->assertJsonPath('status', 'REPLACED')
        ->assertJsonPath('replaced_by_url', null);

    $this->actingAs($this->s->subgestorAdmin)->postJson("/api/admin/certificates/{$v2->uuid}/enable", ['expected_version' => $v2->fresh()->version])->assertOk();

    $this->getJson('/api/public/certificates/verify/'.$token)->assertOk()
        ->assertJsonPath('status', 'REPLACED')
        ->assertJsonPath('replaced_by_url', CertificateService::verificationUrl($v2->fresh()->verificationToken()));
});

test('spec 021 T042 H4: si el token de la versión nueva no se descifra (APP_KEY rotada) → REPLACED con replaced_by_url null y se reporta', function () {
    Exceptions::fake();
    $v1 = t042Sign($this->s, t042Draft($this->s, $this->s->direct));
    $token = $v1->verificationToken();
    CertificateService::revoke($v1->fresh(), $this->s->gestorAdmin, $v1->fresh()->version, 'Fecha errada.');
    t042Sign($this->s, Certificate::query()->where('replaces_certificate_id', $v1->id)->sole());

    // Rota la llave: lo cifrado antes ya no se descifra.
    config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'app.previous_keys' => []]);
    app()->forgetInstance('encrypter');
    Crypt::clearResolvedInstance('encrypter');

    $this->getJson('/api/public/certificates/verify/'.$token)->assertOk()
        ->assertJsonPath('status', 'REPLACED')
        ->assertJsonPath('replaced_by_url', null);

    Exceptions::assertReported(DecryptException::class);
});

// --- H9: roles de firma ----------------------------------------------------

// Spec 029 (FR-001, FR-002): ya no hay roles fijos de firma; el permiso de la casilla decide.
test('spec 021 T042 H9 spec 029 FR-002: aunque el motor incluya al Técnico, sin permiso de casilla no firma; LOGÍSTICA firma la suya', function () {
    $draft = t042Draft($this->s, $this->s->direct);

    expect(CertificatePolicy::mayIssueIgnoringState($this->s->gestorTechnician, $draft))->toBeFalse()
        ->and(CertificatePolicy::maySignSlotIgnoringState($this->s->gestorLogistics, $draft, 'LOGISTICS'))->toBeTrue()
        ->and(CertificatePolicy::maySignSlotIgnoringState($this->s->gestorLogistics, $draft, 'OPERATIONS'))->toBeFalse()
        ->and(CertificatePolicy::maySignSlotIgnoringState($this->s->gestorOperations, $draft, 'OPERATIONS'))->toBeTrue()
        ->and(CertificatePolicy::mayIssueIgnoringState($this->s->gestorAdmin, $draft))->toBeTrue();

    $this->actingAs($this->s->gestorTechnician)->postJson("/api/admin/certificates/{$draft->uuid}/issue", [...t042IssueBody($draft), 'slot' => 'OPERATIONS'])->assertForbidden();
    expect($draft->fresh()->isDraft())->toBeTrue();
});

test('spec 021 T042 Clarification 29 FR-005: si el motor suma un rol nuevo a DRAFT -> ISSUED, ese rol no edita el borrador; LOGÍSTICA sí', function () {
    $draft = t042Draft($this->s, $this->s->direct);
    $role = Role::factory()->create();
    foreach ([CertificatePolicy::READ_PERMISSION, CertificatePolicy::MANAGE_PERMISSION] as $code) {
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => Permission::query()->where('code', $code)->value('id'), 'is_active' => true]);
    }
    $transition = Workflow::query()->where('code', 'CERTIFICATE')->sole()->currentVersion->transitions()
        ->where('from_status_code', 'DRAFT')->where('to_status_code', 'ISSUED')->sole();
    WorkflowTransitionRole::query()->create(['workflow_transition_id' => $transition->id, 'role_id' => $role->id]);
    $onlyX = User::factory()->create(['tenant_organization_id' => $this->s->gestor->id]);
    UserRole::query()->create(['user_id' => $onlyX->id, 'role_id' => $role->id, 'is_active' => true]);
    $body = ['expected_version' => $draft->version, 'items' => []];

    expect(CertificatePolicy::mayEditIgnoringState($onlyX, $draft))->toBeFalse();
    $this->actingAs($onlyX)->putJson("/api/admin/certificates/{$draft->uuid}", $body)->assertForbidden();
    expect($draft->fresh()->version)->toBe($draft->version);

    // LOGÍSTICA y los tres roles de firma siguen editando (EDITOR_ROLE_CODES).
    expect(CertificatePolicy::mayEditIgnoringState($this->s->gestorTechnician, $draft))->toBeTrue()
        ->and(CertificatePolicy::mayEditIgnoringState($this->s->gestorOperations, $draft))->toBeTrue()
        ->and(CertificatePolicy::mayEditIgnoringState($this->s->gestorAdmin, $draft))->toBeTrue();
    $this->actingAs($this->s->gestorLogistics)->putJson("/api/admin/certificates/{$draft->uuid}", $body)->assertOk();
});

// --- H10: motivo del reemplazo del tercero ---------------------------------

test('spec 021 T042 H10 FR-027: el motivo del reemplazo del tercero lo ven la transportadora, el Subgestor y el staff; no el generador ni la matriz', function () {
    $request = $this->s->externalCase()['request'];
    $pdf = function () {
        $path = tempnam(sys_get_temp_dir(), 'tpc');
        file_put_contents($path, "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n");

        return new UploadedFile($path, 'certificado.pdf', null, null, true);
    };
    $upload = fn (array $extra) => $this->actingAs($this->s->subgestorAdmin)->post("/api/admin/service-requests/{$request->uuid}/third-party-certificates", [
        'external_gestor_organization_id' => $this->s->externalGestor->id,
        'file' => $pdf(),
        'external_certificate_number' => 'EXT-1',
        'external_issued_on' => Carbon::now('America/Bogota')->subDay()->toDateString(),
        'external_gestor_name' => 'Externa S.A.S.',
        ...$extra,
    ], ['Accept' => 'application/json']);

    $upload([])->assertCreated();
    $upload(['external_certificate_number' => 'EXT-2', 'replacement_reason' => 'Motivo con datos sensibles.'])->assertCreated();
    expect(ThirdPartyCertificate::query()->count())->toBe(2);

    foreach ([$this->s->subgestorAdmin, $this->s->staff] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/service-requests/{$request->uuid}/third-party-certificates")->assertOk()
            ->assertJsonPath('data.0.replacement_reason', 'Motivo con datos sensibles.');
    }

    foreach ([$this->s->generatorAdmin, $this->s->parentAdmin] as $actor) {
        $response = $this->actingAs($actor)->getJson("/api/admin/service-requests/{$request->uuid}/third-party-certificates")->assertOk()
            ->assertJsonPath('data.0.external_certificate_number', 'EXT-2')
            ->assertJsonPath('data.0.replacement_reason', null);
        expect($response->getContent())->not->toContain('datos sensibles');
    }
});

// --- H11: forma del 404 y del 429 públicos -----------------------------------

test('spec 021 T042 H11 FR-025: todo token inválido, aun con barras o puntos, da el mismo 404', function () {
    foreach (['a/b', '../../etc/passwd', str_repeat('A', 43).'/extra', 'x.json', 'abc'] as $token) {
        $response = $this->getJson('/api/public/certificates/verify/'.$token)->assertNotFound();

        expect($response->json())->toBe(['message' => 'No se encontró el certificado.'], $token)
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    }
});

test('spec 021 T042 H11: el 429 de certificate-verify también lleva no-store y noindex', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->getJson('/api/public/certificates/verify/x')->assertNotFound();
    }

    $response = $this->getJson('/api/public/certificates/verify/x')->assertStatus(429);

    expect($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex')
        ->and($response->headers->get('Retry-After'))->not->toBeNull();
});

// --- Matriz que también es generadora ----------------------------------------

test('spec 021 T042 RN-188: la matriz que también es generadora ve en available sus propios certificados y los de sus hijas', function () {
    $parentBranch = Branch::factory()->create(['organization_id' => $this->s->parent->id]);
    $own = $this->s->certificate($this->s->twoGestors, ['available'], [
        'generator_organization_id' => $this->s->parent->id,
        'generator_branch_id' => $parentBranch->id,
    ]);
    $child = $this->s->certificate($this->s->direct, ['available']);

    $response = $this->actingAs($this->s->parentAdmin)->getJson('/api/admin/certificates?tab=available')->assertOk();

    expect(collect($response->json('data'))->pluck('uuid')->all())->toEqualCanonicalizing([$own->uuid, $child->uuid])
        ->and($response->json('meta.perspectives'))->toContain('PARENT')
        ->and($response->json('meta.counts.available'))->toBe(2);

    $this->actingAs($this->s->parentAdmin)->getJson("/api/admin/certificates/{$own->uuid}")->assertOk();
});
