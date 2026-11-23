<?php

namespace App\Notifications;

use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Spec 019 (US1, T016; research R8, contracts §8, FR-024 y FR-025): aviso a
 * la organización a la que le toca responder una conciliación bilateral, al
 * abrirla o al contraproponer. Lo envía `ConciliationService` por
 * `OrganizationNotifier` (permiso `conciliations.manage`, con respaldo al
 * correo de la organización).
 *
 * Lleva el número, el recorrido, tratamiento · gestor, la cantidad propuesta,
 * la organización que propone y el enlace al detalle. Nunca el motivo ni las
 * evidencias. Viaja con datos ya resueltos; en cola y después del commit.
 */
class ConciliationAwaitingResponseNotification extends Notification implements ShouldQueue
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
            ->subject('Conciliación de peso por responder — '.$this->details['reference_number'])
            ->greeting('Hola,')
            ->line("La conciliación de peso {$number} espera la respuesta de su organización.")
            ->line(MailBlock::details(ConciliationMail::rows($this->details, 'Cantidad propuesta', 'Propone'), 'Conciliación de peso'))
            ->line(MailBlock::note('Puede aceptar la propuesta o responder con otra cantidad. El motivo y las evidencias se ven en el detalle.'))
            ->action('Ver la conciliación', ConciliationMail::url($this->details['uuid']));
    }
}
