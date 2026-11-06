<?php

namespace App\Notifications;

use App\Models\Waste;
use App\Notifications\Concerns\EscapesMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso a quien hizo la solicitud de que el destinatario la declinó (spec 006,
 * FR-014): el Generador cuando se declina la raíz, o el Subgestor cuando el
 * Gestor declina su reenvío. En ese segundo caso el Generador no recibe nada
 * hasta que el Subgestor decida (US5-3).
 */
class WasteEvaluationDeclinedNotification extends Notification implements ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $recipientName,
        private readonly string $reason,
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
        $next = $this->isForward
            ? 'Puede reenviar la solicitud a otro de sus Gestores vinculados o declinarla ante el Generador.'
            : 'Puede pedir la evaluación a otro Gestor o Subgestor vinculado.';

        return (new MailMessage)
            ->subject("Solicitud de evaluación declinada: {$this->waste->name}")
            ->greeting('Hola,')
            ->line("{$this->recipientName} declinó la evaluación del residuo {$wasteLabel}.")
            ->line('Motivo: '.$this->escapeMarkdown($this->reason))
            ->line($next);
    }
}
