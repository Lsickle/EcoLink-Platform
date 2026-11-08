<?php

namespace App\Notifications;

use App\Models\WasteServiceRequest;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al GENERADOR de que su solicitud quedó resuelta.
 *
 * El otro extremo de `ServiceRequestSubmittedNotification`: sin esto, quien
 * envía una solicitud tampoco se entera de que le respondieron.
 *
 * Un rechazo NO es el final del camino -- la solicitud se puede reabrir
 * (`REJECTED -> DRAFT`, D-S23, `ServiceRequestController::reopen()`), así que
 * el correo lo dice en vez de dejar al Generador creyendo que perdió el
 * trabajo.
 */
class ServiceRequestDecidedNotification extends Notification implements ShouldQueue
{
    // Revisión de seguridad T031 (B3): nombres escritos por otra organización.
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly WasteServiceRequest $serviceRequest,
        private readonly string $counterpartyName,
        private readonly bool $approved,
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

        $message = (new MailMessage)
            ->subject("Su solicitud {$this->serviceRequest->request_code} fue {$participio}")
            ->greeting('Hola,')
            ->line('"'.$this->escapeMarkdown($this->counterpartyName)."\" {$verbo} la solicitud de servicio {$this->serviceRequest->request_code}.")
            ->line(MailBlock::details([
                'Solicitud' => $this->serviceRequest->request_code,
                'Decisión' => $this->approved ? 'Aprobada' : 'Rechazada',
                'Evaluada por' => $this->counterpartyName,
            ], 'Resultado de la evaluación'))
            ->when($this->serviceRequest->id !== null, fn (MailMessage $mail) => $mail->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->serviceRequest->id));

        if ($this->approved) {
            return $message->line('El siguiente paso es la programación de la recolección.');
        }

        return $message
            ->line('Puede consultar en '.config('app.name').' el motivo indicado en cada residuo.')
            ->line(MailBlock::note('Un rechazo no cierra el caso: la solicitud se puede corregir y volver a enviar.'));
    }
}
