<?php

namespace App\Listeners\MailHistory;

use App\Services\MailHistory\MailContext;
use Illuminate\Queue\Events\JobProcessing;
use Throwable;

/**
 * Spec 024 (FR-002): cuándo se encoló el job que corre, para el evento "en
 * cola" de la línea de tiempo (`createdAt` del payload de Laravel).
 */
class TrackMailJobQueuedAt
{
    public function handle(JobProcessing $event): void
    {
        try {
            $createdAt = $event->job->payload()['createdAt'] ?? null;
            MailContext::setJobQueuedAt(is_int($createdAt) ? $createdAt : null);
        } catch (Throwable) {
            MailContext::setJobQueuedAt(null);
        }
    }
}
