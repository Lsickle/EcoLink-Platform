<?php

namespace App\Notifications;

use App\Models\UnloadRequest;
use App\Models\WasteServiceRequestItem;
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
 * Spec 014 (US5, FR-032, research R11, T044): aviso a la planta de que el
 * transportador agregó en el punto un residuo a una Solicitud de Descargue
 * que ya había aprobado. La aprobación y la cita siguen vigentes.
 *
 * Va a los usuarios LOGÍSTICA y ADMINISTRADOR activos de la organización
 * dueña de la sede receptora (`CollectionStopAdditionalWaste::notifyPlant()`).
 * Lleva lo mismo que esa organización ya ve en la línea de su Solicitud de
 * Descargue (`UnloadRequestController::show()`, D4): número, residuo,
 * Generador y sede de origen. Nada de la planta, del conductor ni de otros
 * Generadores, así que no expone datos nuevos en la cadena ni en la delegada.
 *
 * Mismo patrón que `ReceptionScheduleNotification`: `ShouldQueue`, canal
 * `mail`; lo escrito por otra organización lo escapa `MailBlock` (tabla) o
 * `escapeMarkdown` (líneas de texto).
 */
class AdditionalWasteAddedNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        public readonly UnloadRequest $unloadRequest,
        public readonly WasteServiceRequestItem $item,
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
        $this->item->loadMissing(['serviceRequest.organization:id,legal_name', 'serviceRequest.branch:id,name']);

        $requestNumber = $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', (string) $this->unloadRequest->request_number) ?? ''));
        $serviceRequest = $this->item->serviceRequest;
        $waste = trim($this->item->waste_name_snapshot.($this->item->waste_code_snapshot ? " ({$this->item->waste_code_snapshot})" : ''));

        return (new MailMessage)
            ->subject('Residuo adicional en la solicitud de descargue '.$this->unloadRequest->request_number)
            ->greeting('Hola,')
            ->line("El transportador agregó un residuo en el punto de recolección a la solicitud de descargue {$requestNumber}, que ya estaba aprobada.")
            ->line(MailBlock::details([
                'Solicitud' => $this->unloadRequest->request_number,
                'Residuo' => $waste,
                'Generador' => $serviceRequest?->organization?->legal_name,
                'Sede' => $serviceRequest?->branch?->name,
                'Marca' => 'Incluido en sitio a solicitud del Generador',
            ], 'Residuo adicional'))
            ->line(MailBlock::note('La aprobación y la cita de recepción siguen vigentes. El peso real se registra al marcar Recogido.'))
            ->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/')."/admin/unload-requests/{$this->unloadRequest->id}");
    }

    /** Spec 022 (data-model §3, FR-002, Clarification 16): con el residuo; sin la sede. */
    public function toInbox(): InboxMessage
    {
        $this->item->loadMissing('serviceRequest.organization:id,legal_name');

        return new InboxMessage(
            eventCode: 'collection.additional_waste',
            params: [
                'waste' => InboxKeys::wasteLabel($this->item->waste_name_snapshot, $this->item->waste_code_snapshot),
                'generator' => $this->item->serviceRequest?->organization?->legal_name ?? '',
                'request_number' => $this->unloadRequest->request_number,
            ],
            entityType: 'UNLOAD_REQUEST',
            entityUuid: $this->unloadRequest->uuid,
            href: '/admin/unload-requests/'.$this->unloadRequest->id,
            eventKey: 'collection.additional_waste:'.$this->unloadRequest->id.':'.$this->item->id,
        );
    }
}
