<?php

namespace App\Notifications;

use App\Models\Organization;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\User;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Contracts\InboxNotification;
use App\Notifications\Inbox\InboxMessage;
use App\Notifications\Support\MailBlock;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Throwable;

/**
 * Spec 010 (US2, FR-014, FR-015, research R3/R5): correo de "Notificar
 * agendamiento" de una cita de recepción en planta. Uno por destinatario,
 * que viaja con su fila de `plant_reception_schedule_notification_recipients`
 * para registrar el resultado (FR-017):
 *   - al enviarse, `MarkReceptionScheduleRecipientSent` (evento
 *     `NotificationSent`) la marca SENT;
 *   - si la cola agota los reintentos, `failed()` la marca FAILED.
 *
 * El contenido sale del ENVÍO registrado (horario notificado y anterior), no
 * de la cita: si la planta la mueve antes de que salga el correo, el correo
 * dice lo que se notificó.
 *
 * Todo lo que escribe otra organización (Generador, sede, dirección) pasa por
 * `escapeMarkdown`. No incluye datos del conductor (FR-015). Mismo criterio
 * `ShouldQueue` + canal `mail` que `ServiceRequestSubmittedNotification`.
 */
class ReceptionScheduleNotification extends Notification implements InboxNotification, ShouldQueue
{
    use EscapesMarkdown, Queueable;

    public function __construct(
        public readonly PlantReceptionScheduleNotificationRecipient $recipient,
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
        $this->recipient->loadMissing([
            'notification.schedule.unloadRequest.originBranch.organization',
            'notification.schedule.unloadRequest.carrierOrganization',
            'notification.schedule.receivingBranch.organization',
            'notification.schedule.receivingBranch.municipality',
            'notification.schedule.receivingBranch.department',
        ]);

        $notification = $this->recipient->notification;
        $schedule = $notification->schedule;
        $unloadRequest = $schedule->unloadRequest;
        $branch = $schedule->receivingBranch;
        $timezone = $branch?->organization?->timezone ?: Organization::DEFAULT_TIMEZONE;
        $requestNumber = $this->foreignText($unloadRequest?->request_number);
        $generator = $unloadRequest?->originBranch?->organization ?? $unloadRequest?->carrierOrganization;
        $generatorName = $generator?->legal_name;
        $hidePlant = false;

        // Spec 012 (D4, D9, research R16): en una UR agrupada de un recorrido,
        // cada Generador recibe SU razón social, sin los demás; en la cadena,
        // sin nombre, dirección ni organización de la planta. El conductor ve
        // "Varios" si hay más de un Generador.
        if ($unloadRequest?->transport_route_id !== null) {
            $recipientOrganizationId = $this->recipient->recipient_organization_id;
            // Revisión de seguridad 2026-11-09 (ALTO 1): si ya no queda ninguna
            // línea activa (cita cancelada), cuentan las que hubo.
            $included = $unloadRequest->includedGeneratorOrganizationIds() ?: $unloadRequest->allGeneratorOrganizationIds();

            if ($recipientOrganizationId !== null) {
                $generatorName = Organization::query()->whereKey($recipientOrganizationId)->value('legal_name');
                // Falla cerrado (BAJO 6): sin líneas directas demostrables, sin planta.
                $hidePlant = $unloadRequest->isChainForGenerator((int) $recipientOrganizationId);
            } else {
                $generatorName = count($included) === 1 ? Organization::query()->whereKey($included[0])->value('legal_name') : 'Varios';
            }
        }

        [$subjectVerb, $opening] = match ($notification->kind) {
            PlantReceptionScheduleNotification::KIND_CHANGED => ['modificada', "La planta receptora cambió la cita de recepción de la solicitud de descargue {$requestNumber}."],
            PlantReceptionScheduleNotification::KIND_CANCELLED => ['cancelada', "La planta receptora canceló la cita de recepción de la solicitud de descargue {$requestNumber}."],
            default => ['programada', "La planta receptora programó la recepción de la solicitud de descargue {$requestNumber}."],
        };

        $isCancelled = $notification->kind === PlantReceptionScheduleNotification::KIND_CANCELLED;
        $previousSlot = $notification->kind === PlantReceptionScheduleNotification::KIND_CHANGED && $notification->previous_start_at !== null
            ? $this->slotLabel($notification->previous_start_at, $notification->previous_end_at, $timezone)
            : null;

        // Plantilla EcoLink 360 (2026-11-08): los datos van en una tabla. Lo
        // que escribe otra organización lo escapa `MailBlock` como HTML.
        $mail = (new MailMessage)
            ->subject("Cita de recepción {$subjectVerb} — ".$unloadRequest?->request_number)
            ->greeting('Hola,')
            ->line($opening)
            ->line(MailBlock::details([
                'Solicitud' => $unloadRequest?->request_number,
                'Generador' => $generatorName,
                'Sede receptora' => $hidePlant ? null : ($branch?->name ?? '(sin sede)'),
                'Dirección' => $hidePlant ? null : $this->branchPlace($branch),
                $isCancelled ? 'Horario cancelado' : 'Horario' => $this->slotLabel($notification->slot_start_at, $notification->slot_end_at, $timezone),
                'Horario anterior' => $previousSlot,
                'Zona horaria' => $hidePlant ? "Hora local ({$timezone})" : "Hora local de la planta ({$timezone})",
            ], 'Detalle de la cita'));

        // Spec 012 (R17): la anuló el transportador al reprogramar el recorrido.
        if ($isCancelled && $unloadRequest?->transport_route_id !== null && $schedule->cancelled_by !== null
            && User::query()->whereKey($schedule->cancelled_by)->value('tenant_organization_id') === $unloadRequest->carrier_organization_id) {
            $mail->line(MailBlock::note('El transportador reprogramó el recorrido; la planta volverá a agendar la recepción.'));
        }

        $mail->line(MailBlock::note($hidePlant
            ? 'Si tiene dudas, comuníquese con quien programó su recolección.'
            : 'Si no está de acuerdo, comuníquese directamente con la planta receptora.'));

        if ($unloadRequest !== null) {
            $mail->action('Ver la solicitud', rtrim((string) config('app.frontend_url'), '/')."/admin/unload-requests/{$unloadRequest->id}");
        }

        return $mail;
    }

    /**
     * Spec 010 (FR-017): Laravel lo llama cuando la notificación en cola agota
     * los reintentos. No toca la cita: sigue Programada y la planta puede
     * volver a notificar.
     */
    public function failed(Throwable $exception): void
    {
        $this->markFailed($exception);
    }

    /**
     * Spec 010 (T033a, M1): en `error` solo queda un código genérico
     * (`PlantReceptionScheduleNotificationRecipient::errorCodeFor()`); el
     * mensaje de la excepción -- que puede traer el usuario SMTP, el correo
     * del destinatario o SQL de la cola -- va únicamente a `report()`.
     */
    public function markFailed(Throwable $exception, string $fallbackCode = PlantReceptionScheduleNotificationRecipient::ERROR_UNKNOWN): void
    {
        report($exception);

        $this->recipient->forceFill([
            'status' => PlantReceptionScheduleNotificationRecipient::STATUS_FAILED,
            'failed_at' => now(),
            'error' => PlantReceptionScheduleNotificationRecipient::errorCodeFor($exception, $fallbackCode),
        ])->save();
    }

    /** Lo llama `MarkReceptionScheduleRecipientSent` al enviarse el correo. */
    public function markSent(): void
    {
        $this->recipient->forceFill([
            'status' => PlantReceptionScheduleNotificationRecipient::STATUS_SENT,
            'sent_at' => now(),
            'failed_at' => null,
            'error' => null,
        ])->save();
    }

    /** Dirección, municipio y departamento de la sede; sin escapar (lo hace `MailBlock`). */
    private function branchPlace(mixed $branch): ?string
    {
        if ($branch === null) {
            return null;
        }

        $place = collect([$branch->address, $branch->municipality?->name, $branch->department?->name])
            ->filter(fn ($part) => filled($part))
            ->implode(', ');

        return $place === '' ? null : $place;
    }

    /**
     * Texto escrito por otra organización que va en una línea de texto (el
     * número de solicitud del saludo): se normaliza el espacio en blanco
     * -- saltos de línea y tabuladores -- (T033h, S1: un salto de línea podía
     * abrir un encabezado o un bloque en el Markdown del correo) y se escapa
     * el Markdown (R5). Lo que va en la tabla lo escapa `MailBlock`.
     */
    private function foreignText(?string $text): string
    {
        return $this->escapeMarkdown(trim(preg_replace('/\s+/u', ' ', (string) $text) ?? ''));
    }

    /**
     * Día y horas en la zona de la planta (R5). Una franja que cruza la
     * medianoche dice también el día en que termina (FR-019).
     */
    private function slotLabel(?CarbonInterface $start, ?CarbonInterface $end, string $timezone): string
    {
        if ($start === null) {
            return '(sin horario)';
        }

        $localStart = $start->copy()->setTimezone($timezone)->locale('es');
        $label = $localStart->isoFormat('dddd D [de] MMMM [de] YYYY').', de '.$localStart->format('H:i');

        if ($end === null) {
            return $label;
        }

        $localEnd = $end->copy()->setTimezone($timezone)->locale('es');

        return $label.' a '.($localEnd->isSameDay($localStart) ? $localEnd->format('H:i') : $localEnd->isoFormat('dddd D [de] MMMM, HH:mm'));
    }

    /**
     * Spec 022 (data-model §3, Clarification 14): una por destinatario del
     * envío. Sin planta, horario ni Generador: en la cadena la planta no se
     * revela (spec 012, D9) y el horario se ve en la solicitud.
     */
    public function toInbox(): InboxMessage
    {
        $this->recipient->loadMissing('notification.schedule.unloadRequest:id,uuid,request_number');
        $notification = $this->recipient->notification;
        $unloadRequest = $notification?->schedule?->unloadRequest;
        $code = match ($notification?->kind) {
            PlantReceptionScheduleNotification::KIND_CHANGED => 'reception.changed',
            PlantReceptionScheduleNotification::KIND_CANCELLED => 'reception.cancelled',
            default => 'reception.scheduled',
        };

        return new InboxMessage(
            eventCode: $code,
            params: ['request_number' => $unloadRequest?->request_number ?? ''],
            entityType: 'UNLOAD_REQUEST',
            entityUuid: $unloadRequest?->uuid,
            href: $unloadRequest === null ? null : '/admin/unload-requests/'.$unloadRequest->id,
            eventKey: $code.':'.$this->recipient->id,
        );
    }
}
