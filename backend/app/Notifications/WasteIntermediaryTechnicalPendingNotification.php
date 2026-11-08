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
 * Spec 008 (R8): aviso al SUBGESTOR de que el Gestor ya aprobó lo técnico en
 * una cadena y ahora falta su propia aprobación técnica para que el residuo
 * quede Aprobado. Mismo patrón que los correos de la spec 006; los nombres
 * van escapados (`EscapesMarkdown`).
 */
class WasteIntermediaryTechnicalPendingNotification extends Notification implements ShouldQueue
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
}
