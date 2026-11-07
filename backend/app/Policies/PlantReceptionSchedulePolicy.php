<?php

namespace App\Policies;

use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use App\Models\User;

/**
 * `plant_reception_schedules` -- cita de recepción en planta.
 *
 * Spec 010 (decisiones 1 y 10, FR-002, FR-024): la cita la programa SOLO la
 * organización dueña de la sede receptora (o el personal de EcoLink). El lado
 * que pide (el Generador / transportador y, en la cadena, el Subgestor) ya no
 * tiene ninguna acción: solo ve las citas Programadas o Canceladas de sus
 * solicitudes (FR-003). Reemplaza la decisión 14 de la spec 009, que dejaba
 * operar la cita a los dos lados.
 */
class PlantReceptionSchedulePolicy
{
    /**
     * Chequeo GRUESO para `index()` (calendario) -- el filtrado FINO por fila
     * vive en el controller, mismo patrón que `UnloadRequestPolicy::viewAny()`.
     */
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('plant_reception_schedules.read');
    }

    /**
     * Spec 010 (FR-003): el lado que pide nunca ve un Borrador.
     */
    public function view(User $actor, PlantReceptionSchedule $schedule): bool
    {
        if (! $actor->hasPermission('plant_reception_schedules.read') || ! $schedule->isAccessibleBy($actor)) {
            return false;
        }

        return self::isReceivingSide($actor, $schedule->unloadRequest)
            || $schedule->status !== PlantReceptionSchedule::STATUS_DRAFT;
    }

    /**
     * Crear la cita se autoriza sobre la `UnloadRequest` (todavía no existe
     * la fila de la cita).
     */
    public function proposeOn(User $actor, UnloadRequest $unloadRequest): bool
    {
        return $actor->hasPermission('plant_reception_schedules.manage')
            && self::isReceivingSide($actor, $unloadRequest);
    }

    /**
     * Mover, redimensionar, quitar y notificar (FR-002).
     */
    public function manage(User $actor, PlantReceptionSchedule $schedule): bool
    {
        $schedule->loadMissing('unloadRequest');

        return $actor->hasPermission('plant_reception_schedules.manage')
            && $schedule->unloadRequest !== null
            && self::isReceivingSide($actor, $schedule->unloadRequest);
    }

    /**
     * Spec 010 (contracts/api.md, data-model.md "Exposición"): el historial de
     * envíos, con los destinatarios, solo para la receptora y el personal de
     * EcoLink. El lado que pide solo ve `last_notified_at`.
     */
    public function viewNotifications(User $actor, PlantReceptionSchedule $schedule): bool
    {
        $schedule->loadMissing('unloadRequest');

        return $actor->hasPermission('plant_reception_schedules.read')
            && $schedule->unloadRequest !== null
            && self::isReceivingSide($actor, $schedule->unloadRequest);
    }

    /**
     * La organización dueña de la sede receptora, o el personal de EcoLink
     * (que puede operar como la planta, spec 010 edge case). En Modalidad 1
     * (D-PRG-01) transportador y receptora coinciden y gana la receptora
     * (`UnloadRequest::receptionScheduleSideOf()`).
     */
    public static function isReceivingSide(User $actor, ?UnloadRequest $unloadRequest): bool
    {
        if ($unloadRequest === null) {
            return false;
        }

        return $actor->isPlatformStaff()
            || $unloadRequest->receptionScheduleSideOf($actor) === UnloadRequest::SIDE_RECEIVING;
    }
}
