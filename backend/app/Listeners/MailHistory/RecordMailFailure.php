<?php

namespace App\Listeners\MailHistory;

use App\Services\MailHistory\MailHistoryRecorder;
use Illuminate\Notifications\Events\NotificationFailed;
use Throwable;

/**
 * Spec 024 (research R1, FR-002): cada intento fallido de una notificación de
 * correo (en cola o síncrona) queda como FAILED con su motivo. Reemplaza a
 * `JobExceptionOccurred`/`JobFailed` del research: lleva el id de la
 * notificación y la excepción, así que no hace falta rastrear el job.
 */
class RecordMailFailure
{
    public function __construct(private readonly MailHistoryRecorder $recorder) {}

    public function handle(NotificationFailed $event): void
    {
        try {
            $this->recorder->notificationFailed($event);
        } catch (Throwable) {
            // FR-005: el historial nunca impide un envío.
        }
    }
}
