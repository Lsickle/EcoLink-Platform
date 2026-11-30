<?php

use App\Models\Certificate;
use App\Models\SecurityLog;
use App\Services\Certificates\CertificateReadiness;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CertificateScenario;

// Spec 021 (T012; contracts §3; FR-005, FR-006, FR-011; Clarification 29):
// guardar fechas de tratamiento y método de disposición del borrador.

beforeEach(function () {
    Notification::fake();
    $this->s = CertificateScenario::make($this);
    $this->certificate = app(CertificateReadiness::class)->evaluate($this->s->direct['request']->id, $this->s->gestor->id)['certificate'];
    $this->items = $this->certificate->items()->orderBy('id')->get();
    $this->today = Carbon::now('America/Bogota')->startOfDay();
});

/**
 * Spec 025 (T014, FR-012): las fechas de tratamiento y el método ya no se
 * escriben a mano; el cuerpo válido lleva solo los ids (guardar sube la
 * versión). `cer21ManualPayload()` arma el cuerpo de antes, que ahora se
 * rechaza con `TREATMENT_DATA_DERIVED`.
 *
 * @param  array<string, mixed>  $overrides
 */
function cer21DraftPayload($test, array $overrides = []): array
{
    return [
        'expected_version' => $test->certificate->fresh()->version,
        'items' => $test->items->map(fn ($item) => ['id' => $item->id])->all(),
        ...$overrides,
    ];
}

/** El cuerpo de la spec 021 con fechas y método escritos a mano. */
function cer21ManualPayload($test): array
{
    return [
        'expected_version' => $test->certificate->fresh()->version,
        'items' => $test->items->map(fn ($item) => [
            'id' => $item->id,
            'disposal_method' => 'Incineración controlada',
            'treated_from' => $test->today->copy()->subDays(2)->toDateString(),
            'treated_until' => $test->today->copy()->subDay()->toDateString(),
        ])->all(),
    ];
}

function cer21Put($test, $actor, array $payload, ?Certificate $certificate = null)
{
    return $test->actingAs($actor)->putJson('/api/admin/certificates/'.($certificate ?? $test->certificate)->uuid, $payload);
}

// Spec 025 (T014, FR-012): antes guardaba fechas y método escritos a mano.
// Ahora esos campos se rechazan (TREATMENT_DATA_DERIVED, sin cambiar nada) y
// guardar sin ellos solo sube la versión; el borrador sigue editable.
test('spec 021 FR-005 spec 025 FR-012: fechas y método a mano → 422 TREATMENT_DATA_DERIVED; sin ellos guarda y sigue editable', function () {
    cer21Put($this, $this->s->gestorOperations, cer21ManualPayload($this))
        ->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_DATA_DERIVED');

    expect($this->items[0]->fresh()->treated_from)->toBeNull()
        ->and($this->items[0]->fresh()->disposal_method)->toBe($this->items[0]->disposal_method)
        ->and($this->certificate->fresh()->version)->toBe(1);

    $response = cer21Put($this, $this->s->gestorOperations, cer21DraftPayload($this))->assertOk();

    expect($this->certificate->fresh()->isDraft())->toBeTrue()
        ->and($response->json('data.version'))->toBe(2)
        ->and($response->json('data.status.code'))->toBe('DRAFT')
        ->and($response->json('data.permissions.edit'))->toBeTrue();
});

// Spec 029 (FR-002): LOGÍSTICA ahora firma su casilla; el Técnico prepara sin firmar.
test('spec 021 FR-005 Clarification 29 spec 029: LOGÍSTICA prepara el borrador y firma su casilla; el Técnico prepara sin firmar', function () {
    $response = cer21Put($this, $this->s->gestorLogistics, cer21DraftPayload($this))->assertOk();

    expect($response->json('data.permissions.edit'))->toBeTrue()
        ->and($response->json('data.permissions.sign'))->toBeTrue();

    $technician = cer21Put($this, $this->s->gestorTechnician, cer21DraftPayload($this))->assertOk();
    expect($technician->json('data.permissions.sign'))->toBeFalse();
});

// Spec 025 (T014, FR-012): antes se guardaba una parte de los ítems con fechas
// vacías y un método nuevo; ahora el método y las fechas, aun vacías, se
// rechazan, y las fechas inválidas también (antes 422 por campo).
test('spec 021 FR-005 FR-006 spec 025 FR-012: cualquier fecha o método en el cuerpo → TREATMENT_DATA_DERIVED', function (array $fields) {
    cer21Put($this, $this->s->gestorAdmin, ['expected_version' => 1, 'items' => [['id' => $this->items[1]->id, ...$fields]]])
        ->assertUnprocessable()->assertJsonPath('code', 'TREATMENT_DATA_DERIVED');

    expect($this->items[1]->fresh()->disposal_method)->toBe($this->items[1]->disposal_method)
        ->and($this->certificate->fresh()->version)->toBe(1);
})->with([
    'método y fechas vacías' => [['disposal_method' => 'Celda de seguridad', 'treated_from' => null, 'treated_until' => null]],
    'antes de la recepción' => [['treated_from' => '2000-01-01']],
    'futura' => [['treated_until' => '2999-01-01']],
    'desde > hasta' => [['treated_from' => '2026-11-20', 'treated_until' => '2026-11-19']],
]);

test('spec 021 contracts §3: un ítem ajeno al certificado → 422 UNKNOWN_ITEM', function () {
    $payload = cer21DraftPayload($this);
    $payload['items'][] = ['id' => 999999];

    cer21Put($this, $this->s->gestorAdmin, $payload)->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_ITEM');
});

test('spec 021 FR-011: con otra versión responde 409 CERTIFICATE_CHANGED', function () {
    cer21Put($this, $this->s->gestorAdmin, cer21DraftPayload($this, ['expected_version' => 7]))
        ->assertStatus(409)->assertJsonPath('code', 'CERTIFICATE_CHANGED');
});

test('spec 021 FR-009: un emitido responde 422 NOT_DRAFT a quien podría editar un borrador', function () {
    $issued = $this->s->certificate($this->s->twoGestors, ['issued']);

    cer21Put($this, $this->s->gestorAdmin, ['expected_version' => $issued->version, 'items' => []], $issued)
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_DRAFT');
});

test('spec 021 R10: ajena → 404; staff → 403; Subgestor y generador no ven el borrador → 404', function () {
    cer21Put($this, $this->s->strangerAdmin, cer21DraftPayload($this))->assertNotFound()->assertJsonPath('message', Certificate::NOT_FOUND_MESSAGE);
    cer21Put($this, $this->s->subgestorAdmin, cer21DraftPayload($this))->assertNotFound();
    cer21Put($this, $this->s->generatorAdmin, cer21DraftPayload($this))->assertNotFound();
    cer21Put($this, $this->s->staff, cer21DraftPayload($this))->assertForbidden();
    cer21Put($this, $this->s->gestorDriver, cer21DraftPayload($this))->assertForbidden();
});

test('spec 021 R11: audita CERTIFICATE_DRAFT_SAVED sin los textos del borrador', function () {
    cer21Put($this, $this->s->gestorAdmin, cer21DraftPayload($this))->assertOk();

    $log = SecurityLog::query()->where('event_type', 'CERTIFICATE_DRAFT_SAVED')->sole();

    expect($log->user_id)->toBe($this->s->gestorAdmin->id)
        ->and($log->metadata['certificate_id'])->toBe($this->certificate->id)
        ->and($log->metadata['version'])->toBe(2)
        ->and(json_encode($log->metadata))->not->toContain('Incineración');
});

test('spec 021 contracts §3: validación de la forma del cuerpo', function () {
    cer21Put($this, $this->s->gestorAdmin, ['items' => []])->assertUnprocessable()->assertJsonValidationErrors(['expected_version']);
    cer21Put($this, $this->s->gestorAdmin, ['expected_version' => 1, 'items' => [['id' => $this->items[0]->id, 'treated_from' => 'ayer']]])
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.treated_from']);
    cer21Put($this, $this->s->gestorAdmin, ['expected_version' => 1, 'items' => [['id' => $this->items[0]->id, 'disposal_method' => str_repeat('a', 501)]]])
        ->assertUnprocessable()->assertJsonValidationErrors(['items.0.disposal_method']);
});
