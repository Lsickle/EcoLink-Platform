<?php

use App\Models\ManifestLoadDelivery;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Models\ManifestStatus;
use App\Notifications\ManifestLoadSignedNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (FR-017, US3-3, US3-4, research R5.6, P7, T052): reenvío manual.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
});

function resendManifest($test, $manifest, $actor, array $body = [])
{
    return $test->actingAs($actor)->postJson("/api/admin/manifest-loads/{$manifest->id}/deliveries", $body);
}

test('US3-4: el transportador reenvía a los destinatarios actuales -> 201 RESEND con requested_by', function () {
    $signed = $this->m->signBoth($this->manifest);
    $extra = actorWithSeededRoles(['LOGÍSTICA'], $this->m->s->generatorA->id);

    $response = resendManifest($this, $signed, $this->m->s->gestorUser)->assertCreated()
        ->assertJsonPath('delivery.kind', 'RESEND')
        ->assertJsonPath('delivery.requested_by.id', $this->m->s->gestorUser->id);

    $delivery = ManifestLoadDelivery::query()->findOrFail($response->json('delivery.id'));
    expect($delivery->recipients()->pluck('user_id'))->toContain($extra->id);
});

test('US3-4: con recipient_id solo esa dirección; uno de otro manifiesto -> 422', function () {
    $signed = $this->m->signBoth($this->manifest);
    $recipient = ManifestLoadDeliveryRecipient::query()->where('source', 'SIGNER')->sole();

    $response = resendManifest($this, $signed, $this->m->s->gestorUser, ['recipient_id' => $recipient->id])->assertCreated();
    $delivery = ManifestLoadDelivery::query()->findOrFail($response->json('delivery.id'));
    expect($delivery->recipients()->pluck('email')->all())->toBe(['ana.ruiz@clinica.test']);

    $otherSigned = $this->m->signBoth($this->m->collect($this->m->pickupB));
    resendManifest($this, $otherSigned, $this->m->s->gestorUser, ['recipient_id' => $recipient->id])
        ->assertUnprocessable()->assertJsonValidationErrors('recipient_id');
});

test('P7: antes del PDF -> 422; el Generador -> 403; el personal de EcoLink -> 201', function () {
    resendManifest($this, $this->manifest, $this->m->s->gestorUser)->assertUnprocessable();

    $signed = $this->m->signBoth($this->manifest);
    resendManifest($this, $signed, $this->m->s->generatorAUser)->assertForbidden();
    resendManifest($this, $signed, $this->m->s->staffUser())->assertCreated();
});

test('R5.6: un manifiesto VOIDED también se reenvía (conserva su PDF)', function () {
    $signed = $this->m->signBoth($this->manifest);
    $signed->forceFill([
        'manifest_status_id' => ManifestStatus::query()->where('code', 'VOIDED')->value('id'),
        'is_active' => false, 'voided_at' => now(), 'void_reason' => 'Prueba',
    ])->save();

    resendManifest($this, $signed->fresh(), $this->m->s->gestorUser)->assertCreated();
    Notification::assertSentOnDemand(ManifestLoadSignedNotification::class);
});

test('T034: el séptimo reenvío en un minuto -> 429', function () {
    $signed = $this->m->signBoth($this->manifest);

    for ($i = 0; $i < 6; $i++) {
        resendManifest($this, $signed, $this->m->s->gestorUser)->assertCreated();
    }

    resendManifest($this, $signed, $this->m->s->gestorUser)->assertStatus(429);
});
