<?php

namespace App\Listeners\MailHistory;

use App\Services\MailHistory\MailHistoryRecorder;
use Illuminate\Mail\Events\MessageSent;
use Throwable;

/** Spec 024 (research R1, FR-002): el servidor de correo aceptó el mensaje. */
class RecordMailAccepted
{
    public function __construct(private readonly MailHistoryRecorder $recorder) {}

    public function handle(MessageSent $event): void
    {
        try {
            $this->recorder->messageSent($event);
        } catch (Throwable) {
            // FR-005: el historial nunca impide un envío.
        }
    }
}
