<?php

namespace App\Listeners\MailHistory;

use App\Services\MailHistory\MailContext;
use Illuminate\Notifications\Events\NotificationSent;

/** Spec 024 (research R1): libera el contexto de un envío que ya terminó. */
class ForgetMailNotification
{
    public function handle(NotificationSent $event): void
    {
        if ($event->channel === 'mail') {
            MailContext::forget(is_string($event->notification->id ?? null) ? $event->notification->id : null);
        }
    }
}
