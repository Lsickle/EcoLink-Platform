<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Reglas compartidas entre la evaluación del Gestor
 * (`WasteTreatmentApprovalController`) y la herencia del tratamiento
 * preaprobado (`PreapprovedTreatmentInheritanceService`). Centralizadas aquí
 * por el /code-review de la spec 004 (2026-11-04): antes la herencia
 * reimplementaba el cambio de estado del residuo y el chequeo de duplicado.
 */
class WasteEvaluationStatusService
{
    use LogsSecurityEvents;

    /**
     * El estado del residuo lo gobierna la EVALUACIÓN, no su dueño (modelo
     * confirmado por el usuario, 2026-08-14). Estas transiciones son
     * AUTOMÁTICAS: no hay un botón aparte que se pueda olvidar, ni forma de
     * que el residuo quede diciendo "Declarado" mientras ya tiene tratamiento.
     *
     * NUNCA toca un residuo APROBADO o SUSPENDIDO, salvo para entrar a APR
     * (aprobación final): una vez aprobado, solo EcoLink puede moverlo
     * (`WasteController::suspend()/reactivate()`). Eso protege la
     * trazabilidad de las solicitudes, programaciones y certificados que ya
     * cuelgan de él.
     */
    public function syncWasteStatus(Request $request, User $actor, WasteTreatmentApproval $treatmentApproval, string $toStatus, string $eventType, string $description): void
    {
        $waste = $treatmentApproval->waste;

        if ($waste === null) {
            return;
        }

        $frozen = [Waste::STATUS_APPROVED, Waste::STATUS_SUSPENDED];

        if ($toStatus !== Waste::STATUS_APPROVED && in_array($waste->status, $frozen, true)) {
            return;
        }

        if ($waste->status === $toStatus) {
            return;
        }

        $waste->forceFill(['status' => $toStatus, 'updated_by' => $actor->id])->save();

        // El evento lleva `waste_id` en la metadata, que es por donde filtra
        // la pestaña Actividad (`WasteController::activity()`).
        $this->logSecurityEvent(
            $request, $eventType, 'SUCCESS', $description, $actor,
            ['waste_id' => $waste->id, 'waste_treatment_approval_id' => $treatmentApproval->id, 'organization_id' => $treatmentApproval->organization_id],
        );
    }

    /** Ya hay una evaluación ACTIVA del mismo residuo y tratamiento de sede (FR-012 de la spec 004). */
    public function hasActiveApprovalFor(int $wasteId, int $branchTreatmentId): bool
    {
        return WasteTreatmentApproval::query()
            ->where('waste_id', $wasteId)
            ->where('branch_treatment_id', $branchTreatmentId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * "Duplicada" = otra evaluación ACTIVA del mismo par, no "nunca el mismo
     * par en la historia": una cancelada debe poder solicitarse de nuevo. Ver
     * el razonamiento completo (UNIQUE parcial diferido) en
     * `WasteTreatmentApprovalController::assertNoActiveDuplicateRequest()`.
     */
    public function assertNoActiveDuplicateRequest(int $wasteId, int $branchTreatmentId): void
    {
        if ($this->hasActiveApprovalFor($wasteId, $branchTreatmentId)) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['Ya existe una solicitud de evaluación activa para este residuo y este tratamiento de sede.'],
            ]);
        }
    }
}
