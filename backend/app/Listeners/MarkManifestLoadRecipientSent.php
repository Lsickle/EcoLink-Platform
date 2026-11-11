<?php

namespace App\Listeners;

use App\Notifications\ManifestLoadSignedNotification;
use Illuminate\Notifications\Events\NotificationSent;

/**
 * Spec 013 (FR-017, research R5.3): cuando sale el correo del manifiesto
 * firmado, su destinatario queda SENT. Registrado por el descubrimiento
 * automático de listeners (`app/Listeners`), igual que
 * `MarkReceptionScheduleRecipientSent`.
 */
class MarkManifestLoadRecipientSent
{
    public function handle(NotificationSent $event): void
    {
        if ($event->notification instanceof ManifestLoadSignedNotification) {
            $event->notification->markSent();
        }
    }
}
