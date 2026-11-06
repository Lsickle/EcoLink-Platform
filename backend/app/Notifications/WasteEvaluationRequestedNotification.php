<?php

namespace App\Notifications;

use App\Models\Waste;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al DESTINATARIO de una solicitud de evaluación (spec 006, FR-015;
 * WF-WST-001 "WasteSubmitted" del diagrama canónico): un Generador se la pidió
 * (raíz) o un Subgestor se la reenvió. Al Gestor de un reenvío se le nombra al
 * Subgestor como solicitante, nunca al Generador (R8).
 */
class WasteEvaluationRequestedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $requesterName,
        private readonly bool $isForward,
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
        $wasteLabel = $this->waste->code !== null
            ? "\"{$this->waste->name}\" ({$this->waste->code})"
            : "\"{$this->waste->name}\"";
        $verb = $this->isForward ? 'le reenvió' : 'le solicitó';

        return (new MailMessage)
            ->subject("Nueva solicitud de evaluación: {$this->waste->name}")
            ->greeting('Hola,')
            ->line("{$this->requesterName} {$verb} la evaluación del residuo {$wasteLabel}.")
            ->line('Entre a EcoLink, revise el residuo y asigne el tratamiento viable, o decline la solicitud indicando el motivo.');
    }
}
