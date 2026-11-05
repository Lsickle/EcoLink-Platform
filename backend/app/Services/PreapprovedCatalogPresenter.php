<?php

namespace App\Services;

use App\Models\File;
use App\Models\WasteTreatmentApproval;
use Illuminate\Support\Collection;

/**
 * Proyección EXPLÍCITA de una evaluación de preaprobado para quien no es su
 * Gestor (spec 004, research D7; hallazgo A1 de especialista-seguridad,
 * 2026-11-04). La usan el catálogo de la tarjeta "Residuo Preaprobado" y la
 * sugerencia pasiva (`preapproved-matches`): nunca expone precios, moneda,
 * cantidades, notas comerciales/técnicas/detalladas, restricciones,
 * metadata, quién aprobó ni archivos del Gestor -- solo `has_sds`.
 */
class PreapprovedCatalogPresenter
{
    /** Relaciones que `present()` necesita cargadas. */
    public const RELATIONS = [
        'waste.wasteStreams',
        'waste.unCodes',
        'waste.hazardCharacteristics',
        'organization:id,legal_name',
        'branchTreatment.treatment',
        'branchTreatment.branch:id,name',
    ];

    /**
     * @param  Collection<int, WasteTreatmentApproval>  $approvals
     * @return list<array<string, mixed>>
     */
    public function present(Collection $approvals): array
    {
        $wasteIdsWithSds = File::query()
            ->where('entity_type', 'WASTE')
            ->where('file_category', 'SDS')
            ->where('is_active', true)
            ->whereIn('entity_id', $approvals->pluck('waste_id'))
            ->pluck('entity_id')
            ->all();

        return $approvals
            ->map(fn (WasteTreatmentApproval $approval) => $this->presentOne($approval, in_array($approval->waste_id, $wasteIdsWithSds, true)))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    private function presentOne(WasteTreatmentApproval $approval, bool $hasSds): array
    {
        $waste = $approval->waste;
        $branchTreatment = $approval->branchTreatment;

        return [
            'treatment_approval_id' => $approval->id,
            'preapproved_waste' => [
                'id' => $waste->id,
                'name' => $waste->name,
                'description' => $waste->description,
                'waste_streams' => $waste->wasteStreams->map(fn ($stream) => ['id' => $stream->id, 'code' => $stream->code, 'tipo' => $stream->tipo])->values()->all(),
                'un_codes' => $waste->unCodes->map(fn ($unCode) => ['id' => $unCode->id, 'code' => $unCode->code])->values()->all(),
                'hazard_characteristics' => $waste->hazardCharacteristics->map(fn ($hazard) => ['id' => $hazard->id, 'code' => $hazard->code, 'name' => $hazard->name])->values()->all(),
                'has_sds' => $hasSds,
            ],
            'organization' => $approval->organization ? ['id' => $approval->organization->id, 'legal_name' => $approval->organization->legal_name] : null,
            'branch_treatment' => [
                'id' => $branchTreatment?->id,
                'treatment' => $branchTreatment?->treatment ? ['id' => $branchTreatment->treatment->id, 'name' => $branchTreatment->treatment->name] : null,
                'branch' => $branchTreatment?->branch ? ['id' => $branchTreatment->branch->id, 'name' => $branchTreatment->branch->name] : null,
            ],
        ];
    }
}
