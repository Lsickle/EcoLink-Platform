<?php

namespace App\Notifications;

use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Spec 019 (US1, T016; research R8, contracts §8, FR-024 y FR-025): aviso de
 * que se aceptó una propuesta y la conciliación quedó acordada. Va al usuario
 * que hizo la propuesta aceptada o, si ya no está activo, a su organización
 * (`OrganizationNotifier`, permiso `conciliations.manage`).
 *
 * Nunca el motivo ni las evidencias. Viaja con datos ya resueltos; en cola y
 * después del commit.
 */
class ConciliationAgreedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    /**
     * @param  array{uuid: string, reference_number: string, route_code: string|null, treatment: string|null, gestor: string|null, quantity_kg: string, organization: string|null}  $details
     */
    public function __construct(public readonly array $details)
    {
        $this->afterCommit();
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
        $number = $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', $this->details['reference_number']) ?? ''));

        return (new MailMessage)
            ->subject('Conciliación de peso acordada — '.$this->details['reference_number'])
            ->greeting('Hola,')
            ->line("Se aceptó la propuesta y la conciliación de peso {$number} quedó acordada.")
            ->line(MailBlock::details(ConciliationMail::rows($this->details, 'Cantidad acordada', 'Aceptó'), 'Conciliación de peso'))
            ->action('Ver la conciliación', ConciliationMail::url($this->details['uuid']));
    }

    /** Spec 022 (data-model §3): se acuerda una sola vez. */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'conciliation.agreed',
            params: ['reference_number' => $this->details['reference_number']],
            entityType: 'CONCILIATION',
            entityUuid: $this->details['uuid'],
            href: '/admin/conciliations/'.$this->details['uuid'],
            eventKey: 'conciliation.agreed:'.$this->details['uuid'],
        );
    }
}
