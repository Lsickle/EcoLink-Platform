<?php

namespace App\Listeners\MailHistory;

use App\Services\MailHistory\MailContext;
use Illuminate\Notifications\Events\NotificationSending;
use Throwable;

/**
 * Spec 024 (research R1): deja en el contexto del proceso la notificación y
 * su destinatario, para que `MessageSending` sepa la clase, el usuario y la
 * organización. Nunca devuelve `false` (eso cancelaría el envío) ni lanza.
 */
class RememberMailNotification
{
    public function handle(NotificationSending $event): void
    {
        try {
            if ($event->channel === 'mail' && is_string($event->notification->id ?? null)) {
                MailContext::remember($event->notification->id, $event->notification, $event->notifiable);
            }
        } catch (Throwable) {
            // FR-005: el historial nunca impide un envío.
        }
    }
}
