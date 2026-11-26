<?php

namespace App\Notifications;

use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Spec 012 (edge case "Solicitud cancelada por el Generador después de
 * programada", research R13, T055): aviso a Logística y Administración de la
 * organización que programa de que una recolección se quitó del recorrido
 * (Borrador o Confirmado) o quedó cancelada (En ruta) porque el Generador
 * canceló su Solicitud de Cargue. Plantilla EcoLink 360; lo escrito por otra
 * organización lo escapa `MailBlock`.
 */
class CollectionRemovedByGeneratorNotification extends Notification implements InboxNotification, ShouldQueue
{
    use Queueable;

    /**
     * @param  array{route_id: int, route_code: string, request_code: string, generator_name: string, in_route: bool}  $details
     */
    public function __construct(public readonly array $details) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $outcome = $this->details['in_route']
            ? 'La recolección quedó cancelada en el recorrido, que ya está En ruta.'
            : 'La recolección se quitó del recorrido y sus Solicitudes de Descargue se actualizaron.';

        return (new MailMessage)
            ->subject('Solicitud cancelada por el Generador — '.$this->details['route_code'])
            ->greeting('Hola,')
            ->line('El Generador canceló una Solicitud de Cargue que estaba en uno de sus recorridos.')
            ->line(MailBlock::details([
                'Recorrido' => $this->details['route_code'],
                'Solicitud' => $this->details['request_code'],
                'Generador' => $this->details['generator_name'],
            ], 'Recolección afectada'))
            ->line(MailBlock::note($outcome))
            ->action('Ver el recorrido', rtrim((string) config('app.frontend_url'), '/').'/admin/collection-routes/'.$this->details['route_id']);
    }

    /** Spec 022 (data-model §3). */
    public function toInbox(): InboxMessage
    {
        return new InboxMessage(
            eventCode: 'collection.removed_by_generator',
            params: ['generator' => $this->details['generator_name'], 'request_code' => $this->details['request_code'], 'route_code' => $this->details['route_code']],
            entityType: 'TRANSPORT_ROUTE',
            entityUuid: null,
            href: '/admin/collection-routes/'.$this->details['route_id'],
            eventKey: 'collection.removed_by_generator:'.$this->details['route_id'].':'.$this->details['request_code'],
        );
    }
}
