<?php

use App\Events\CertificateAvailable;
use App\Events\CertificateCorrectionAnswered;
use App\Events\CertificateCorrectionRequested;
use App\Events\CertificatePendingEnablement;
use App\Listeners\NotifyCertificateCorrectionRequested;
use App\Models\Certificate;
use App\Models\CertificateDeliveryEvent;
use App\Models\InboxNotification;
use App\Notifications\CertificateAvailableNotification;
use App\Notifications\CertificateCorrectionAnsweredNotification;
use App\Notifications\CertificateCorrectionRequestedNotification;
use App\Notifications\CertificatePendingEnablementNotification;
use App\Services\Certificates\CertificateDeliveryService;
use App\Services\Certificates\CertificateReadiness;
use App\Services\Certificates\CertificateService;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CertificateScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\TreatmentScenario;

// Spec 021 (T023; FR-016, research R11, Clarification 24): avisos por
// correo, dirigidos por permiso, después del commit, sin adjunto y con el
// Markdown escapado.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->s = CertificateScenario::make($this);
});

function cer21IssueReal($test, array $case): Certificate
{
    $certificate = app(CertificateReadiness::class)->evaluate($case['request']->id, $test->s->gestor->id)['certificate'];

    // Spec 025 (T014, FR-011/FR-012): emitir exige los residuos tratados; las fechas y el
    // método salen de los tratamientos (antes se escribían a mano en el borrador).
    TreatmentScenario::treatCertificate($certificate);

    return CertificateService::issue($certificate->fresh(), $test->s->gestorAdmin, [
        'expected_version' => $certificate->fresh()->version,
        'signature' => ManifestLoadScenario::signaturePng(),
        'signer_name' => 'Laura Técnica',
        'signer_document_type' => 'CC',
        'signer_document_number' => '1020304050',
    ]);
}

test('spec 021 FR-016: al emitir con Subgestor, CertificatePendingEnablement al Subgestor (manage); nada al generador', function () {
    $certificate = cer21IssueReal($this, $this->s->chain);

    foreach ([$this->s->subgestorAdmin, $this->s->subgestorLogistics, $this->s->subgestorOperations] as $user) {
        Notification::assertSentTo($user, CertificatePendingEnablementNotification::class, fn ($notification) => $notification->details['uuid'] === $certificate->uuid);
    }

    Notification::assertNotSentTo($this->s->generator2Admin, CertificateAvailableNotification::class);
    Notification::assertNotSentTo($this->s->subgestorDriver, CertificatePendingEnablementNotification::class);
});

test('spec 021 FR-016: al emitir sin Subgestor, CertificateAvailable al generador (read)', function () {
    $certificate = cer21IssueReal($this, $this->s->direct);

    Notification::assertSentTo($this->s->generatorAdmin, CertificateAvailableNotification::class, fn ($notification) => $notification->details['uuid'] === $certificate->uuid);
    Notification::assertSentTo($this->s->generatorOperations, CertificateAvailableNotification::class);
    Notification::assertNotSentTo($this->s->parentAdmin, CertificateAvailableNotification::class);
    Notification::assertNotSentTo($this->s->gestorAdmin, CertificateAvailableNotification::class);
});

test('spec 021 FR-016 Clarification 24: al habilitar, CertificateAvailable al generador', function () {
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    CertificateDeliveryService::enable($pending, $this->s->subgestorAdmin, $pending->version);

    Notification::assertSentTo($this->s->generator2Admin, CertificateAvailableNotification::class);
});

test('spec 021 FR-016: pedir corrección avisa al gestor; responderla, al Subgestor', function () {
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    CertificateDeliveryService::requestCorrection($pending, $this->s->subgestorAdmin, $pending->version, 'Fecha errada');
    Notification::assertSentTo($this->s->gestorAdmin, CertificateCorrectionRequestedNotification::class);
    Notification::assertNotSentTo($this->s->generator2Admin, CertificateCorrectionRequestedNotification::class);

    CertificateDeliveryService::answerCorrection($pending, $this->s->gestorAdmin, $pending->fresh()->version, 'Es correcta');
    Notification::assertSentTo($this->s->subgestorLogistics, CertificateCorrectionAnsweredNotification::class);
});

test('spec 022 T023 FR-003: dos correcciones antes de procesar la cola dejan una notificación de bandeja por evento de entrega', function () {
    $this->seed(NotificationEventSeeder::class);
    Event::fake([CertificateCorrectionRequested::class, CertificateCorrectionAnswered::class]);
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    // Pedir, responder y volver a pedir antes de que el worker procese nada.
    CertificateDeliveryService::requestCorrection($pending, $this->s->subgestorAdmin, $pending->version, 'Fecha errada');
    CertificateDeliveryService::answerCorrection($pending, $this->s->gestorAdmin, $pending->fresh()->version, 'Es correcta');
    CertificateDeliveryService::requestCorrection($pending, $this->s->subgestorAdmin, $pending->fresh()->version, 'Sigue errada');

    $requestedIds = $pending->deliveryEvents()->where('event_type', CertificateDeliveryEvent::CORRECTION_REQUESTED)->orderBy('id')->pluck('id')->all();
    $requested = Event::dispatched(CertificateCorrectionRequested::class)->map(fn (array $args) => $args[0]);
    expect($requested->pluck('deliveryEventId')->all())->toBe($requestedIds);

    // Ahora el worker procesa los listeners en orden.
    $requested->each(fn (CertificateCorrectionRequested $event) => app(NotifyCertificateCorrectionRequested::class)->handle($event));

    $keys = InboxNotification::query()->where('user_id', $this->s->gestorAdmin->id)->orderBy('id')->pluck('event_key')->all();
    expect($keys)->toBe(array_map(fn (int $id) => "certificate.correction_requested:{$pending->uuid}:{$id}", $requestedIds));
});

test('spec 021 R11: los eventos llevan organización y permiso, y salen después del commit', function () {
    Event::fake([CertificateAvailable::class, CertificatePendingEnablement::class, CertificateCorrectionRequested::class, CertificateCorrectionAnswered::class]);
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    try {
        DB::transaction(function () use ($pending) {
            CertificateDeliveryService::enable($pending, $this->s->subgestorAdmin, $pending->version);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    Event::assertNotDispatched(CertificateAvailable::class);

    CertificateDeliveryService::enable($pending->fresh(), $this->s->subgestorAdmin, $pending->fresh()->version);

    Event::assertDispatched(CertificateAvailable::class, fn (CertificateAvailable $event) => $event->certificateId === $pending->id
        && $event->organizationId === $this->s->generator2->id
        && $event->permission === 'certificates.read');
});

test('spec 021 FR-016: el correo va en cola, sin adjunto, con enlace y el Markdown escapado; sin notas', function () {
    $this->s->generator2->forceFill(['legal_name' => 'Gen [Mala](http://x.test) *dos*'])->save();
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    CertificateDeliveryService::requestCorrection($pending, $this->s->subgestorAdmin, $pending->version, 'Nota secreta 3001234567');

    Notification::assertSentTo($this->s->gestorAdmin, CertificateCorrectionRequestedNotification::class, function ($notification) use ($pending) {
        /** @var MailMessage $mail */
        $mail = $notification->toMail($this->s->gestorAdmin);
        $rendered = mailText((string) $mail->render());

        expect($notification)->toBeInstanceOf(ShouldQueue::class)
            ->and($notification->afterCommit)->toBeTrue()
            ->and($mail->attachments)->toBe([])
            ->and($mail->rawAttachments)->toBe([])
            ->and($rendered)->toContain('Gen [Mala](http://x.test) *dos*')
            ->and($rendered)->not->toContain('href="http://x.test"')
            ->and($rendered)->not->toContain('3001234567')
            ->and($mail->actionUrl)->toEndWith("/admin/certificates/{$pending->uuid}");

        return true;
    });
});

test('spec 021 FR-016: el contenido de cada correo', function (string $notificationClass, string $subject) {
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);
    $notification = new $notificationClass([
        'uuid' => $pending->uuid,
        'certificate_code' => $pending->certificate_code,
        'service_request_code' => 'SOL-1',
        'generator' => 'Generador',
        'branch' => 'Sede',
        'gestor' => 'Gestor',
        'issued_at' => $pending->issued_at->toIso8601ZuluString(),
    ]);
    $mail = $notification->toMail($this->s->gestorAdmin);
    $rendered = mailText((string) $mail->render());

    expect($mail->subject)->toStartWith($subject)
        ->and($mail->subject)->toContain($pending->certificate_code)
        ->and($rendered)->toContain('SOL-1');
})->with([
    [CertificatePendingEnablementNotification::class, 'Tienes un certificado por habilitar'],
    [CertificateAvailableNotification::class, 'Tienes un certificado disponible'],
    [CertificateCorrectionRequestedNotification::class, 'Te pidieron corregir un certificado'],
    [CertificateCorrectionAnsweredNotification::class, 'El gestor respondió la corrección'],
]);

test('spec 021 FR-016: un fallo del correo no revierte la entrega', function () {
    Notification::shouldReceive('send')->andThrow(new RuntimeException('SMTP caído'));
    Notification::shouldReceive('route')->andThrow(new RuntimeException('SMTP caído'));
    $pending = $this->s->certificate($this->s->chain, ['pendingEnablement']);

    // En los tests la cola es `sync`: el listener corre al confirmar la transacción y su
    // excepción sube; en producción corre en el worker. Lo que importa: la entrega ya quedó.
    try {
        CertificateDeliveryService::enable($pending, $this->s->subgestorAdmin, $pending->version);
    } catch (RuntimeException) {
    }

    expect($pending->fresh()->delivery_status)->toBe(Certificate::DELIVERY_AVAILABLE)
        ->and($pending->fresh()->made_available_by)->toBe($this->s->subgestorAdmin->id);
});
