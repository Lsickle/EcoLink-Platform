<?php

namespace App\Listeners\MailHistory;

use App\Services\MailHistory\MailHistoryRecorder;
use Illuminate\Mail\Events\MessageSending;
use Throwable;

/**
 * Spec 024 (research R1, FR-001/FR-002): entrada por destinatario y evento
 * ATTEMPT justo antes de entregar el mensaje al servidor de correo. Nunca
 * devuelve `false` (cancelaría el envío) ni lanza (FR-005).
 */
class RecordMailAttempt
{
    public function __construct(private readonly MailHistoryRecorder $recorder) {}

    public function handle(MessageSending $event): void
    {
        try {
            $this->recorder->messageSending($event);
        } catch (Throwable) {
            // FR-005: el historial nunca impide un envío.
        }
    }
}
