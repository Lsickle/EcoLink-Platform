<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\BranchTreatment;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Crea una evaluación de tratamiento (`waste_treatment_approvals`) con
 * tratamiento ya elegido. Extraído de
 * `WasteTreatmentApprovalController::storeForWaste()` (spec 006, research R2)
 * para que lo compartan "Ofrecer mi tratamiento" del Gestor y "asignar
 * tratamiento" a una solicitud de evaluación (`WasteEvaluationRequestController`).
 *
 * Un solo lugar para: el tratamiento es de un Gestor (`can_treat_waste`), ese
 * Gestor opera en EcoLink, no hay otra evaluación activa del mismo par
 * (residuo, tratamiento de sede), la auditoría `WASTE_TREATMENT_APPROVAL_CREATED`
 * y el paso del residuo a En Revisión.
 *
 * La autorización del actor NO vive aquí: la decide cada llamador (Policy y
 * pertenencia del tratamiento).
 */
class TreatmentApprovalCreator
{
    use LogsSecurityEvents;

    public function __construct(private readonly WasteEvaluationStatusService $status) {}

    /**
     * @param  int|null  $forwardedByOrganizationId  el Subgestor intermediario, si la solicitud raíz fue a un Subgestor (R2)
     */
    public function create(Request $request, User $actor, Waste $waste, BranchTreatment $branchTreatment, ?int $forwardedByOrganizationId = null): WasteTreatmentApproval
    {
        $this->assertOrganizationCanTreatWaste($branchTreatment);
        $this->assertGestorOperatesInPlatform($branchTreatment);
        $this->status->assertNoActiveDuplicateRequest($waste->id, $branchTreatment->id);

        $approval = WasteTreatmentApproval::query()->create([
            'organization_id' => $branchTreatment->organization_id,
            'waste_id' => $waste->id,
            'branch_treatment_id' => $branchTreatment->id,
            'forwarded_by_organization_id' => $forwardedByOrganizationId,
            'is_active' => true,
        ]);

        $this->logSecurityEvent(
            $request, 'WASTE_TREATMENT_APPROVAL_CREATED', 'SUCCESS',
            "Evaluación de tratamiento solicitada para el residuo '{$waste->name}'.", $actor,
            ['waste_treatment_approval_id' => $approval->id, 'waste_id' => $waste->id, 'organization_id' => $approval->organization_id, 'forwarded_by_organization_id' => $approval->forwarded_by_organization_id],
        );

        // Hay una evaluacion en curso -> EN REVISION. Distingue un residuo
        // declarado que nadie ha tomado (DEC) de uno que ya esta en manos de
        // un Gestor. Solo desde Declarado: un residuo que otra contraparte ya
        // dejo Clasificado o Aprobado no retrocede por una evaluacion en
        // paralelo (revision de codigo, 2026-11-06).
        $approval->setRelation('waste', $waste);

        if ($waste->status === Waste::STATUS_DECLARED) {
            $this->status->syncWasteStatus(
                $request, $actor, $approval, Waste::STATUS_IN_REVIEW,
                'WASTE_REVIEW_STARTED', 'Residuo en revision: hay una evaluacion de tratamiento en curso.',
            );
        }

        return $approval;
    }

    /**
     * SOLO organizaciones con business_role GESTOR (`can_treat_waste=true`)
     * evalúan -- mismo criterio que `BranchTreatmentController`.
     */
    private function assertOrganizationCanTreatWaste(BranchTreatment $branchTreatment): void
    {
        $organization = Organization::query()->find($branchTreatment->organization_id);

        if (! $organization || ! $organization->hasCapability('can_treat_waste')) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['El tratamiento de sede indicado no pertenece a una organización Gestor.'],
            ]);
        }
    }

    /**
     * Un Gestor DE REFERENCIA no tiene usuarios que puedan resolver la
     * evaluación: su evaluación entra por la asignación delegada (Fase 2,
     * 2026-08-15).
     */
    private function assertGestorOperatesInPlatform(BranchTreatment $branchTreatment): void
    {
        $organization = Organization::query()->find($branchTreatment->organization_id);

        if (! $organization?->isOperationalGestor()) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['Ese Gestor no opera dentro de EcoLink: su evaluacion debe registrarse como asignacion delegada.'],
            ]);
        }
    }
}
