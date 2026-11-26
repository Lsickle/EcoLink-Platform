<?php

namespace App\Notifications\Contracts;

use App\Notifications\Inbox\InboxMessage;

/**
 * Spec 022 (research R2): una notificación de negocio que además deja una
 * notificación en la bandeja de sus destinatarios. No es un canal de
 * `via()`: el punto de envío llama a `InboxNotifier` con sus propios
 * destinatarios (el correo filtra los correos placeholder y cae a la
 * organización; la bandeja no).
 */
interface InboxNotification
{
    public function toInbox(): InboxMessage;
}
