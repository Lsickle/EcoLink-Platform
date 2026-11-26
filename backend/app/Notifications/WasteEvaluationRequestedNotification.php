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
 * Aviso al DESTINATARIO de una solicitud de evaluación (spec 006, FR-015;
 * WF-WST-001 "WasteSubmitted" del diagrama canónico): un Generador se la pidió
 * (raíz) o un Subgestor se la reenvió. Al Gestor de un reenvío se le nombra al
 * Subgestor como solicitante, nunca al Generador (R8).
 */
class WasteEvaluationRequestedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $requesterName,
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
        $verb = $this->isForward ? 'le reenvió' : 'le solicitó';

        return (new MailMessage)
            ->subject("Nueva solicitud de evaluación: {$this->waste->name}")
            ->greeting('Hola,')
            ->line($this->escapeMarkdown($this->requesterName)." {$verb} la evaluación del residuo {$wasteLabel}.")
            ->line(MailBlock::details([
                'Residuo' => $this->plainWasteLabel($this->waste),
                $this->isForward ? 'Reenviada por' : 'Solicitada por' => $this->requesterName,
            ], 'Solicitud de evaluación'))
            ->line('Entre a '.config('app.name').' y elija una opción:')
            ->line(MailBlock::bullets([
                'Revise el residuo y asigne el tratamiento viable.',
                'O decline la solicitud indicando el motivo.',
            ]));
    }

    /**
     * Spec 022 (data-model §3, FR-002, Clarification 16): el residuo por su nombre y código. En un
     * reenvío, `$evaluationRequest` es la solicitud hija del Gestor.
     */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'waste_evaluation.requested',
            params: ['requester' => $this->requesterName, 'waste' => InboxKeys::waste($this->waste)],
            entityType: 'WASTE_EVALUATION_REQUEST',
            entityUuid: $this->evaluationRequest?->uuid,
            href: $this->evaluationRequest === null ? null : '/admin/evaluation-requests/'.$this->evaluationRequest->id,
            eventKey: $this->evaluationRequest === null
                ? 'waste_evaluation.requested:waste:'.$this->waste->id.':'.now()->getTimestamp()
                : 'waste_evaluation.requested:'.$this->evaluationRequest->id,
        );
    }
}
