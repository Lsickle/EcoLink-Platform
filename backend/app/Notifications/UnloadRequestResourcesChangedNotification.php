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
 * Spec 016 (US5, decisión 4, aclaraciones 8, 10 y 13; research R8, T018):
 * aviso a la PLANTA de que cambió una Solicitud de Descargue de un recorrido.
 *
 * Eventos:
 *   - RESOURCES_CHANGED: la UR vigente tomó el vehículo o la tripulación de
 *     una reasignación (aclaración 8: la aprobación y la cita siguen);
 *   - LINES_ADDED / LINES_REMOVED: un traspaso le agregó o le quitó
 *     recolecciones;
 *   - CANCELLED: quedó sin líneas tras un traspaso y se canceló, con su cita
 *     liberada (aclaración 13).
 *
 * Va a LOGÍSTICA, ADMINISTRADOR y OPERACIONES de la organización dueña de la
 * sede receptora (`CollectionRouteReassignmentNotifier`). Lleva solo lo que
 * la planta ya ve en su UR (número, placa, conductor, auxiliar). Nunca el
 * motivo de la reasignación (aclaración 10). Viaja con datos ya resueltos;
 * en cola y después del commit.
 */
class UnloadRequestResourcesChangedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public const EVENT_RESOURCES_CHANGED = 'RESOURCES_CHANGED';

    public const EVENT_LINES_ADDED = 'LINES_ADDED';

    public const EVENT_LINES_REMOVED = 'LINES_REMOVED';

    public const EVENT_CANCELLED = 'CANCELLED';

    /** Spec 022: segundo del aviso, para la clave de la bandeja (data-model §3, †). */
    public readonly int $occurredAt;

    /** Estado de la aprobación en el correo: aprobada, pendiente o sin aprobación en EcoLink (externa). */
    public const APPROVAL_APPROVED = 'APPROVED';

    public const APPROVAL_PENDING = 'PENDING';

    /** UR que esperan la decisión de la planta (o del intermediario). */
    private const PENDING_STATUSES = ['DRAFT', 'SUBMITTED', 'INTERMEDIARY_APPROVED'];

    /**
     * Ajuste de la prueba en navegador (spec 016): `approval` (APPROVED |
     * PENDING | null) y `has_appointment` (cita vigente; en CANCELLED, si se
     * liberó una) deciden la nota del correo, para no afirmar una cita o una
     * aprobación que no existe.
     *
     * @param  array{unload_request_id: int, request_number: string, plate: string|null, driver: string|null, assistant: string|null, approval?: string|null, has_appointment?: bool}  $details
     */
    public function __construct(
        public readonly string $event,
        public readonly array $details,
    ) {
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
        $number = $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', (string) $this->details['request_number']) ?? ''));

        [$subject, $opening] = match ($this->event) {
            self::EVENT_LINES_ADDED => ['Recolecciones agregadas', "La solicitud de descargue {$number} recibió recolecciones traspasadas desde otro recorrido."],
            self::EVENT_LINES_REMOVED => ['Recolecciones retiradas', "Algunas recolecciones de la solicitud de descargue {$number} pasaron a otro recorrido y ya no llegan con ella."],
            self::EVENT_CANCELLED => ['Solicitud de descargue cancelada', "La solicitud de descargue {$number} se canceló: sus recolecciones pasaron a otro recorrido."],
            default => ['Cambio de vehículo o tripulación', "Cambió el vehículo o la tripulación con que llegará la solicitud de descargue {$number}."],
        };
        $note = $this->note();

        $mail = (new MailMessage)
            ->subject("{$subject} — ".$this->details['request_number'])
            ->greeting('Hola,')
            ->line($opening)
            ->line(MailBlock::details([
                'Solicitud' => $this->details['request_number'],
                'Vehículo' => $this->details['plate'],
                'Conductor' => $this->details['driver'],
                'Auxiliar' => $this->details['assistant'],
            ], 'Solicitud de descargue'));

        if ($note !== null) {
            $mail->line(MailBlock::note($note));
        }

        return $mail->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/').'/admin/unload-requests/'.$this->details['unload_request_id']);
    }

    /** Estado de la aprobación para el correo, a partir del código de estado de la UR. */
    public static function approvalState(?string $statusCode): ?string
    {
        return match (true) {
            $statusCode === 'APPROVED' => self::APPROVAL_APPROVED,
            in_array($statusCode, self::PENDING_STATUSES, true) => self::APPROVAL_PENDING,
            default => null,
        };
    }

    /** La nota sigue el estado real: aprobada o no, con cita o sin ella. */
    private function note(): ?string
    {
        $hasAppointment = (bool) ($this->details['has_appointment'] ?? false);

        if ($this->event === self::EVENT_CANCELLED) {
            return $hasAppointment ? 'Su cita de recepción quedó liberada.' : null;
        }

        return match ($this->details['approval'] ?? null) {
            self::APPROVAL_APPROVED => $hasAppointment
                ? 'La aprobación y la cita de recepción siguen vigentes.'
                : 'La aprobación sigue vigente. La solicitud aún no tiene cita de recepción.',
            self::APPROVAL_PENDING => $hasAppointment
                ? 'La solicitud sigue pendiente de aprobación y su cita de recepción sigue vigente.'
                : 'La solicitud sigue pendiente de aprobación.',
            default => $hasAppointment ? 'La cita de recepción sigue vigente.' : null,
        };
    }

    /** Spec 022 (data-model §3, FR-002): sin placa ni tripulación. */
    public function toInbox(): InboxMessage
    {
        $code = match ($this->event) {
            self::EVENT_LINES_ADDED => 'unload_request.lines_added',
            self::EVENT_LINES_REMOVED => 'unload_request.lines_removed',
            self::EVENT_CANCELLED => 'unload_request.cancelled',
            default => 'unload_request.resources_changed',
        };

        return new InboxMessage(
            eventCode: $code,
            params: ['request_number' => $this->details['request_number']],
            entityType: 'UNLOAD_REQUEST',
            entityUuid: null,
            href: '/admin/unload-requests/'.$this->details['unload_request_id'],
            eventKey: InboxKeys::content($code, (int) $this->details['unload_request_id'], $this->details, $this->occurredAt),
        );
    }
}
