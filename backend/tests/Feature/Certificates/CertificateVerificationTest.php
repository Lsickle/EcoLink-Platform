<?php

use App\Models\Certificate;
use App\Models\CertificateVerification;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 021 (T035; contracts §9; FR-023 a FR-025; research R9; RN-134,
// RN-CER-027/028; Clarifications 17, 19): verificación pública por el token
// del QR, sin sesión, con datos mínimos y limitador por IP.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
    $this->issued = cer21VerifyIssue($this->s, $this->s->direct);
    $this->token = $this->issued->verificationToken();
});

function cer21VerifyIssue(CertificateScenario $s, array $case): Certificate
{
    $draft = app(CertificateReadiness::class)->evaluate($case['request']->id, $s->gestor->id)['certificate'];

    return cer21VerifySign($s, $draft);
}

function cer21VerifySign(CertificateScenario $s, Certificate $draft): Certificate
{

    // Spec 025 (T014, FR-011/FR-012): emitir exige los residuos tratados; las fechas y el
    // método salen de los tratamientos (antes se escribían a mano en el borrador).
    TreatmentScenario::treatCertificate($draft);

    // Spec 029: el ADMINISTRADOR firma las tres casillas (antes, el Técnico).
    return CertificateService::issue($draft->fresh(), $s->gestorAdmin, [
        'expected_version' => $draft->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica Firmante',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

function cer21Verify($test, string $token, array $headers = []): TestResponse
{
    return $test->withHeaders($headers)->getJson('/api/public/certificates/verify/'.$token);
}

test('spec 021 FR-024: sin sesión, un emitido responde VALID con los datos mínimos, plano (sin data)', function () {
    $response = cer21Verify($this, $this->token)->assertOk();
    $items = $this->issued->items()->with('waste')->orderBy('id')->get();

    expect(array_keys($response->json()))->toBe(['certificate_code', 'status', 'issued_at', 'issued_at_label', 'generator_name', 'gestor_name', 'items', 'replaced_by_url'])
        ->and($response->json('certificate_code'))->toBe($this->issued->certificate_code)
        ->and($response->json('status'))->toBe('VALID')
        ->and($response->json('issued_at'))->toBe($this->issued->issued_at->toIso8601ZuluString())
        ->and($response->json('issued_at_label'))->toMatch('#^\d{2}/\d{2}/\d{4} \d{2}:\d{2}$#')
        ->and($response->json('generator_name'))->toBe($this->s->generator->legal_name)
        ->and($response->json('gestor_name'))->toBe($this->s->gestor->legal_name)
        ->and($response->json('replaced_by_url'))->toBeNull()
        ->and($response->json('items'))->toBe($items->map(fn ($item) => [
            'waste_name' => $item->waste->name,
            'quantity_kg' => bcadd((string) $item->quantity_kg, '0', 3),
            'treated_from' => $item->treated_from->toDateString(),
            'treated_until' => $item->treated_until->toDateString(),
        ])->all());
});

test('spec 021 FR-024: no expone NIT, direcciones, contactos ni nombres de personas', function () {
    $body = cer21Verify($this, $this->token)->assertOk()->getContent();
    $generator = $this->s->generator;
    $gestor = $this->s->gestor;

    foreach (array_filter([
        $generator->tax_id, $gestor->tax_id, $this->s->branch->address, $this->s->branch->name, $generator->email ?? null,
        $gestor->email ?? null, $generator->phone ?? null, 'Laura Técnica Firmante', '1020304050', $this->issued->uuid,
        $this->s->direct['request']->request_code,
    ]) as $secret) {
        expect($body)->not->toContain((string) $secret);
    }
});

test('spec 021 R9: cabeceras no-store y noindex, también en el 404', function () {
    $ok = cer21Verify($this, $this->token)->assertOk();
    $missing = cer21Verify($this, str_repeat('A', 43))->assertNotFound();

    foreach ([$ok, $missing] as $response) {
        expect($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex');
    }
});

test('spec 021 FR-025: token inexistente, mal formado o de borrador → 404 con cuerpo idéntico', function () {
    $reference = cer21Verify($this, str_repeat('A', 43))->assertNotFound()->getContent();
    $draft = app(CertificateReadiness::class)->evaluate($this->s->twoGestors['request']->id, $this->s->gestor->id)['certificate'];

    foreach (['abc', str_repeat('A', 44), str_repeat('A', 42).'+', str_repeat('A', 42).'.', $draft->uuid, substr($this->token, 0, 42)] as $token) {
        expect(cer21Verify($this, $token)->assertNotFound()->getContent())->toBe($reference, $token);
    }
});

test('spec 021 US4-3: revocado sin nueva versión emitida → REVOKED; con ella → REPLACED con el enlace de la vigente', function () {
    CertificateService::revoke($this->issued, $this->s->gestorAdmin, $this->issued->version, 'Fecha errada.');

    cer21Verify($this, $this->token)->assertOk()->assertJsonPath('status', 'REVOKED')->assertJsonPath('replaced_by_url', null);

    $newVersion = cer21VerifySign($this->s, Certificate::query()->where('replaces_certificate_id', $this->issued->id)->sole());

    cer21Verify($this, $this->token)->assertOk()
        ->assertJsonPath('status', 'REPLACED')
        ->assertJsonPath('certificate_code', $this->issued->certificate_code)
        ->assertJsonPath('replaced_by_url', rtrim((string) config('app.frontend_url'), '/').'/verificar/'.$newVersion->verificationToken());

    cer21Verify($this, $newVersion->verificationToken())->assertOk()->assertJsonPath('status', 'VALID');
});

// Spec 029 (FR-009): ya no vence; años después sigue VALID.
test('spec 021 spec 029 FR-009: emitido hace más de 5 años → VALID', function () {
    $this->travelTo(now()->addYears(5)->addDay());

    cer21Verify($this, $this->token)->assertOk()->assertJsonPath('status', 'VALID');
});

test('spec 021 US4-6: con Subgestor aún no habilitado al generador, se muestra vigente', function () {
    $chain = cer21VerifyIssue($this->s, $this->s->chain);
    expect($chain->made_available_at)->toBeNull();

    cer21Verify($this, $chain->verificationToken())->assertOk()->assertJsonPath('status', 'VALID');
});

test('spec 021 FR-025 RN-CER-028: cada verificación se registra con su resultado y sin IP', function () {
    cer21Verify($this, $this->token)->assertOk();
    cer21Verify($this, 'mal-formado')->assertNotFound();

    expect(CertificateVerification::query()->orderBy('id')->get(['certificate_id', 'result'])->map->only(['certificate_id', 'result'])->all())->toBe([
        ['certificate_id' => $this->issued->id, 'result' => 'VALID'],
        ['certificate_id' => null, 'result' => 'NOT_FOUND'],
    ]);

    $columns = Schema::getColumnListing('certificate_verifications');
    expect(collect($columns)->filter(fn (string $column) => str_contains($column, 'ip') || str_contains($column, 'agent'))->all())->toBe([]);
});

test('spec 021 FR-025: 429 al superar el limitador certificate-verify (30/min por IP)', function () {
    for ($i = 0; $i < 30; $i++) {
        cer21Verify($this, $this->token)->assertOk();
    }

    cer21Verify($this, $this->token)->assertStatus(429);
    // Otro origen tiene su propio balde.
    $this->withServerVariables(['REMOTE_ADDR' => '10.1.2.3'])->getJson('/api/public/certificates/verify/'.$this->token)->assertOk();
});

test('spec 021 R9: 300/h por IP aunque se respete el límite por minuto', function () {
    for ($minute = 0; $minute < 10; $minute++) {
        for ($i = 0; $i < 30; $i++) {
            cer21Verify($this, 'x')->assertNotFound();
        }

        $this->travel(61)->seconds();
    }

    cer21Verify($this, 'x')->assertStatus(429);
});

test('spec 021 R9: la ruta pública no exige sesión, CSRF ni el tope autenticado, y no deja cookies de sesión', function () {
    $route = Route::getRoutes()->getByName('public.certificates.verify');
    $middleware = Route::gatherRouteMiddleware($route);

    expect($route->uri())->toBe('api/public/certificates/verify/{token}')
        ->and(collect($middleware)->contains(fn ($name) => str_contains((string) $name, 'Authenticate') || str_contains((string) $name, 'auth:')))->toBeFalse()
        ->and(collect($middleware)->contains(fn ($name) => str_contains((string) $name, 'EnsureFrontendRequestsAreStateful')))->toBeFalse()
        ->and(collect($middleware)->contains(fn ($name) => str_contains((string) $name, 'api-authenticated')))->toBeFalse()
        ->and(collect($middleware)->contains(fn ($name) => str_contains((string) $name, 'certificate-verify')))->toBeTrue();

    // Desde el frontend (dominio stateful de Sanctum): sin cookies de sesión ni XSRF.
    $response = cer21Verify($this, $this->token, ['Origin' => 'http://localhost:3000', 'Referer' => 'http://localhost:3000/verificar/x'])->assertOk();
    expect($response->headers->getCookies())->toBe([]);
});
