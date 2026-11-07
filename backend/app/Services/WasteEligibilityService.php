<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\OrganizationCarteraStatus;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Illuminate\Support\Collection;

/**
 * Spec 009 (research R6): qué residuos de un Generador puede llevar o pedir
 * que le recojan para UN destinatario, compartido por la solicitud de cargue
 * (`ServiceRequestController`) y la de descargue (`UnloadRequestController`).
 *
 * Sale de los métodos privados de `ServiceRequestController`
 * (`eligibleWastes`, `branchExclusionErrors` y la consulta de cartera de
 * `assertCarteraNotBlocked`) sin cambiar su comportamiento (SC-005): los
 * mensajes y los filtros son los mismos.
 */
class WasteEligibilityService
{
    public function __construct(
        private readonly CommercialCounterpartyService $counterparties = new CommercialCounterpartyService,
    ) {}

    /**
     * Evaluaciones de residuos del Generador que hacen elegible al residuo
     * para el destinatario `$counterpartyOrganizationId`:
     *   - el residuo es del Generador y está `APR`;
     *   - la evaluación está vigente y técnicamente completa (spec 008, FR-007, R9);
     *   - la evaluación es ATRIBUIBLE al destinatario
     *     (`CommercialCounterpartyService::resolveForApproval()`);
     *   - con `$branchId`, el residuo no está excluido de esa sede (spec 005,
     *     FR-011, RN-056).
     *
     * Spec 009 (FR-010): con `$evaluatorGestorId` (sede receptora de un Gestor
     * alcanzado a través del Subgestor) solo quedan las evaluaciones de ese
     * Gestor en cadena con el Subgestor: `organization_id = Gestor` y
     * `forwarded_by` o `delegated_by` = Subgestor, igual que
     * `resolveForApproval()`.
     *
     * @return Collection<int, WasteTreatmentApproval>
     */
    public function eligibleApprovals(
        int $generatorOrganizationId,
        int $counterpartyOrganizationId,
        ?int $branchId = null,
        ?int $evaluatorGestorId = null,
    ): Collection {
        return WasteTreatmentApproval::query()
            ->where('is_active', true)
            ->whereHas('waste', fn ($query) => $query
                ->where('organization_id', $generatorOrganizationId)
                ->where('status', Waste::STATUS_APPROVED)
                ->when($branchId !== null, fn ($query) => $query->appliesToBranch($branchId)))
            ->when($evaluatorGestorId !== null, fn ($query) => $query
                ->where('organization_id', $evaluatorGestorId)
                ->where(fn ($query) => $query
                    ->where('forwarded_by_organization_id', $counterpartyOrganizationId)
                    ->orWhere('delegated_by_organization_id', $counterpartyOrganizationId)))
            ->with([
                'waste:id,name,code,organization_id,waste_category_id',
                'waste.wasteCategory:id,name',
                'branchTreatment.treatment:id,code,name',
                'organization:id,legal_name',
                'forwardedByOrganization:id,legal_name',
                'delegatedByOrganization:id,legal_name',
            ])
            ->get()
            ->filter(fn (WasteTreatmentApproval $approval) => $approval->isTechnicallyComplete()
                && $this->counterparties->resolveForApproval($approval)['counterparty_organization_id'] === $counterpartyOrganizationId)
            ->values();
    }

    /**
     * Spec 005 (FR-012/FR-013, RN-056, D-S06): un error `items.{i}.waste_id`
     * por cada ítem cuyo residuo está excluido de la sede, nombrando residuo y
     * sede. Una sola consulta a `branch_waste_exclusions` por solicitud, no una
     * por ítem.
     *
     * @param  array<int, Waste>  $wastesByIndex  índice del ítem => residuo
     * @return array<string, list<string>>
     */
    public function branchExclusionErrors(int $branchId, array $wastesByIndex): array
    {
        if ($wastesByIndex === []) {
            return [];
        }

        $excludedWasteIds = BranchWasteExclusion::query()
            ->where('branch_id', $branchId)
            ->whereIn('waste_id', collect($wastesByIndex)->pluck('id')->unique()->values()->all())
            ->pluck('waste_id')
            ->all();

        if ($excludedWasteIds === []) {
            return [];
        }

        $branchName = Branch::withTrashed()->find($branchId)?->name;
        $errors = [];

        foreach ($wastesByIndex as $index => $waste) {
            if (in_array($waste->id, $excludedWasteIds, true)) {
                $errors["items.{$index}.waste_id"] = ["El residuo «{$waste->name}» está excluido de la sede «{$branchName}»."];
            }
        }

        return $errors;
    }

    /**
     * D-S04/D-S12: el par Generador <-> contraparte tiene un
     * `organization_cartera_statuses` ACTIVO cuyo estado bloquea nuevas
     * solicitudes (`cartera_statuses.blocks_new_requests`).
     *
     * Spec 009 (R7, FR-016a): en la solicitud de descargue el par es
     * Generador <-> destinatario escogido; en la de cargue sigue siendo
     * Generador <-> Gestor que evaluó cada ítem.
     */
    public function carteraBlocks(int $generatorOrganizationId, int $counterpartyOrganizationId): bool
    {
        $carteraStatus = OrganizationCarteraStatus::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('gestor_organization_id', $counterpartyOrganizationId)
            ->where('is_active', true)
            ->with('carteraStatus')
            ->first();

        return $carteraStatus !== null && $carteraStatus->blocksNewRequests();
    }

    /**
     * Spec 009 (/code-review): misma regla que `carteraBlocks()` para varias
     * contrapartes en UNA consulta (el listado de destinatarios hacía una por
     * contraparte). Devuelve los ids de las contrapartes bloqueadas.
     *
     * @param  list<int>  $counterpartyOrganizationIds
     * @return list<int>
     */
    public function carteraBlockedCounterpartyIds(int $generatorOrganizationId, array $counterpartyOrganizationIds): array
    {
        if ($counterpartyOrganizationIds === []) {
            return [];
        }

        return OrganizationCarteraStatus::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->whereIn('gestor_organization_id', $counterpartyOrganizationIds)
            ->where('is_active', true)
            ->whereHas('carteraStatus', fn ($query) => $query->where('blocks_new_requests', true))
            ->pluck('gestor_organization_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }
}
