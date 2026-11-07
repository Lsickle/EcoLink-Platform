<?php

namespace App\Listeners;

use App\Notifications\ReceptionScheduleNotification;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Spec 010 (FR-017, research R3): cuando sale el correo de "Notificar
 * agendamiento", su destinatario queda SENT. Registrado por el
 * descubrimiento automático de listeners de Laravel (`app/Listeners`).
 */
class MarkReceptionScheduleRecipientSent
{
    public function handle(NotificationSent $event): void
    {
        if ($event->notification instanceof ReceptionScheduleNotification) {
            $event->notification->markSent();
        }
    }
}
