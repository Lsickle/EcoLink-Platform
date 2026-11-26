<?php

namespace App\Notifications;

use App\Models\Organization;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Spec 020 (US4, T041; research R9, contracts §8, FR-020b): aviso a la
 * transportadora Subgestor de que tiene un descargue por distribuir. Lo envía
 * `NotifyWeightDistributionPending` por `OrganizationNotifier`.
 *
 * Lleva la ruta, la planta, la fecha de pesaje, el total a distribuir y el
 * enlace a la matriz; ningún dato de los generadores. Los nombres los
 * escriben otros tenants: van en `MailBlock` (escapado HTML), y lo que va en
 * Markdown se escapa con `EscapesMarkdown`. En cola y después del commit.
 */
class WeightDistributionPendingNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    /**
     * @param  array{uuid: string, route_code: string|null, plant: string|null, receiving_organization: string|null, weighed_at: string|null, total_base_kg: string}  $details
     */
    public function __construct(public readonly array $details)
    {
        $this->afterCommit();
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
        $route = $this->details['route_code'];
        $weighedAt = $this->details['weighed_at'] === null
            ? null
            : Carbon::parse($this->details['weighed_at'])->setTimezone(Organization::DEFAULT_TIMEZONE)->format('Y-m-d H:i');

        return (new MailMessage)
            ->subject('Tienes un descargue por distribuir'.($route === null ? '' : ' — '.$route))
            ->greeting('Hola,')
            ->line('Un descargue de su organización ya tiene la base de todos sus grupos y espera que distribuya el peso entre los generadores.')
            ->line(MailBlock::details([
                'Recorrido' => $route,
                'Planta' => $this->details['plant'],
                'Gestor receptor' => $this->details['receiving_organization'],
                'Pesaje' => $weighedAt,
                'Total a distribuir' => ConciliationMail::formatKg($this->details['total_base_kg']),
            ], 'Descargue'))
            ->line(MailBlock::note('Puede distribuirlo en pantalla o con la plantilla de Excel. Nada queda confirmado hasta que confirme la distribución.'))
            ->action('Distribuir el descargue', rtrim((string) config('app.frontend_url'), '/').'/admin/weight-distributions/'.$this->details['uuid']);
    }

    /** Spec 022 (data-model §3). */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'weight_distribution.pending',
            params: ['route_code' => $this->details['route_code'] ?? ''],
            entityType: 'WEIGHT_DISTRIBUTION',
            entityUuid: $this->details['uuid'],
            href: '/admin/weight-distributions/'.$this->details['uuid'],
            eventKey: 'weight_distribution.pending:'.$this->details['uuid'],
        );
    }
}
