<?php

namespace App\Notifications;

use App\Models\WasteServiceRequest;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxKeys;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso de que una Solicitud de Cargue quedó resuelta (Aprobada o Rechazada).
 *
 * El otro extremo de `ServiceRequestSubmittedNotification`: sin esto, quien
 * envía una solicitud tampoco se entera de que le respondieron.
 *
 * Spec 011 (FR-022, research R7): la decisión es sobre la solicitud completa.
 *   - Al GENERADOR, siempre; se le nombra a su contraparte (spec 006, FR-013).
 *   - En la cadena, copia al SUBGESTOR (`$forIntermediary`) cuando decidió el
 *     Gestor en el paso final.
 * El rechazo trae el motivo (FR-002) en una tabla `MailBlock`: lo escribe otra
 * organización, así que se escapa como HTML y llega literal.
 *
 * Un rechazo NO es el final del camino -- la solicitud se puede reabrir
 * (`REJECTED -> DRAFT`, D-S23, `ServiceRequestController::reopen()`), así que
 * el correo lo dice en vez de dejar al Generador creyendo que perdió el
 * trabajo.
 */
class ServiceRequestDecidedNotification extends Notification implements InboxNotification, ShouldQueue
{
    // Revisión de seguridad T031 (B3): nombres escritos por otra organización.
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly WasteServiceRequest $serviceRequest,
        private readonly string $counterpartyName,
        private readonly bool $approved,
        private readonly ?string $rejectionReason = null,
        private readonly bool $forIntermediary = false,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // Dos formas distintas a proposito: el asunto la usa como PARTICIPIO
        // ("fue rechazada", concuerda con "solicitud") y el cuerpo como VERBO
        // conjugado ("rechazo la solicitud"). Reutilizar una sola producia
        // "EcoTrata rechazada la solicitud" -- detectado leyendo el correo real
        // en Mailpit, no por los tests, que solo comprueban que se envio.
        $participio = $this->approved ? 'aprobada' : 'rechazada';
        $verbo = $this->approved ? 'aprobó' : 'rechazó';
        $code = $this->serviceRequest->request_code;

        $message = (new MailMessage)
            ->subject($this->forIntermediary
                ? "La Solicitud de Cargue {$code} fue {$participio} por el Gestor"
                : "Su Solicitud de Cargue {$code} fue {$participio}")
            ->greeting('Hola,')
            ->line($this->forIntermediary
                ? '"'.$this->escapeMarkdown($this->counterpartyName)."\" {$verbo} en el paso final la Solicitud de Cargue {$code}, que usted había aprobado."
                : '"'.$this->escapeMarkdown($this->counterpartyName)."\" {$verbo} la Solicitud de Cargue {$code}.")
            ->line(MailBlock::details([
                'Solicitud' => $code,
                'Decisión' => $this->approved ? 'Aprobada' : 'Rechazada',
                'Decidida por' => $this->counterpartyName,
                'Motivo del rechazo' => $this->approved ? null : $this->rejectionReason,
                // FR-030: la marca de servicio exclusivo también en los correos.
                'Servicio exclusivo' => $this->serviceRequest->is_exclusive_service ? 'Sí' : null,
            ], 'Resultado de la solicitud'))
            ->when($this->serviceRequest->id !== null, fn (MailMessage $mail) => $mail->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->serviceRequest->id));

        if ($this->approved) {
            return $message->line('El siguiente paso es la programación de la recolección.');
        }

        if ($this->forIntermediary) {
            return $message->line('El Generador puede corregir la solicitud y volver a enviarla; empezará de nuevo por su aprobación.');
        }

        return $message->line(MailBlock::note('Un rechazo no cierra el caso: la solicitud se puede corregir y volver a enviar.'));
    }

    /** Spec 022 (data-model §3, FR-002): sin el motivo del rechazo. */
    public function toInbox(): InboxMessage
    {
        $code = $this->approved ? 'service_request.approved' : 'service_request.rejected';

        return new InboxMessage(
            eventCode: $code,
            params: ['counterparty' => $this->counterpartyName, 'request_code' => $this->serviceRequest->request_code],
            entityType: 'SERVICE_REQUEST',
            entityUuid: $this->serviceRequest->uuid,
            href: '/admin/service-requests/'.$this->serviceRequest->id,
            eventKey: $code.':'.$this->serviceRequest->id.':'.InboxKeys::timestamp($this->serviceRequest->decided_at),
        );
    }
}
