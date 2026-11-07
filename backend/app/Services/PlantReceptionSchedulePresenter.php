<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotification;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\UnloadRequest;
use App\Models\User;

/**
 * Spec 010 (contracts/api.md, research R7): representación común de la cita
 * de recepción en planta y de sus envíos de "Notificar agendamiento".
 *
 * La usan `PlantReceptionScheduleController` (calendario, cita, notificar) y
 * `UnloadRequestController::show()` (`active_reception_schedule`). Antes, el
 * detalle de la solicitud serializaba el modelo completo y les exponía a los
 * tenants `proposed_by_user_id`, `confirmed_by`, etc. (fuga de la línea base).
 *
 * Los campos del flujo bilateral (`proposed_by_*`, `counter_*`, `confirmed_*`)
 * ya no se exponen; los ids de usuario y los correos completos de los
 * destinatarios, solo al personal de EcoLink.
 */
class PlantReceptionSchedulePresenter
{
    /** Relaciones que necesita `present()`. */
    public const RELATIONS = [
        'unloadRequest:id,request_number,service_modality,estimated_arrival_at,origin_branch_id,carrier_organization_id,receiving_branch_id,target_organization_id',
        'unloadRequest.originBranch:id,organization_id',
        'unloadRequest.originBranch.organization:id,legal_name',
        'unloadRequest.carrierOrganization:id,legal_name',
    ];

    /**
     * @return array<string, mixed>
     */
    public static function present(PlantReceptionSchedule $schedule, User $actor): array
    {
        $schedule->loadMissing(self::RELATIONS);

        $unloadRequest = $schedule->unloadRequest;
        $generator = $unloadRequest?->originBranch?->organization
            ?? ($unloadRequest?->service_modality === UnloadRequest::MODALITY_SELF_TRANSPORT ? $unloadRequest->carrierOrganization : null);

        $presented = [
            'id' => $schedule->id,
            'uuid' => $schedule->uuid,
            'unload_request_id' => $schedule->unload_request_id,
            'receiving_branch_id' => $schedule->receiving_branch_id,
            'status' => $schedule->status,
            'scheduled_date' => $schedule->scheduled_date?->toDateString(),
            'scheduled_start_at' => $schedule->scheduled_start_at?->toJSON(),
            'scheduled_end_at' => $schedule->scheduled_end_at?->toJSON(),
            'has_unnotified_changes' => (bool) $schedule->has_unnotified_changes,
            'last_notified_at' => $schedule->last_notified_at?->toJSON(),
            'last_notified_start_at' => $schedule->last_notified_start_at?->toJSON(),
            'last_notified_end_at' => $schedule->last_notified_end_at?->toJSON(),
            'cancelled_at' => $schedule->cancelled_at?->toJSON(),
            'is_active' => (bool) $schedule->is_active,
            'updated_at' => $schedule->updated_at?->toJSON(),
            'unload_request' => $unloadRequest === null ? null : [
                'id' => $unloadRequest->id,
                'request_number' => $unloadRequest->request_number,
                'service_modality' => $unloadRequest->service_modality,
                'estimated_arrival_at' => $unloadRequest->estimated_arrival_at?->toJSON(),
                'generator_organization' => $generator instanceof Organization
                    ? ['id' => $generator->id, 'legal_name' => $generator->legal_name]
                    : null,
            ],
        ];

        if ($actor->isPlatformStaff()) {
            $presented += [
                'last_notified_by' => $schedule->last_notified_by,
                'cancelled_by' => $schedule->cancelled_by,
                'created_by' => $schedule->created_by,
                'updated_by' => $schedule->updated_by,
            ];
        }

        return $presented;
    }

    /**
     * Un envío con sus destinatarios. El correo va enmascarado salvo para el
     * personal de EcoLink; quién notificó, solo para el personal de EcoLink.
     *
     * @return array<string, mixed>
     */
    public static function presentNotification(PlantReceptionScheduleNotification $notification, User $actor): array
    {
        $isStaff = $actor->isPlatformStaff();

        $presented = [
            'id' => $notification->id,
            'kind' => $notification->kind,
            // Spec 010 (decisión 17, T033g): entrada creada al migrar una cita
            // Confirmada del flujo anterior; sin destinatarios ni autor.
            'is_migrated' => (bool) $notification->is_migrated,
            'description' => $notification->is_migrated ? self::migratedDescription($notification) : null,
            'slot_start_at' => $notification->slot_start_at?->toJSON(),
            'slot_end_at' => $notification->slot_end_at?->toJSON(),
            'previous_start_at' => $notification->previous_start_at?->toJSON(),
            'previous_end_at' => $notification->previous_end_at?->toJSON(),
            'notified_at' => $notification->notified_at?->toJSON(),
            'recipients' => $notification->recipients->map(fn (PlantReceptionScheduleNotificationRecipient $recipient) => [
                'id' => $recipient->id,
                'email' => $isStaff ? $recipient->email : PlantReceptionScheduleNotificationRecipient::maskEmail($recipient->email),
                'source' => $recipient->source,
                'status' => $recipient->status,
                'sent_at' => $recipient->sent_at?->toJSON(),
                'failed_at' => $recipient->failed_at?->toJSON(),
                // T033a (M1): `error` es un código genérico; se muestra en español.
                'error_code' => $recipient->error,
                'error' => PlantReceptionScheduleNotificationRecipient::errorLabel($recipient->error),
            ])->all(),
        ];

        if ($isStaff) {
            $presented['notified_by'] = $notification->notified_by;
        }

        return $presented;
    }

    /**
     * «Migrada desde el flujo anterior (confirmada el 5 de noviembre de 2026,
     * 10:30)», con la hora en la zona de la planta receptora.
     */
    private static function migratedDescription(PlantReceptionScheduleNotification $notification): string
    {
        $notification->loadMissing('schedule.receivingBranch.organization');
        $timezone = $notification->schedule?->receivingBranch?->organization?->timezone ?: 'America/Bogota';
        $confirmedAt = $notification->notified_at?->copy()->setTimezone($timezone)->locale('es');

        return $confirmedAt === null
            ? 'Migrada desde el flujo anterior.'
            : 'Migrada desde el flujo anterior (confirmada el '.$confirmedAt->isoFormat('D [de] MMMM [de] YYYY, HH:mm').').';
    }
}
