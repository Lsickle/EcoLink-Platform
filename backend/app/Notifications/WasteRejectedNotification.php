<?php

namespace App\Notifications;

use App\Models\Waste;
use App\Notifications\Concerns\EscapesMarkdown;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso al GENERADOR de que le pidieron corregir un residuo (WF-WST-014,
 * DEC|REV -> BR; decisión del usuario, 2026-11-05).
 *
 * Desde ese mismo día la corrección la pide quien evalúa (el Gestor vinculado)
 * o el personal de EcoLink, no el dueño: sin este correo el Generador solo se
 * enteraría entrando a mirar. Mismo patrón que
 * `ServiceRequestDecidedNotification`: un "no" no cierra el caso, así que el
 * correo dice qué puede hacer.
 */
class WasteRejectedNotification extends Notification implements ShouldQueue
{
    use EscapesMarkdown, Queueable;

    /**
     * @param  string  $requestedBy  razón social del Gestor, o "EcoLink" si la pidió el personal de la plataforma
     */
    public function __construct(
        private readonly Waste $waste,
        private readonly string $requestedBy,
        private readonly string $reason,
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

        return (new MailMessage)
            ->subject("Le pidieron corregir el residuo {$this->waste->name}")
            ->greeting('Hola,')
            ->line("{$this->requestedBy} pidió corregir el residuo {$wasteLabel}.")
            ->line('Motivo: '.$this->escapeMarkdown($this->reason))
            ->line('El residuo volvió a Borrador: puede corregirlo y volver a declararlo, o inactivarlo si ya no aplica.');
    }
}
