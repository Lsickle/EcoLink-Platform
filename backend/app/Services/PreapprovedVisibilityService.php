<?php

namespace App\Services;

use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\SubgestorGestorRelationship;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Models\WasteType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Regla ÚNICA de visibilidad de residuos preaprobados (spec 004, research D2).
 *
 * - FR-001: un Generador solo ve preaprobados de Gestores con los que tiene
 *   relación comercial ACTIVA, directa (`generator_gestor_relationships`) o
 *   a través de un Subgestor (`generator_subgestor_relationships` activa +
 *   `subgestor_gestor_relationships` activa del mismo Subgestor).
 * - FR-002: se calcula SIEMPRE sobre la organización dueña del residuo, nunca
 *   sobre la del actor (Subgestor/Gestor/EcoLink que declara a su nombre).
 * - FR-003: la usan la sugerencia pasiva, el catálogo, "usar" y la herencia
 *   al declarar. Un solo punto evita que las cuatro diverjan.
 * - FR-004: solo evaluaciones activas con eje técnico APPROVED, sobre un
 *   residuo de tipo PREAPPROVED activo (y no eliminado).
 *
 * La propia organización del Generador se excluye siempre (edge case de la
 * spec: la regla exige relación con OTRA organización).
 *
 * Además de la organización dueña del preaprobado, se exige que la
 * organización EVALUADORA (`waste_treatment_approvals.organization_id`, la que
 * acaba en `preapproved_by_organization_id` al heredar) también sea visible.
 * En los preaprobados reales ambas coinciden (el Gestor publica con un
 * tratamiento propio); el doble filtro solo cierra el caso inconsistente.
 */
class PreapprovedVisibilityService
{
    /**
     * @return Collection<int, int>
     */
    public function visibleGestorOrganizationIds(int $generatorOrganizationId): Collection
    {
        $direct = GeneratorGestorRelationship::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('is_active', true)
            ->pluck('gestor_organization_id');

        $subgestorIds = GeneratorSubgestorRelationship::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('is_active', true)
            ->pluck('subgestor_organization_id');

        $throughSubgestor = $subgestorIds->isEmpty()
            ? collect()
            : SubgestorGestorRelationship::query()
                ->whereIn('subgestor_organization_id', $subgestorIds)
                ->where('is_active', true)
                ->pluck('gestor_organization_id');

        return $direct->merge($throughSubgestor)
            ->map(fn ($id) => (int) $id)
            ->reject(fn (int $id) => $id === $generatorOrganizationId)
            ->unique()
            ->values();
    }

    /**
     * Decisión del usuario 2026-11-06 (spec 008, A3): por qué Subgestor
     * alcanza el Generador al Gestor, si NO tiene vínculo directo activo con
     * él. `null` si hay vínculo directo (la herencia es directa) o si no hay
     * camino. Mismo criterio de vínculos que `visibleGestorOrganizationIds()`.
     *
     * Si hay varios Subgestores posibles gana, de forma determinista, el del
     * vínculo Generador <-> Subgestor activo más antiguo (menor id).
     */
    public function intermediarySubgestorIdFor(int $generatorOrganizationId, int $gestorOrganizationId): ?int
    {
        $hasDirectLink = GeneratorGestorRelationship::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('gestor_organization_id', $gestorOrganizationId)
            ->where('is_active', true)
            ->exists();

        if ($hasDirectLink) {
            return null;
        }

        $subgestorId = GeneratorSubgestorRelationship::query()
            ->where('generator_organization_id', $generatorOrganizationId)
            ->where('is_active', true)
            ->whereIn('subgestor_organization_id', SubgestorGestorRelationship::query()
                ->where('gestor_organization_id', $gestorOrganizationId)
                ->where('is_active', true)
                ->select('subgestor_organization_id'))
            ->orderBy('id')
            ->value('subgestor_organization_id');

        return $subgestorId === null ? null : (int) $subgestorId;
    }

    /**
     * Evaluaciones técnicas de preaprobados visibles para el Generador.
     *
     * @return Builder<WasteTreatmentApproval>
     */
    public function visibleApprovalsQuery(int $generatorOrganizationId): Builder
    {
        $organizationIds = $this->visibleGestorOrganizationIds($generatorOrganizationId);
        $preapprovedWasteTypeId = WasteType::preapprovedTypeId();

        $query = WasteTreatmentApproval::query()
            ->where('is_active', true)
            ->technicalStatusCode('APPROVED')
            ->whereIn('organization_id', $organizationIds)
            ->whereHas('waste', fn (Builder $query) => $query
                ->where('waste_type_id', $preapprovedWasteTypeId)
                ->where('is_active', true)
                ->whereIn('organization_id', $organizationIds)
                // Hallazgo M2(b): invariante -- quien evalúa es el dueño del preaprobado.
                ->whereColumn('wastes.organization_id', 'waste_treatment_approvals.organization_id'));

        if ($organizationIds->isEmpty() || $preapprovedWasteTypeId === null) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    public function isApprovalVisible(int $generatorOrganizationId, int $approvalId): bool
    {
        return $this->visibleApprovalsQuery($generatorOrganizationId)->whereKey($approvalId)->exists();
    }

    /** Atajo para un residuo concreto: siempre por su organización dueña (FR-002). */
    public function isApprovalVisibleForWaste(Waste $waste, WasteTreatmentApproval $approval): bool
    {
        return $this->isApprovalVisible($waste->organization_id, $approval->id);
    }
}
