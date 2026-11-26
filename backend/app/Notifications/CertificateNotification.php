<?php

namespace App\Notifications;

use App\Models\Certificate;
use App\Models\Organization;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Spec 021 (T026; FR-016, research R11): base de los cuatro correos del
 * certificado. En cola y después del commit, SIN adjuntar el PDF (Clarification
 * 16) y SIN notas ni motivos (Clarification 28): solo número, solicitud,
 * generador y sede, gestor, fecha de emisión y el enlace al detalle. Los
 * nombres los escriben otras organizaciones: van en `MailBlock` (escapado
 * HTML) y lo que va en Markdown (el asunto) se escapa con `EscapesMarkdown`.
 *
 * @phpstan-type CertificateMailDetails array{uuid: string, certificate_code: ?string, service_request_code: ?string, generator: ?string, branch: ?string, gestor: ?string, issued_at: ?string, version_number?: int, delivery_event_id?: int|null}
 */
abstract class CertificateNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    /**
     * @param  CertificateMailDetails  $details
     */
    public function __construct(public readonly array $details)
    {
        $this->afterCommit();
    }

    /**
     * @param  int|null  $deliveryEventId  Spec 022 (T023, FR-003): el evento de entrega que originó el aviso
     *                                     (correcciones); no el último al correr el listener en cola.
     * @return CertificateMailDetails
     */
    public static function detailsFor(Certificate $certificate, ?int $deliveryEventId = null): array
    {
        $certificate->loadMissing(['serviceRequest:id,request_code', 'generatorOrganization:id,legal_name', 'generatorBranch:id,name', 'gestorOrganization:id,legal_name']);

        return [
            'uuid' => $certificate->uuid,
            'certificate_code' => $certificate->certificate_code,
            'service_request_code' => $certificate->serviceRequest?->request_code,
            'generator' => $certificate->generatorOrganization?->legal_name,
            'branch' => $certificate->generatorBranch?->name,
            'gestor' => $certificate->gestorOrganization?->legal_name,
            'issued_at' => $certificate->issued_at?->toIso8601ZuluString(),
            // Spec 022 (data-model §3): para la clave de la bandeja; el correo no los usa.
            'version_number' => (int) $certificate->version_number,
            'delivery_event_id' => $deliveryEventId,
        ];
    }

    /** Spec 022: código del tipo de aviso (data-model §3). */
    abstract protected function inboxCode(): string;

    /** Spec 022: las correcciones son por evento de entrega; las demás, por versión. */
    protected function inboxKeysByDeliveryEvent(): bool
    {
        return false;
    }

    abstract protected function subjectPrefix(): string;

    abstract protected function intro(): string;

    abstract protected function actionLabel(): string;

    protected function closingNote(): ?string
    {
        return null;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $code = $this->details['certificate_code'];
        $issuedAt = $this->details['issued_at'] === null
            ? null
            : Carbon::parse($this->details['issued_at'])->setTimezone(Organization::DEFAULT_TIMEZONE)->format('Y-m-d H:i');

        $mail = (new MailMessage)
            ->subject($this->subjectPrefix().($code === null ? '' : ' — '.$code))
            ->greeting('Hola,')
            ->line($this->intro())
            ->line(MailBlock::details([
                'Número' => $code,
                'Solicitud de servicio' => $this->details['service_request_code'],
                'Generador' => $this->details['generator'],
                'Sede' => $this->details['branch'],
                'Gestor que emite' => $this->details['gestor'],
                'Emitido' => $issuedAt,
            ], 'Certificado'));

        if ($this->closingNote() !== null) {
            $mail->line(MailBlock::note($this->closingNote()));
        }

        return $mail->action($this->actionLabel(), rtrim((string) config('app.frontend_url'), '/').'/admin/certificates/'.$this->details['uuid']);
    }

    /** Spec 022 (data-model §3, FR-002): número y gestor emisor; sin notas. */
    public function toInbox(): InboxMessage
    {
        $code = $this->inboxCode();
        $occurrence = $this->inboxKeysByDeliveryEvent()
            ? ':'.($this->details['delivery_event_id'] ?? 0)
            : ':v'.($this->details['version_number'] ?? 1);

        return new InboxMessage(
            eventCode: $code,
            params: ['certificate_code' => $this->details['certificate_code'] ?? '', 'gestor' => $this->details['gestor'] ?? ''],
            entityType: 'CERTIFICATE',
            entityUuid: $this->details['uuid'],
            href: '/admin/certificates/'.$this->details['uuid'],
            eventKey: $code.':'.$this->details['uuid'].$occurrence,
        );
    }
}
