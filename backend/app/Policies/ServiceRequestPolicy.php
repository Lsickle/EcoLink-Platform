<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use App\Models\WasteServiceRequest;

/**
 * Fase 1b del Módulo Solicitudes de Servicio (Solicitud de Cargue). Acceso NO
 * simétrico entre los lados de la relación:
 * - El GENERADOR dueño (`WasteServiceRequest::isAccessibleBy()`) ve/edita/
 *   cancela SU PROPIA solicitud completa.
 * - El destinatario y, en la cadena, el Gestor la VEN según
 *   `WasteServiceRequest::isVisibleTo()` (spec 011, research R3): el Gestor de
 *   la cadena, solo desde que el Subgestor aprueba el primer paso.
 * - DECIDE (spec 011, FR-007) la solicitud completa SOLO la organización del
 *   paso actual (`pendingDeciderOrganizationId()`), con
 *   `service_requests.evaluate`. Reemplaza la evaluación por ítem
 *   (`evaluateItem`, D-S25), retirada con la spec 011.
 * - platform staff: acceso total, mismo criterio que el resto del proyecto.
 *
 * Invocación EXPLÍCITA (`new ServiceRequestPolicy`), NO `Gate::authorize()`
 * auto-descubierto -- mismo criterio ya establecido por `PreapprovedWastePolicy`:
 * su nombre no sigue la convención Modelo+"Policy" que Laravel resuelve
 * automáticamente (`WasteServiceRequestPolicy`).
 */
class ServiceRequestPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('service_requests.read');
    }

    /**
     * Spec 011 (research R3, FR-011/FR-012): la visibilidad vive en
     * `WasteServiceRequest::isVisibleTo()` (misma regla que el scope
     * `visibleTo()` de `index()`). Reemplaza el criterio anterior, en el que el
     * destinatario y el Gestor detrás veían la solicitud desde el Borrador.
     */
    public function view(User $actor, WasteServiceRequest $serviceRequest): bool
    {
        return $actor->hasPermission('service_requests.read') && $serviceRequest->isVisibleTo($actor);
    }

    /**
     * Spec 011 (FR-007): el actor puede intentar decidir esta solicitud --
     * permiso `service_requests.evaluate` (ADMINISTRADOR, OPERACIONES y
     * TÉCNICO AMBIENTAL, decisión 6) y ser de una organización que decide en
     * ella (destinatario o Gestor; en filas viejas, el Gestor de la
     * evaluación) y que la ve. Platform staff siempre (corrección a la spec en
     * el plan). No dice si le toca el paso ACTUAL: eso lo resuelve
     * `ServiceRequestDecisionService` sobre la fila bloqueada.
     */
    public function participatesInDecision(User $actor, WasteServiceRequest $serviceRequest): bool
    {
        if (! $actor->hasPermission('service_requests.evaluate')) {
            return false;
        }

        if ($actor->isPlatformStaff()) {
            return true;
        }

        $tenantId = $actor->tenant_organization_id;

        if ($tenantId === null || ! $serviceRequest->isVisibleTo($actor)) {
            return false;
        }

        if ($serviceRequest->counterparty_organization_id === null) {
            return $this->hasAnyItemAssignedTo($serviceRequest, $actor);
        }

        return in_array($tenantId, [$serviceRequest->counterparty_organization_id, $serviceRequest->gestor_organization_id], true);
    }

    /**
     * D-S25/RN-191: además del permiso, la organización actora debe tener la
     * capacidad de negocio `can_generate_waste` (reutiliza
     * `Organization::hasCapability()`) -- solo un Generador puede crear
     * solicitudes de servicio. Se evalúa sobre `$organizationId` explícito
     * (no siempre `$actor->tenant_organization_id`: platform staff puede
     * crear en nombre de cualquier organización, ver
     * `ServiceRequestController::store()`).
     */
    public function create(User $actor, ?int $organizationId = null): bool
    {
        if (! $actor->hasPermission('service_requests.create')) {
            return false;
        }

        if ($actor->isPlatformStaff()) {
            return true;
        }

        $organizationId ??= $actor->tenant_organization_id;
        $organization = Organization::query()->find($organizationId);

        return $organization !== null && $organization->hasCapability('can_generate_waste');
    }

    /**
     * D-S15/D-S17: solo el Generador dueño (o platform staff) puede editar,
     * y solo mientras la solicitud NO esté en un estado final
     * (`service_statuses.is_terminal_status`).
     */
    public function update(User $actor, WasteServiceRequest $serviceRequest): bool
    {
        return $actor->hasPermission('service_requests.update')
            && $serviceRequest->isAccessibleBy($actor)
            && ! $serviceRequest->serviceStatus?->is_terminal_status;
    }

    /**
     * RN-SOL-009/CU-016: solo el Generador dueño (o platform staff) puede
     * cancelar, y solo mientras la solicitud NO esté ya en un estado final.
     */
    public function cancel(User $actor, WasteServiceRequest $serviceRequest): bool
    {
        return $actor->hasPermission('service_requests.cancel')
            && $serviceRequest->isAccessibleBy($actor)
            && ! $serviceRequest->serviceStatus?->is_terminal_status;
    }

    /**
     * Reapertura de una solicitud RECHAZADA (D-S23, endpoint agregado
     * 2026-08-19): solo el Generador dueño, o platform staff.
     *
     * NO reutiliza `update()` a propósito: aquel exige que la solicitud NO esté
     * en un estado terminal, y `REJECTED` lo es (`is_terminal_status=true`,
     * `blocks_editing=true` en `ServiceStatusSeeder`). Reabrir es justamente la
     * excepción a esa regla -- la única salida que el workflow concede desde un
     * estado terminal. El destinatario NO puede reabrir: rechazó, y la decisión
     * de reintentar es de quien pide el servicio.
     */
    public function reopen(User $actor, WasteServiceRequest $serviceRequest): bool
    {
        return $actor->hasPermission('service_requests.update') && $serviceRequest->isAccessibleBy($actor);
    }

    /**
     * D-S25: en las filas viejas sin destinatario, el Gestor de la evaluación
     * de algún ítem.
     */
    private function hasAnyItemAssignedTo(WasteServiceRequest $serviceRequest, User $actor): bool
    {
        if ($actor->tenant_organization_id === null) {
            return false;
        }

        return $serviceRequest->items()
            ->whereHas('wasteTreatmentApproval', fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))
            ->exists();
    }
}
