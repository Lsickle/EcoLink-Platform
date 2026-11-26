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
 * Aviso al SUBGESTOR de que el Gestor al que le reenvió la solicitud ya
 * asignó el tratamiento (spec 006, FR-012). Solo va al Subgestor, que conoce
 * al Gestor; el Generador no recibe este correo.
 */
class WasteEvaluationAssignedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $gestorName,
        private readonly ?string $treatmentName,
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

        $message = (new MailMessage)
            ->subject("Tratamiento asignado: {$this->waste->name}")
            ->greeting('Hola,')
            ->line($this->escapeMarkdown($this->gestorName)." asignó un tratamiento al residuo {$wasteLabel} que usted le reenvió.")
            ->line(MailBlock::details([
                'Residuo' => $this->plainWasteLabel($this->waste),
                'Gestor' => $this->gestorName,
                'Tratamiento' => $this->treatmentName,
            ], 'Tratamiento asignado'));

        return $message
            ->line('La evaluación sigue su curso. Faltan:')
            ->line(MailBlock::bullets(['La aprobación técnica del Gestor.', 'Después, su aprobación técnica.']));
    }

    /**
     * Spec 022 (data-model §3, FR-002, Clarification 16). `$evaluationRequest`
     * es la hija (S -> G); el enlace va a la raíz, que es la del Subgestor.
     */
    public function toInbox(): InboxMessage
    {
        $rootId = $this->evaluationRequest?->parent_request_id ?? $this->evaluationRequest?->id;

        return new InboxMessage(
            eventCode: 'waste_evaluation.assigned',
            params: ['gestor' => $this->gestorName, 'waste' => InboxKeys::waste($this->waste), 'treatment' => InboxKeys::treatment($this->treatmentName)],
            entityType: 'WASTE_EVALUATION_REQUEST',
            entityUuid: $this->evaluationRequest?->uuid,
            href: $rootId === null ? null : '/admin/evaluation-requests/'.$rootId,
            eventKey: $this->evaluationRequest === null
                ? 'waste_evaluation.assigned:waste:'.$this->waste->id.':'.now()->getTimestamp()
                : 'waste_evaluation.assigned:'.$this->evaluationRequest->id,
        );
    }
}
