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
 * Spec 011 (FR-021, research R7): en la cadena, el Subgestor aprobó el primer
 * paso de la Solicitud de Cargue. Va SOLO al Gestor que trata los residuos,
 * que recién ahora ve la solicitud (FR-011) y debe dar la aprobación final.
 *
 * Decisión del usuario (2026-11-09): el Generador NO recibe este correo. Para
 * él la solicitud sigue "En revisión" y recibe un único correo, el de la
 * decisión final, a nombre del Subgestor: no percibe dos aprobaciones de la
 * misma organización.
 *
 * Sin detalle de residuos (FR-023): qué solicitud, quién decidió, el resultado
 * y dónde verla. Los nombres que escribe otra organización van en
 * `MailBlock` (escape HTML) o escapados como Markdown en las líneas.
 */
class ServiceRequestIntermediaryApprovedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly WasteServiceRequest $serviceRequest,
        private readonly string $subgestorName,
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
        $code = $this->serviceRequest->request_code;

        return (new MailMessage)
            ->subject("Solicitud de Cargue {$code} pendiente de su aprobación final")
            ->greeting('Hola,')
            ->line('"'.$this->escapeMarkdown($this->subgestorName)."\" aprobó la Solicitud de Cargue {$code}. Ahora le corresponde a usted aprobarla o rechazarla.")
            ->line(MailBlock::details([
                'Solicitud' => $code,
                'Generador' => $this->serviceRequest->organization?->legal_name,
                'Aprobada por' => $this->subgestorName,
                'Estado' => 'Aprobada por el Subgestor',
                // FR-030: la marca de servicio exclusivo también en los correos.
                'Servicio exclusivo' => $this->serviceRequest->is_exclusive_service ? 'Sí' : null,
            ], 'Solicitud por aprobar'))
            ->when($this->serviceRequest->id !== null, fn (MailMessage $mail) => $mail->action(
                'Revisar la solicitud',
                rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->serviceRequest->id,
            ));
    }

    /** Spec 022 (data-model §3). */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'service_request.intermediary_approved',
            params: ['subgestor' => $this->subgestorName, 'request_code' => $this->serviceRequest->request_code],
            entityType: 'SERVICE_REQUEST',
            entityUuid: $this->serviceRequest->uuid,
            href: '/admin/service-requests/'.$this->serviceRequest->id,
            eventKey: 'service_request.intermediary_approved:'.$this->serviceRequest->id.':'.InboxKeys::timestamp($this->serviceRequest->intermediary_decided_at),
        );
    }
}
