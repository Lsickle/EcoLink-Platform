<?php

namespace App\Notifications;

use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Spec 012 (FR-021, FR-023, FR-024, FR-028, research R13, T052): aviso al
 * GENERADOR sobre la recolección de su solicitud en un recorrido.
 *
 * Eventos: CONFIRMED (recorrido confirmado o recolección agregada a un
 * Confirmado), UPDATED (reprogramación que lo afecta: qué cambió), REMOVED
 * (recolección quitada), CANCELLED (recorrido cancelado, con motivo) y
 * NOT_COLLECTED (con motivo).
 *
 * Remitente = la organización que programa (en la cadena, el Subgestor;
 * nunca el Gestor). No menciona la planta ni otras paradas del recorrido
 * (máscara de las specs 006/011, D9). Viaja con un arreglo de datos ya
 * resueltos (no modelos) para que el correo en cola diga lo que pasó al
 * momento del evento. Plantilla EcoLink 360: lo escrito por otra
 * organización lo escapa `MailBlock` como HTML.
 */
class CollectionScheduleNotification extends Notification implements ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public const EVENT_CONFIRMED = 'CONFIRMED';

    public const EVENT_UPDATED = 'UPDATED';

    public const EVENT_REMOVED = 'REMOVED';

    public const EVENT_CANCELLED = 'CANCELLED';

    public const EVENT_NOT_COLLECTED = 'NOT_COLLECTED';

    /**
     * @param  array{
     *     service_request_id: int, request_code: string, carrier_name: string, date: string|null, window: string|null,
     *     plate: string|null, driver: string|null, items: list<string>, changes?: list<string>, reason?: string|null
     * }  $details
     */
    public function __construct(
        public readonly string $event,
        public readonly array $details,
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
        $code = $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', $this->details['request_code']) ?? ''));

        [$subject, $opening] = match ($this->event) {
            self::EVENT_UPDATED => ['Recolección reprogramada', "Cambió la recolección de su Solicitud de Cargue {$code}."],
            self::EVENT_REMOVED => ['Recolección retirada', "La recolección de su Solicitud de Cargue {$code} se retiró del recorrido; sus residuos vuelven a quedar pendientes de programar."],
            self::EVENT_CANCELLED => ['Recolección cancelada', "Se canceló el recorrido que iba a recoger los residuos de su Solicitud de Cargue {$code}; vuelven a quedar pendientes de programar."],
            self::EVENT_NOT_COLLECTED => ['Residuos no recogidos', "Los residuos de su Solicitud de Cargue {$code} no se recogieron; vuelven a quedar pendientes de programar."],
            default => ['Recolección programada', "Ya está programada la recolección de su Solicitud de Cargue {$code}."],
        };

        $mail = (new MailMessage)
            ->subject("{$subject} — ".$this->details['request_code'])
            ->greeting('Hola,')
            ->line($opening)
            ->line(MailBlock::details([
                'Solicitud' => $this->details['request_code'],
                'Transportador' => $this->details['carrier_name'],
                'Fecha' => $this->details['date'],
                'Franja' => $this->details['window'],
                'Vehículo' => $this->details['plate'],
                'Conductor' => $this->details['driver'],
                'Motivo' => $this->details['reason'] ?? null,
            ], 'Detalle de la recolección'));

        if (($this->details['changes'] ?? []) !== []) {
            $mail->line('Qué cambió:')->line(MailBlock::bullets($this->details['changes']));
        }

        if ($this->details['items'] !== [] && in_array($this->event, [self::EVENT_CONFIRMED, self::EVENT_UPDATED], true)) {
            $mail->line('Residuos que se recogen:')->line(MailBlock::bullets($this->details['items']));
        }

        return $mail
            ->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->details['service_request_id'])
            ->line('Entre a '.config('app.name').' para ver el detalle.');
    }
}
