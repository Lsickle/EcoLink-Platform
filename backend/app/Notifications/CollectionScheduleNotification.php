<?php

namespace App\Notifications;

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
class CollectionScheduleNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public const EVENT_CONFIRMED = 'CONFIRMED';

    public const EVENT_UPDATED = 'UPDATED';

    public const EVENT_REMOVED = 'REMOVED';

    public const EVENT_CANCELLED = 'CANCELLED';

    public const EVENT_NOT_COLLECTED = 'NOT_COLLECTED';

    /**
     * Spec 016 (decisión 4, R8): reasignación del recorrido (vehículo,
     * conductor o auxiliar) o traspaso de la recolección a otro recorrido
     * (recorrido y, si cambia, fecha). Nunca lleva el motivo (aclaración 10).
     *
     * Aclaración 28: UN correo por Generador con la lista de sus servicios
     * afectados (`details.services`, cada uno con la forma de los demás
     * eventos más `changes` y `assistant`) y `details.reception_cancelled`:
     * si en el mismo traspaso se canceló la cita de recepción que conocía
     * por quedar vacía la Solicitud de Descargue (aclaración 13); en ese caso
     * no recibe además el correo aparte de la cita cancelada.
     */
    public const EVENT_REASSIGNED = 'REASSIGNED';

    /** Spec 022: código del tipo de aviso por evento (data-model §3). */
    public const INBOX_CODES = [
        self::EVENT_CONFIRMED => 'collection.scheduled',
        self::EVENT_UPDATED => 'collection.rescheduled',
        self::EVENT_REMOVED => 'collection.removed',
        self::EVENT_CANCELLED => 'collection.cancelled',
        self::EVENT_NOT_COLLECTED => 'collection.not_collected',
        self::EVENT_REASSIGNED => 'collection.reassigned',
    ];

    /** Spec 022: segundo del aviso, para la clave de la bandeja (data-model §3, †). */
    public readonly int $occurredAt;

    /**
     * @param  array{
     *     service_request_id: int, request_code: string, carrier_name: string, date: string|null, window: string|null,
     *     plate: string|null, driver: string|null, items: list<string>, changes?: list<string>, reason?: string|null,
     *     assistant?: string|null
     * }|array{carrier_name: string, services: list<array<string, mixed>>, reception_cancelled: bool}  $details  la segunda forma, solo REASSIGNED (aclaración 28)
     */
    public function __construct(
        public readonly string $event,
        public readonly array $details,
    ) {
        // Spec 016 (R8): en cola, solo si la transacción que lo origina se confirma.
        $this->afterCommit();
        $this->occurredAt = now()->getTimestamp();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        if ($this->event === self::EVENT_REASSIGNED) {
            return $this->reassignedMail();
        }

        $code = $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', $this->details['request_code']) ?? ''));

        [$subject, $opening] = match ($this->event) {
            self::EVENT_UPDATED => ['Recolección reprogramada', "Cambió la recolección de su Solicitud de Cargue {$code}."],
            self::EVENT_REMOVED => ['Recolección retirada', "La recolección de su Solicitud de Cargue {$code} se retiró del recorrido; sus residuos vuelven a quedar pendientes de programar."],
            self::EVENT_CANCELLED => ['Recolección cancelada', "Se canceló el recorrido que iba a recoger los residuos de su Solicitud de Cargue {$code}; vuelven a quedar pendientes de programar."],
            self::EVENT_REASSIGNED => ['Cambio en la recolección', "Cambió el transporte de la recolección de su Solicitud de Cargue {$code}."],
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
                'Auxiliar' => $this->details['assistant'] ?? null,
                'Motivo' => $this->details['reason'] ?? null,
            ], 'Detalle de la recolección'));

        if (($this->details['changes'] ?? []) !== []) {
            $mail->line('Qué cambió:')->line(MailBlock::bullets($this->details['changes']));
        }

        if ($this->details['items'] !== [] && in_array($this->event, [self::EVENT_CONFIRMED, self::EVENT_UPDATED, self::EVENT_REASSIGNED], true)) {
            $mail->line('Residuos que se recogen:')->line(MailBlock::bullets($this->details['items']));
        }

        return $mail
            ->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/service-requests/'.$this->details['service_request_id'])
            ->line('Entre a '.config('app.name').' para ver el detalle.');
    }

    /**
     * Spec 016 (aclaración 28): un correo con todos los servicios del
     * Generador que tocó la reasignación o el traspaso. Sin la planta ni
     * otras paradas (D9) y sin el motivo (aclaración 10).
     */
    private function reassignedMail(): MailMessage
    {
        $services = $this->details['services'] ?? [];
        $codes = array_map(fn (array $service) => (string) $service['request_code'], $services);
        $escaped = implode(', ', array_map(fn (string $code) => $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', $code) ?? '')), $codes));
        $single = count($services) === 1;

        $mail = (new MailMessage)
            ->subject(($single ? 'Cambio en la recolección — ' : 'Cambio en sus recolecciones — ').implode(', ', $codes))
            ->greeting('Hola,')
            ->line($single
                ? "Cambió el transporte de la recolección de su Solicitud de Cargue {$escaped}."
                : "Cambió el transporte de las recolecciones de sus Solicitudes de Cargue {$escaped}.");

        foreach ($services as $service) {
            $mail->line(MailBlock::details([
                'Transportador' => $this->details['carrier_name'] ?? null,
                'Fecha' => $service['date'] ?? null,
                'Franja' => $service['window'] ?? null,
                'Vehículo' => $service['plate'] ?? null,
                'Conductor' => $service['driver'] ?? null,
                'Auxiliar' => $service['assistant'] ?? null,
            ], 'Solicitud '.$service['request_code']));

            if (($service['changes'] ?? []) !== []) {
                $mail->line('Qué cambió:')->line(MailBlock::bullets($service['changes']));
            }

            if (($service['items'] ?? []) !== []) {
                $mail->line('Residuos que se recogen:')->line(MailBlock::bullets($service['items']));
            }
        }

        if ($this->details['reception_cancelled'] ?? false) {
            $mail->line(MailBlock::note('Además, se canceló la cita de recepción en planta que estaba prevista para estos residuos: ya no llegan con esa solicitud de descargue.'));
        }

        $frontend = rtrim((string) config('app.frontend_url'), '/');

        return $mail
            ->action($single ? 'Ver la solicitud' : 'Ver mis solicitudes', $single ? $frontend.'/admin/service-requests/'.$services[0]['service_request_id'] : $frontend.'/admin/service-requests')
            ->line('Entre a '.config('app.name').' para ver el detalle.');
    }

    /**
     * Spec 022 (data-model §3, FR-002): sin conductor, auxiliar, placa,
     * residuos ni motivo; solo los códigos de las solicitudes y el
     * transportador.
     */
    public function toInbox(): InboxMessage
    {
        $code = self::INBOX_CODES[$this->event] ?? 'collection.scheduled';
        $services = $this->event === self::EVENT_REASSIGNED ? ($this->details['services'] ?? []) : [$this->details];
        $requestIds = array_values(array_unique(array_map(fn (array $service) => (int) $service['service_request_id'], $services)));
        $single = count($requestIds) === 1;

        return new InboxMessage(
            eventCode: $code,
            params: [
                'request_code' => $services[0]['request_code'] ?? '',
                'request_codes' => implode(', ', array_map(fn (array $service) => (string) $service['request_code'], $services)),
                'carrier' => $this->details['carrier_name'] ?? '',
            ],
            entityType: 'SERVICE_REQUEST',
            entityUuid: null,
            href: $single ? '/admin/service-requests/'.$requestIds[0] : '/admin/service-requests',
            eventKey: InboxKeys::content($code, $single ? $requestIds[0] : 'multi', $this->details, $this->occurredAt),
        );
    }
}
