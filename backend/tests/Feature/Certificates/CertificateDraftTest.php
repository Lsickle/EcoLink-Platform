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

/** @param  array<string, mixed>  $overrides */
function cer21DraftPayload($test, array $overrides = []): array
{
    return [
        'expected_version' => $test->certificate->fresh()->version,
        'items' => $test->items->map(fn ($item) => [
            'id' => $item->id,
            'disposal_method' => 'Incineración controlada',
            'treated_from' => $test->today->copy()->subDays(2)->toDateString(),
            'treated_until' => $test->today->copy()->subDay()->toDateString(),
        ])->all(),
        ...$overrides,
    ];
}

function cer21Put($test, $actor, array $payload, ?Certificate $certificate = null)
{
    return $test->actingAs($actor)->putJson('/api/admin/certificates/'.($certificate ?? $test->certificate)->uuid, $payload);
}

test('spec 021 FR-005: el gestor guarda fechas y método sin emitir y el borrador sigue editable', function () {
    $response = cer21Put($this, $this->s->gestorOperations, cer21DraftPayload($this))->assertOk();

    $item = $this->items[0]->fresh();

    expect($item->disposal_method)->toBe('Incineración controlada')
        ->and($item->treated_from->toDateString())->toBe($this->today->copy()->subDays(2)->toDateString())
        ->and($item->treated_until->toDateString())->toBe($this->today->copy()->subDay()->toDateString())
        ->and($this->certificate->fresh()->isDraft())->toBeTrue()
        ->and($this->certificate->fresh()->version)->toBe(2)
        ->and($response->json('data.version'))->toBe(2)
        ->and($response->json('data.status.code'))->toBe('DRAFT')
        ->and($response->json('data.items.0.treated_from'))->toBe($this->today->copy()->subDays(2)->toDateString())
        ->and($response->json('data.permissions.edit'))->toBeTrue();
});

test('spec 021 FR-005 Clarification 29: LOGÍSTICA del gestor prepara el borrador (guarda) aunque no firme', function () {
    $response = cer21Put($this, $this->s->gestorLogistics, cer21DraftPayload($this))->assertOk();

    expect($response->json('data.permissions.edit'))->toBeTrue()
        ->and($response->json('data.permissions.sign'))->toBeFalse();
});

test('spec 021 FR-005: se puede guardar solo una parte de los ítems y dejar fechas vacías', function () {
    cer21Put($this, $this->s->gestorAdmin, [
        'expected_version' => 1,
        'items' => [['id' => $this->items[1]->id, 'disposal_method' => 'Celda de seguridad', 'treated_from' => null, 'treated_until' => null]],
    ])->assertOk();

    expect($this->items[1]->fresh()->disposal_method)->toBe('Celda de seguridad')
        ->and($this->items[0]->fresh()->disposal_method)->toBe($this->items[0]->disposal_method);
});

test('spec 021 FR-006: 422 por fecha anterior a la recepción, futura o desde > hasta, con el error por ítem', function (string $field, Closure $from, Closure $until) {
    $payload = cer21DraftPayload($this);
    $payload['items'][1]['treated_from'] = $from($this->today, $this->items[1])->toDateString();
    $payload['items'][1]['treated_until'] = $until($this->today, $this->items[1])->toDateString();

    cer21Put($this, $this->s->gestorAdmin, $payload)->assertUnprocessable()->assertJsonValidationErrors(["items.1.{$field}"]);

    expect($this->certificate->fresh()->version)->toBe(1);
})->with([
    'antes de la recepción' => ['treated_from', fn ($today, $item) => $item->first_received_on->copy()->subDay(), fn ($today) => $today->copy()->subDay()],
    'futura' => ['treated_until', fn ($today) => $today->copy()->subDay(), fn ($today) => $today->copy()->addDay()],
    'desde > hasta' => ['treated_until', fn ($today) => $today->copy()->subDay(), fn ($today) => $today->copy()->subDays(2)],
]);

test('spec 021 contracts §3: un ítem ajeno al certificado → 422 UNKNOWN_ITEM', function () {
    $payload = cer21DraftPayload($this);
    $payload['items'][] = ['id' => 999999, 'disposal_method' => 'X', 'treated_from' => null, 'treated_until' => null];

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
