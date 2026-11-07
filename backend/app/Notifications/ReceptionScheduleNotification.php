<?php

namespace App\Notifications;

use App\Models\PlantReceptionScheduleNotification;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Notifications\Concerns\EscapesMarkdown;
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
class ReceptionScheduleNotification extends Notification implements ShouldQueue
{
    use EscapesMarkdown, Queueable;

    /** Zona por defecto de `organizations.timezone`. */
    private const DEFAULT_TIMEZONE = 'America/Bogota';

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
        $timezone = $branch?->organization?->timezone ?: self::DEFAULT_TIMEZONE;
        $requestNumber = $this->foreignText($unloadRequest?->request_number);
        $generator = $unloadRequest?->originBranch?->organization ?? $unloadRequest?->carrierOrganization;

        [$subjectVerb, $opening] = match ($notification->kind) {
            PlantReceptionScheduleNotification::KIND_CHANGED => ['modificada', "La planta receptora cambió la cita de recepción de la solicitud de descargue {$requestNumber}."],
            PlantReceptionScheduleNotification::KIND_CANCELLED => ['cancelada', "La planta receptora canceló la cita de recepción de la solicitud de descargue {$requestNumber}."],
            default => ['programada', "La planta receptora programó la recepción de la solicitud de descargue {$requestNumber}."],
        };

        $mail = (new MailMessage)
            ->subject("Cita de recepción {$subjectVerb} — ".$unloadRequest?->request_number)
            ->greeting('Hola,')
            ->line($opening);

        if ($generator !== null) {
            $mail->line('Generador: "'.$this->foreignText($generator->legal_name).'"');
        }

        $mail->line('Sede receptora: '.$this->branchLabel($branch));

        $slotLabel = $this->slotLabel($notification->slot_start_at, $notification->slot_end_at, $timezone);

        if ($notification->kind === PlantReceptionScheduleNotification::KIND_CANCELLED) {
            $mail->line("Horario cancelado: {$slotLabel}.");
        } else {
            $mail->line("Nuevo horario: {$slotLabel}.");
        }

        if ($notification->kind === PlantReceptionScheduleNotification::KIND_CHANGED && $notification->previous_start_at !== null) {
            $mail->line('Horario anterior: '.$this->slotLabel($notification->previous_start_at, $notification->previous_end_at, $timezone).'.');
        }

        $mail->line("Las horas están en la hora local de la planta ({$timezone}).")
            ->line('Si no está de acuerdo, comuníquese directamente con la planta receptora.');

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

    private function branchLabel(mixed $branch): string
    {
        if ($branch === null) {
            return '(sin sede)';
        }

        $place = collect([$branch->address, $branch->municipality?->name, $branch->department?->name])
            ->filter(fn ($part) => filled($part))
            ->map(fn (string $part) => $this->foreignText($part))
            ->implode(', ');

        return '"'.$this->foreignText($branch->name).'"'.($place === '' ? '' : " — {$place}");
    }

    /**
     * Texto escrito por otra organización (nombres, dirección, número): se
     * normaliza el espacio en blanco -- saltos de línea y tabuladores --
     * (T033h, S1: un salto de línea podía abrir un encabezado o un bloque en
     * el Markdown del correo) y se escapa el Markdown (R5).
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
}
