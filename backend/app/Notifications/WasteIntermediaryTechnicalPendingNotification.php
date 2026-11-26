<?php

namespace App\Notifications;

use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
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
 * Spec 008 (R8): aviso al SUBGESTOR de que el Gestor ya aprobó lo técnico en
 * una cadena y ahora falta su propia aprobación técnica para que el residuo
 * quede Aprobado. Mismo patrón que los correos de la spec 006; los nombres
 * van escapados (`EscapesMarkdown`).
 */
class WasteIntermediaryTechnicalPendingNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $gestorName,
        private readonly ?string $treatmentName,
        private readonly ?WasteTreatmentApproval $treatmentApproval = null,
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
            ->subject("Aprobación técnica pendiente: {$this->waste->name}")
            ->greeting('Hola,')
            ->line($this->escapeMarkdown($this->gestorName)." aprobó técnicamente el tratamiento del residuo {$wasteLabel} que usted le reenvió.")
            ->line(MailBlock::details([
                'Residuo' => $this->plainWasteLabel($this->waste),
                'Aprobado por' => $this->gestorName,
                'Tratamiento' => $this->treatmentName,
            ], 'Aprobación técnica pendiente'));

        return $message->line('Falta su aprobación técnica para que el residuo quede Aprobado y pueda usarse en Solicitudes de Servicio.');
    }

    /** Spec 022 (data-model §3, FR-002, Clarification 16). */
    public function toInbox(): InboxMessage
    {
        $approval = $this->treatmentApproval;

        return new InboxMessage(
            eventCode: 'waste.intermediary_technical_pending',
            params: ['gestor' => $this->gestorName, 'waste' => InboxKeys::waste($this->waste), 'treatment' => InboxKeys::treatment($this->treatmentName)],
            entityType: 'WASTE_TREATMENT_APPROVAL',
            entityUuid: $approval?->uuid,
            href: $approval === null ? '/admin/wastes/'.$this->waste->id : '/admin/treatment-approvals/'.$approval->id,
            eventKey: $approval === null
                ? 'waste.intermediary_technical_pending:waste:'.$this->waste->id.':'.now()->getTimestamp()
                : 'waste.intermediary_technical_pending:'.$approval->id.':'.InboxKeys::timestamp($approval->technical_approved_at),
        );
    }
}
