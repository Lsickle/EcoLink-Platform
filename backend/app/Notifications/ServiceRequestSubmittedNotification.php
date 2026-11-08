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
 * Aviso al DESTINATARIO de que tiene una solicitud por evaluar.
 *
 * Hasta 2026-08-19 el módulo no tenía ninguna notificación: una solicitud
 * enviada solo se descubría si alguien entraba a mirar. No se podía arreglar
 * antes porque no había a quién avisar -- el destino se deducía de los
 * tratamientos de cada ítem y podían ser varios Gestores a la vez. Con el
 * destinatario único en la cabecera, sí lo hay.
 *
 * NO se revela el detalle de los residuos: el correo dice que hay algo que
 * evaluar y dónde verlo. El detalle vive tras la autenticación, con su propio
 * control de acceso.
 *
 * Mismo criterio `ShouldQueue` + un solo canal `mail` que el resto de
 * notificaciones del proyecto.
 */
class ServiceRequestSubmittedNotification extends Notification implements ShouldQueue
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
            ->subject("Nueva solicitud de servicio: {$this->serviceRequest->request_code}")
            ->greeting('Hola,')
            ->line('"'.$this->escapeMarkdown($this->generatorName)."\" le envió la solicitud de servicio {$this->serviceRequest->request_code}, con {$residuos}.")
            ->line(MailBlock::details([
                'Solicitud' => $this->serviceRequest->request_code,
                'Generador' => $this->generatorName,
                'Residuos' => $residuos,
            ], 'Solicitud por evaluar'))
            ->line('Queda a la espera de su evaluación: cada residuo se acepta o se rechaza por separado.')
            ->when($this->serviceRequest->id !== null, fn (MailMessage $mail) => $mail->action('Revisar la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->serviceRequest->id))
            ->line('Entre a '.config('app.name').' para revisarla.');
    }
}
