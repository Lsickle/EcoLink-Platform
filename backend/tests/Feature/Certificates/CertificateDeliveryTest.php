<?php

use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\SecurityLog;
use Illuminate\Support\Facades\Notification;
use Tests\Support\CertificateScenario;

// Spec 021 (T022; contracts §6; FR-012 a FR-015; Clarifications 23, 26, 28,
// 30): entrega por el Subgestor (habilitar, retener, pedir corrección) y
// respuesta del gestor a una corrección.

beforeEach(function () {
    Notification::fake();
    $this->s = CertificateScenario::make($this);
    $this->pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);
});

function cer21Deliver($test, $actor, Certificate $certificate, string $action, array $body = [])
{
    return $test->actingAs($actor)->postJson("/api/admin/certificates/{$certificate->uuid}/{$action}", [
        'expected_version' => $certificate->fresh()->version,
        ...$body,
    ]);
}

test('spec 021 FR-014: el Subgestor habilita → AVAILABLE con made_available_at/by y el generador lo ve', function () {
    $this->actingAs($this->s->generator2Admin)->getJson("/api/admin/certificates/{$this->pending->uuid}")->assertNotFound();

    $response = cer21Deliver($this, $this->s->subgestorLogistics, $this->pending, 'enable')->assertOk();
    $enabled = $this->pending->fresh();

    expect($response->json('data.delivery_status'))->toBe('AVAILABLE')
        ->and($enabled->delivery_status)->toBe(Certificate::DELIVERY_AVAILABLE)
        ->and($enabled->made_available_at)->not->toBeNull()
        ->and($enabled->made_available_by)->toBe($this->s->subgestorLogistics->id)
        ->and($enabled->version)->toBe($this->pending->version + 1)
        ->and(CertificateDeliveryEvent::query()->where('certificate_id', $enabled->id)->sole()->event_type)->toBe('ENABLED');

    $this->actingAs($this->s->generator2Admin)->getJson("/api/admin/certificates/{$enabled->uuid}")->assertOk();
});

test('spec 021 FR-014: retener con nota mantiene oculto al generador; luego se puede habilitar', function () {
    cer21Deliver($this, $this->s->subgestorOperations, $this->pending, 'retain', ['note' => 'Cartera pendiente'])
        ->assertOk()->assertJsonPath('data.delivery_status', 'RETAINED');

    $event = CertificateDeliveryEvent::query()->where('certificate_id', $this->pending->id)->sole();
    expect($event->event_type)->toBe('RETAINED')->and($event->note)->toBe('Cartera pendiente')
        ->and($event->organization_id)->toBe($this->s->subgestor->id);

    $this->actingAs($this->s->generator2Admin)->getJson("/api/admin/certificates/{$this->pending->uuid}")->assertNotFound();

    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'enable')->assertOk()->assertJsonPath('data.delivery_status', 'AVAILABLE');
});

test('spec 021 FR-014 FR-015 Clarification 26: pedir corrección y la respuesta del gestor vuelve a por habilitar', function () {
    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'request-correction', ['note' => 'La fecha está errada'])
        ->assertOk()->assertJsonPath('data.delivery_status', 'CORRECTION_REQUESTED');

    $this->actingAs($this->s->generator2Admin)->getJson("/api/admin/certificates/{$this->pending->uuid}")->assertNotFound();

    cer21Deliver($this, $this->s->gestorOperations, $this->pending, 'answer-correction', ['note' => 'La fecha es correcta'])
        ->assertOk()->assertJsonPath('data.delivery_status', 'PENDING_ENABLEMENT');

    expect(CertificateDeliveryEvent::query()->where('certificate_id', $this->pending->id)->orderBy('id')->pluck('event_type')->all())
        ->toBe(['CORRECTION_REQUESTED', 'CORRECTION_ANSWERED']);
});

test('spec 021 FR-014: transiciones inválidas → 422 INVALID_DELIVERY_STATE', function () {
    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'enable')->assertOk();

    foreach (['enable' => [], 'retain' => ['note' => 'x'], 'request-correction' => ['note' => 'x']] as $action => $body) {
        cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, $action, $body)
            ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DELIVERY_STATE');
    }

    cer21Deliver($this, $this->s->gestorAdmin, $this->pending, 'answer-correction', ['note' => 'x'])
        ->assertUnprocessable()->assertJsonPath('code', 'INVALID_DELIVERY_STATE');
});

test('spec 021 contracts §6: sobre un borrador → 422 NOT_ISSUED', function () {
    $draft = $this->s->certificate($this->s->chainCase());

    cer21Deliver($this, $this->s->gestorAdmin, $draft, 'answer-correction', ['note' => 'x'])
        ->assertUnprocessable()->assertJsonPath('code', 'NOT_ISSUED');
});

test('spec 021 contracts §6: un revocado → 422 NOT_ISSUED', function () {
    $revoked = $this->s->certificate($this->s->chainCase(), ['pendingEnablement', 'revoked']);

    cer21Deliver($this, $this->s->subgestorAdmin, $revoked, 'enable')->assertUnprocessable()->assertJsonPath('code', 'NOT_ISSUED');
});

test('spec 021 FR-014: la nota es obligatoria al retener, pedir y responder corrección (1–2000)', function (string $action, string $actorKey) {
    if ($action === 'answer-correction') {
        $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();
    }

    cer21Deliver($this, $this->s->{$actorKey}, $this->pending, $action, ['note' => '   '])->assertUnprocessable()->assertJsonValidationErrors(['note']);
    cer21Deliver($this, $this->s->{$actorKey}, $this->pending, $action, ['note' => str_repeat('a', 2001)])->assertUnprocessable()->assertJsonValidationErrors(['note']);
})->with([
    ['retain', 'subgestorAdmin'],
    ['request-correction', 'subgestorAdmin'],
    ['answer-correction', 'gestorAdmin'],
]);

test('spec 021 FR-011: con otra versión → 409 CERTIFICATE_CHANGED', function () {
    $this->actingAs($this->s->subgestorAdmin)->postJson("/api/admin/certificates/{$this->pending->uuid}/enable", ['expected_version' => 99])
        ->assertStatus(409)->assertJsonPath('code', 'CERTIFICATE_CHANGED');
});

test('spec 021 Clarification 30: solo ADMINISTRADOR, OPERACIONES y LOGÍSTICA del Subgestor entregan; el gestor, staff y generador no', function () {
    foreach (['gestorAdmin', 'staff'] as $actorKey) {
        cer21Deliver($this, $this->s->{$actorKey}, $this->pending, 'enable')->assertForbidden();
    }

    cer21Deliver($this, $this->s->subgestorDriver, $this->pending, 'enable')->assertForbidden();
    cer21Deliver($this, $this->s->generator2Admin, $this->pending, 'enable')->assertNotFound();
    cer21Deliver($this, $this->s->strangerAdmin, $this->pending, 'enable')->assertNotFound();
    cer21Deliver($this, $this->s->carrierAdmin, $this->pending, 'enable')->assertNotFound();
});

// Spec 029: responden quienes firman alguna casilla (el Técnico ya no firma).
test('spec 021 FR-015 Clarification 29 spec 029: responden la corrección quienes firman del gestor; no el Técnico ni el Subgestor', function () {
    $this->pending->forceFill(['delivery_status' => Certificate::DELIVERY_CORRECTION_REQUESTED])->save();

    cer21Deliver($this, $this->s->gestorTechnician, $this->pending, 'answer-correction', ['note' => 'x'])->assertForbidden();
    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'answer-correction', ['note' => 'x'])->assertForbidden();
    cer21Deliver($this, $this->s->gestorOperations, $this->pending, 'answer-correction', ['note' => 'x'])->assertOk();
});

test('spec 021 R11: auditoría de la entrega sin la nota en la metadata', function () {
    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'retain', ['note' => 'Nota con dato personal 3001234567'])->assertOk();
    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'request-correction', ['note' => 'Otra nota 3001234567'])->assertOk();
    cer21Deliver($this, $this->s->gestorAdmin, $this->pending, 'answer-correction', ['note' => 'Respuesta 3001234567'])->assertOk();
    cer21Deliver($this, $this->s->subgestorAdmin, $this->pending, 'enable')->assertOk();

    $logs = SecurityLog::query()->where('event_type', 'like', 'CERTIFICATE_%')->orderBy('id')->get();

    expect($logs->pluck('event_type')->all())->toBe(['CERTIFICATE_RETAINED', 'CERTIFICATE_CORRECTION_REQUESTED', 'CERTIFICATE_CORRECTION_ANSWERED', 'CERTIFICATE_ENABLED'])
        ->and($logs->every(fn (SecurityLog $log) => $log->metadata['certificate_id'] === $this->pending->id))->toBeTrue()
        ->and(json_encode($logs->pluck('metadata')->all()).$logs->pluck('description')->implode(' '))->not->toContain('3001234567');
});
