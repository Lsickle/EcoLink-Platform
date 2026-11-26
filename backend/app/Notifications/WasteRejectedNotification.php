<?php

namespace App\Notifications;

use App\Models\Waste;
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
 * Aviso al GENERADOR de que le pidieron corregir un residuo (WF-WST-014,
 * DEC|REV -> BR; decisión del usuario, 2026-11-05).
 *
 * Desde ese mismo día la corrección la pide quien evalúa (el Gestor vinculado)
 * o el personal de EcoLink, no el dueño: sin este correo el Generador solo se
 * enteraría entrando a mirar. Mismo patrón que
 * `ServiceRequestDecidedNotification`: un "no" no cierra el caso, así que el
 * correo dice qué puede hacer.
 */
class WasteRejectedNotification extends Notification implements InboxNotification, ShouldQueue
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
        $wasteLabel = $this->escapedWasteLabel($this->waste);

        return (new MailMessage)
            ->subject("Le pidieron corregir el residuo {$this->waste->name}")
            ->greeting('Hola,')
            ->line($this->escapeMarkdown($this->requestedBy)." pidió corregir el residuo {$wasteLabel}.")
            ->line(MailBlock::details([
                'Residuo' => $this->plainWasteLabel($this->waste),
                'Solicitado por' => $this->requestedBy,
                'Motivo' => $this->reason,
                'Estado actual' => 'Borrador',
            ], 'Corrección solicitada'))
            ->line('El residuo volvió a Borrador. Puede:')
            ->line(MailBlock::bullets([
                'Corregirlo y volver a declararlo.',
                'O inactivarlo, si ya no aplica.',
            ]))
            ->action('Ver el residuo', rtrim((string) config('app.frontend_url'), '/').'/admin/wastes/'.$this->waste->id);
    }

    /** Spec 022 (data-model §3, FR-002): sin el motivo. */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'waste.rejected',
            params: ['requester' => $this->requestedBy, 'waste' => InboxKeys::waste($this->waste)],
            entityType: 'WASTE',
            entityUuid: $this->waste->uuid,
            href: '/admin/wastes/'.$this->waste->id,
            eventKey: 'waste.rejected:'.$this->waste->id.':'.InboxKeys::timestamp($this->waste->updated_at),
        );
    }
}
