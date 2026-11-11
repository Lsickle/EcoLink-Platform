<?php

use App\Listeners\MarkManifestLoadRecipientSent;
use App\Models\ManifestLoadDelivery;
use App\Models\ManifestLoadDeliveryRecipient;
use App\Notifications\ManifestLoadIntegrityMismatch;
use App\Notifications\ManifestLoadSignedNotification;
use App\Services\ManifestLoadDeliveryService;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US3, FR-016, FR-017, SC-004, RN-180, research R5.3–R5.5, T050).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
});

function signedRecipient($test, string $source = 'SIGNER'): ManifestLoadDeliveryRecipient
{
    return ManifestLoadDeliveryRecipient::query()->where('source', $source)->firstOrFail();
}

test('SC-004: una notificación por destinatario con correo, después del commit, y el envío INITIAL registrado', function () {
    $signed = $this->m->signBoth($this->manifest);

    $delivery = ManifestLoadDelivery::query()->where('manifest_load_id', $signed->id)->sole();
    expect($delivery->kind)->toBe('INITIAL')
        ->and($delivery->requested_by)->toBeNull();

    $withEmail = $delivery->recipients()->whereNotNull('email')->get();
    expect($withEmail)->not->toBeEmpty()
        ->and($withEmail->pluck('status')->unique()->all())->toBe(['QUEUED']);

    Notification::assertSentTimes(ManifestLoadSignedNotification::class, $withEmail->count());
    Notification::assertSentTo(new AnonymousNotifiable, ManifestLoadSignedNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'ana.ruiz@clinica.test');
});

test('R5.3: si la transacción se revierte no sale ninguna notificación ni queda el envío', function () {
    $this->m->signAsRepresentative($this->manifest)->assertOk();

    DB::beginTransaction();
    ManifestLoadDeliveryService::queueInitial($this->manifest->fresh());
    DB::rollBack();

    Notification::assertSentTimes(ManifestLoadSignedNotification::class, 0);
    expect(ManifestLoadDelivery::query()->count())->toBe(0);
});

test('R5.5: asunto, detalles, sin planta en la cadena, texto escapado y adjunto PDF', function () {
    $signed = $this->m->signBoth($this->manifest);
    $recipient = signedRecipient($this);

    $mail = (new ManifestLoadSignedNotification($recipient))->toMail(new AnonymousNotifiable);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe("Manifiesto de cargue firmado — {$signed->manifest_number}")
        ->and($html)->toContain($signed->manifest_number)
        ->toContain($this->m->s->generatorA->legal_name)
        ->toContain('Sede A')
        ->toContain($this->m->s->vehicle->plate_number)
        ->toContain(mb_substr($signed->pdfFile->file_hash_sha256, 0, 16))
        ->toContain('Planta Mosquera')
        ->and($mail->rawAttachments)->toHaveCount(1)
        ->and($mail->rawAttachments[0]['name'])->toBe("{$signed->manifest_number}.pdf")
        ->and($mail->rawAttachments[0]['options']['mime'])->toBe('application/pdf')
        ->and($mail->rawAttachments[0]['data'])->toBe(Storage::disk('manifests')->get($signed->pdfFile->storage_path));
});

test('D9/D10: en la cadena el correo no lleva la planta y el texto de otra organización sale escapado', function () {
    $this->m->s->generatorC->forceFill(['legal_name' => '<b>Hotel</b> [x](http://evil)'])->save();
    $this->m->withChainFlow();
    $chain = $this->m->signBoth($this->m->collect($this->m->pickupC));
    $recipient = ManifestLoadDeliveryRecipient::query()->whereHas('delivery', fn ($q) => $q->where('manifest_load_id', $chain->id))->whereNotNull('email')->firstOrFail();

    $html = (string) (new ManifestLoadSignedNotification($recipient))->toMail(new AnonymousNotifiable)->render();

    expect($html)->not->toContain('Planta Mosquera')
        ->not->toContain('<b>Hotel</b>')
        ->toContain('&lt;b&gt;Hotel&lt;/b&gt;');
});

test('R5.4: bytes alterados -> FAILED INTEGRITY_MISMATCH y no se envía', function () {
    Exceptions::fake();
    $signed = $this->m->signBoth($this->manifest);
    Storage::disk('manifests')->put($signed->pdfFile->storage_path, '%PDF-1.7 alterado');
    $recipient = signedRecipient($this);

    expect(fn () => (new ManifestLoadSignedNotification($recipient))->toMail(new AnonymousNotifiable))->toThrow(ManifestLoadIntegrityMismatch::class);

    expect($recipient->fresh()->status)->toBe('FAILED')
        ->and($recipient->fresh()->error)->toBe('INTEGRITY_MISMATCH');
});

test('US3-3: failed() -> FAILED con un código genérico, sin el mensaje de la excepción', function () {
    Exceptions::fake();
    $this->m->signBoth($this->manifest);
    $recipient = signedRecipient($this);

    (new ManifestLoadSignedNotification($recipient))->failed(new RuntimeException('smtp://usuario:clave@host ana.ruiz@clinica.test'));

    expect($recipient->fresh()->status)->toBe('FAILED')
        ->and($recipient->fresh()->error)->toBe('UNKNOWN')
        ->and($recipient->fresh()->failed_at)->not->toBeNull();
});

test('R5.3: el listener NotificationSent marca SENT con sent_at', function () {
    $this->m->signBoth($this->manifest);
    $recipient = signedRecipient($this);
    $notification = new ManifestLoadSignedNotification($recipient);

    (new MarkManifestLoadRecipientSent)->handle(new NotificationSent(new AnonymousNotifiable, $notification, 'mail'));

    expect($recipient->fresh()->status)->toBe('SENT')
        ->and($recipient->fresh()->sent_at)->not->toBeNull();
});

test('R5.3: si falla al encolar -> FAILED QUEUE_UNAVAILABLE y el manifiesto sigue SIGNED', function () {
    Exceptions::fake();
    $signed = $this->m->signBoth($this->manifest);
    $delivery = ManifestLoadDelivery::query()->sole();
    $delivery->recipients()->update(['status' => 'QUEUED', 'error' => null]);

    Notification::shouldReceive('send')->andThrow(new RuntimeException('cola caída'));
    ManifestLoadDeliveryService::dispatch($delivery);

    expect($delivery->recipients()->whereNotNull('email')->pluck('error')->unique()->all())->toBe(['QUEUE_UNAVAILABLE'])
        ->and($signed->fresh()->statusCode())->toBe('SIGNED');
});

test('R5.3: tries = 3 y backoff = [60, 300]', function () {
    $this->m->signBoth($this->manifest);
    $notification = new ManifestLoadSignedNotification(signedRecipient($this));

    expect($notification->tries)->toBe(3)
        ->and($notification->backoff)->toBe([60, 300]);
});
