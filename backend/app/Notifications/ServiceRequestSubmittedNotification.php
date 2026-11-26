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
 * Aviso al DESTINATARIO de que tiene una Solicitud de Cargue por evaluar.
 *
 * Hasta 2026-08-19 el módulo no tenía ninguna notificación: una solicitud
 * enviada solo se descubría si alguien entraba a mirar. No se podía arreglar
 * antes porque no había a quién avisar -- el destino se deducía de los
 * tratamientos de cada ítem y podían ser varios Gestores a la vez. Con el
 * destinatario único en la cabecera, sí lo hay.
 *
 * Spec 011 (FR-020): va al destinatario escogido (Gestor o Subgestor); en la
 * cadena el Gestor NO lo recibe -- le llega
 * `ServiceRequestIntermediaryApprovedNotification` cuando el Subgestor
 * aprueba. La decisión es sobre la solicitud completa. FR-030: dice si el
 * servicio es exclusivo.
 *
 * NO se revela el detalle de los residuos: el correo dice que hay algo que
 * evaluar y dónde verlo. El detalle vive tras la autenticación, con su propio
 * control de acceso.
 *
 * Mismo criterio `ShouldQueue` + un solo canal `mail` que el resto de
 * notificaciones del proyecto.
 */
class ServiceRequestSubmittedNotification extends Notification implements InboxNotification, ShouldQueue
{
    // Revisión de seguridad T031 (B3): nombres escritos por otra organización.
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly WasteServiceRequest $serviceRequest,
        private readonly string $generatorName,
        private readonly int $itemsCount,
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
        $residuos = $this->itemsCount === 1 ? '1 residuo' : "{$this->itemsCount} residuos";

        return (new MailMessage)
            ->subject("Nueva Solicitud de Cargue: {$this->serviceRequest->request_code}")
            ->greeting('Hola,')
            ->line('"'.$this->escapeMarkdown($this->generatorName)."\" le envió la Solicitud de Cargue {$this->serviceRequest->request_code}, con {$residuos}.")
            ->line(MailBlock::details([
                'Solicitud' => $this->serviceRequest->request_code,
                'Generador' => $this->generatorName,
                'Residuos' => $residuos,
                'Servicio exclusivo' => $this->serviceRequest->is_exclusive_service ? 'Sí' : null,
            ], 'Solicitud por evaluar'))
            ->line('Queda a la espera de su decisión: la solicitud se aprueba o se rechaza completa.')
            ->when($this->serviceRequest->id !== null, fn (MailMessage $mail) => $mail->action('Revisar la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->serviceRequest->id))
            ->line('Entre a '.config('app.name').' para revisarla.');
    }

    /** Spec 022 (data-model §3): sin datos de los residuos. */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'service_request.submitted',
            params: ['generator' => $this->generatorName, 'request_code' => $this->serviceRequest->request_code],
            entityType: 'SERVICE_REQUEST',
            entityUuid: $this->serviceRequest->uuid,
            href: '/admin/service-requests/'.$this->serviceRequest->id,
            eventKey: 'service_request.submitted:'.$this->serviceRequest->id.':'.InboxKeys::timestamp($this->serviceRequest->updated_at),
        );
    }
}
