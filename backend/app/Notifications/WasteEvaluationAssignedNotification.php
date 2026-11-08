<?php

namespace App\Notifications;

use App\Models\Waste;
use App\Notifications\Concerns\EscapesMarkdown;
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
class WasteEvaluationAssignedNotification extends Notification implements ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Waste $waste,
        private readonly string $gestorName,
        private readonly ?string $treatmentName,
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
}
