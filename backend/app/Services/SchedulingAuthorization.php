<?php

namespace App\Services;

use App\Models\GestorCarrierAuthorization;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;

/**
 * Spec 012 (FR-013, FR-014, FR-015, research R2): quién puede programar una
 * Solicitud de Cargue aprobada. Reemplaza `canScheduleFor()` y la
 * titularidad por evaluación de `TransportScheduleController` en AMBOS
 * flujos -- el planificador de recorridos y las pantallas viejas (supuesto
 * S8, SC-003).
 *
 * Puede programar la organización a la que le toca
 * (`WasteServiceRequest::schedulingOrganizationId()`: el Gestor en el flujo
 * directo, el Subgestor destinatario en la cadena y la delegada) o, en la
 * "Modalidad 3", un transportador con una `GestorCarrierAuthorization`
 * vigente otorgada POR ESA MISMA organización (decisión del usuario D3: uno
 * autorizado solo por el Gestor deja de poder programar solicitudes de
 * cadena).
 *
 * Filas viejas sin destinatario (anteriores al 2026-08-18, D-S25): podían
 * mezclar ítems de varios Gestores; se conserva el criterio anterior por
 * ítem -- el Gestor de la evaluación de cada ítem, o su transportador
 * autorizado.
 */
class SchedulingAuthorization
{
    public static function canSchedule(WasteServiceRequest $serviceRequest, ?int $organizationId): bool
    {
        if ($organizationId === null) {
            return false;
        }

        if ($serviceRequest->counterparty_organization_id === null) {
            return $serviceRequest->items()
                ->join('waste_treatment_approvals', 'waste_treatment_approvals.id', '=', 'waste_service_request_items.waste_treatment_approval_id')
                ->distinct()
                ->pluck('waste_treatment_approvals.organization_id')
                ->contains(fn ($evaluatorId) => self::actsFor($organizationId, (int) $evaluatorId));
        }

        $schedulingOrganizationId = $serviceRequest->schedulingOrganizationId();

        return $schedulingOrganizationId !== null && self::actsFor($organizationId, $schedulingOrganizationId);
    }

    /**
     * Titularidad de UN ítem: en las solicitudes con destinatario la decide
     * la cabecera (`canSchedule()`); en las filas viejas, la evaluación del
     * ítem.
     */
    public static function canScheduleItem(WasteServiceRequestItem $item, WasteServiceRequest $serviceRequest, int $organizationId): bool
    {
        if ($serviceRequest->counterparty_organization_id !== null) {
            return self::canSchedule($serviceRequest, $organizationId);
        }

        $evaluatorId = $item->wasteTreatmentApproval?->organization_id;

        return $evaluatorId !== null && self::actsFor($organizationId, (int) $evaluatorId);
    }

    /** La organización actora ES `$ownerOrganizationId` o es su transportador autorizado vigente (Modalidad 3). */
    private static function actsFor(int $organizationId, int $ownerOrganizationId): bool
    {
        return $organizationId === $ownerOrganizationId
            || GestorCarrierAuthorization::query()
                ->where('gestor_organization_id', $ownerOrganizationId)
                ->where('carrier_organization_id', $organizationId)
                ->where('is_active', true)
                ->exists();
    }
}
