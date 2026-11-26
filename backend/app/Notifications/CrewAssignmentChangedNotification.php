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
 * Spec 016 (US5, decisión 4, FR-012; research R8, T018): aviso al
 * conductor o auxiliar que ENTRA a un recorrido o que SALE de él por una
 * reasignación, o que SIGUE en él cuando cambia su vehículo o su compañero
 * (CHANGED, aclaración 29). Va a la cuenta ligada a la ficha
 * (`CollectionRouteCrew::accountReady()`).
 *
 * Lleva el recorrido, la fecha, la calidad (CONDUCTOR | AUXILIAR) y, al que
 * entra, el vehículo. Sin el motivo (aclaración 19, T020, M3; Ley 1581):
 * solo lo ven Logística/Administrador del transportador y la auditoría. En
 * cola y después del commit.
 */
class CrewAssignmentChangedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public const ENTERED = 'ENTERED';

    public const LEFT = 'LEFT';

    /**
     * Spec 016 (aclaración 29): a quien SIGUE en su puesto en un transbordo o
     * cambio de tripulación, con lo que cambió para él (`changes`: Vehículo,
     * Conductor, Auxiliar o Sin auxiliar), la placa vigente y su compañero.
     */
    public const CHANGED = 'CHANGED';

    /** Spec 022: segundo del aviso, para la clave de la bandeja (data-model §3, †). */
    public readonly int $occurredAt;

    /**
     * `keeps_read_only` (LEFT, aclaración 27): si conserva la solo lectura
     * (`CollectionRoutePolicy::isPastCrewOf()`); solo entonces el correo lo dice.
     *
     * @param  array{route_id: int, route_code: string, date: string|null, plate: string|null, capacity: string, keeps_read_only?: bool, changes?: list<string>, driver?: string|null, assistant?: string|null}  $details
     */
    public function __construct(
        public readonly string $direction,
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
        $code = $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', (string) $this->details['route_code']) ?? ''));
        $capacity = $this->details['capacity'] === 'AUXILIAR' ? 'auxiliar' : 'conductor';
        $entered = $this->direction === self::ENTERED;
        $frontend = rtrim((string) config('app.frontend_url'), '/');

        if ($this->direction === self::CHANGED) {
            return $this->changedMail($code, $capacity, $frontend);
        }

        $left = "Ya no es {$capacity} del recorrido {$code}.";

        if ($this->details['keeps_read_only'] ?? false) {
            $left .= ' Conserva en solo lectura lo que ejecutó y los manifiestos que firmó.';
        }

        return (new MailMessage)
            ->subject(($entered ? 'Nueva asignación al recorrido ' : 'Ya no está asignado al recorrido ').$this->details['route_code'])
            ->greeting('Hola,')
            ->line($entered
                ? "Lo asignaron como {$capacity} del recorrido {$code}. Desde ahora lo ejecuta y firma usted."
                : $left)
            ->line(MailBlock::details([
                'Recorrido' => $this->details['route_code'],
                'Fecha' => $this->details['date'],
                'Vehículo' => $entered ? $this->details['plate'] : null,
            ], 'Detalle del recorrido'))
            ->action($entered ? 'Ver el recorrido' : 'Ver mis recorridos', $entered ? "{$frontend}/admin/collection-routes/{$this->details['route_id']}" : "{$frontend}/admin/my-routes");
    }

    /** Aclaración 29: sigue en su puesto; qué cambió para él, sin el motivo. */
    private function changedMail(string $code, string $capacity, string $frontend): MailMessage
    {
        $isDriver = $this->details['capacity'] !== 'AUXILIAR';
        $partner = $isDriver
            ? ['Auxiliar' => $this->details['assistant'] ?? 'Sin auxiliar']
            : ['Conductor' => $this->details['driver'] ?? null];

        return (new MailMessage)
            ->subject('Cambio en el recorrido '.$this->details['route_code'])
            ->greeting('Hola,')
            ->line("Cambió el recorrido {$code}, en el que usted sigue como {$capacity}.")
            ->line(MailBlock::details([
                'Recorrido' => $this->details['route_code'],
                'Fecha' => $this->details['date'],
                'Vehículo' => $this->details['plate'],
                ...$partner,
            ], 'Detalle del recorrido'))
            ->line('Qué cambió:')
            ->line(MailBlock::bullets($this->details['changes'] ?? []))
            ->action('Ver el recorrido', "{$frontend}/admin/collection-routes/{$this->details['route_id']}");
    }

    /** Spec 022 (data-model §3, FR-002): sin el compañero ni la placa. */
    public function toInbox(): InboxMessage
    {
        $code = match ($this->direction) {
            self::ENTERED => 'crew.assigned',
            self::LEFT => 'crew.unassigned',
            default => 'crew.changed',
        };

        return new InboxMessage(
            eventCode: $code,
            params: ['capacity' => $this->details['capacity'] === 'AUXILIAR' ? 'auxiliar' : 'conductor', 'route_code' => $this->details['route_code']],
            entityType: 'TRANSPORT_ROUTE',
            entityUuid: null,
            href: $this->direction === self::LEFT ? '/admin/my-routes' : '/admin/collection-routes/'.$this->details['route_id'],
            eventKey: InboxKeys::content($code, (int) $this->details['route_id'], $this->details, $this->occurredAt),
        );
    }
}
