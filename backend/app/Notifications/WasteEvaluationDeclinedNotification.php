<?php

namespace App\Notifications;

use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxKeys;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Aviso a quien hizo la solicitud de que el destinatario la declinó (spec 006,
 * FR-014): el Generador cuando se declina la raíz, o el Subgestor cuando el
 * Gestor declina su reenvío. En ese segundo caso el Generador no recibe nada
 * hasta que el Subgestor decida (US5-3).
 */
class WasteEvaluationDeclinedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $recipientName,
        private readonly string $reason,
        private readonly bool $isForward,
        private readonly ?WasteEvaluationRequest $evaluationRequest = null,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $wasteLabel = $this->escapedWasteLabel($this->waste);
        $next = $this->isForward
            ? 'Puede reenviar la solicitud a otro de sus Gestores vinculados o declinarla ante el Generador.'
            : 'Puede pedir la evaluación a otro Gestor o Subgestor vinculado.';

        return (new MailMessage)
            ->subject("Solicitud de evaluación declinada: {$this->waste->name}")
            ->greeting('Hola,')
            ->line($this->escapeMarkdown($this->recipientName)." declinó la evaluación del residuo {$wasteLabel}.")
            ->line(MailBlock::details([
                'Residuo' => $this->plainWasteLabel($this->waste),
                'Declinada por' => $this->recipientName,
                'Motivo' => $this->reason,
            ], 'Evaluación declinada'))
            ->line($next);
    }

    /**
     * Spec 022 (data-model §3, FR-002): sin el motivo. Al Subgestor (reenvío)
     * lo lleva a su solicitud raíz; al Generador, al residuo.
     */
    public function toInbox(): InboxMessage
    {
        $parentId = $this->evaluationRequest?->parent_request_id;

        return new InboxMessage(
            eventCode: 'waste_evaluation.declined',
            params: ['recipient' => $this->recipientName, 'waste' => InboxKeys::waste($this->waste)],
            entityType: 'WASTE_EVALUATION_REQUEST',
            entityUuid: $this->evaluationRequest?->uuid,
            href: $this->isForward && $parentId !== null ? '/admin/evaluation-requests/'.$parentId : '/admin/wastes/'.$this->waste->id,
            eventKey: $this->evaluationRequest === null
                ? 'waste_evaluation.declined:waste:'.$this->waste->id.':'.now()->getTimestamp()
                : 'waste_evaluation.declined:'.$this->evaluationRequest->id,
        );
    }
}
