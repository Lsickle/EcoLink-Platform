<?php

namespace App\Services;

use App\Models\File;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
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

    public function __construct(private readonly PreapprovedVisibilityService $visibility) {}

    /**
     * Spec 006 US8 (T029c): el Generador DUEÑO del residuo (no EcoLink, ni un
     * Subgestor o Gestor que actúe a su nombre) ve todo como si lo evaluara su
     * Subgestor. Devuelve su organización si hay que enmascarar, o `null`.
     */
    public static function generatorViewerOrganizationId(User $actor, Waste $waste): ?int
    {
        return ! $actor->isPlatformStaff() && $actor->tenant_organization_id === $waste->organization_id
            ? (int) $waste->organization_id
            : null;
    }

    /**
     * Spec 006 US8 (T029c): para el Generador, el Subgestor (id, razón social)
     * por el que llega a cada Gestor de la colección SOLO a través de él.
     * Una resolución por Gestor distinto y una consulta de organizaciones por
     * página, no por fila.
     *
     * @param  Collection<int, int>  $gestorIds
     * @return array<int, array{id: int, legal_name: string}> id del Gestor => Subgestor visible
     */
    public function visibleIntermediariesFor(int $generatorOrganizationId, Collection $gestorIds): array
    {
        $map = $gestorIds->unique()
            ->mapWithKeys(fn (int $gestorId) => [$gestorId => $this->visibility->intermediarySubgestorIdFor($generatorOrganizationId, $gestorId)])
            ->filter()
            ->all();

        if ($map === []) {
            return [];
        }

        $organizations = Organization::query()->whereIn('id', array_unique($map))->get(['id', 'legal_name'])->keyBy('id');

        return collect($map)
            ->map(fn (int $subgestorId) => $organizations->has($subgestorId)
                ? ['id' => $subgestorId, 'legal_name' => $organizations[$subgestorId]->legal_name]
                : null)
            ->filter()
            ->all();
    }

    /**
     * @param  Collection<int, WasteTreatmentApproval>  $approvals
     * @param  int|null  $maskForGeneratorOrganizationId  ver `generatorViewerOrganizationId()`
     * @return list<array<string, mixed>>
     */
    public function present(Collection $approvals, ?int $maskForGeneratorOrganizationId = null): array
    {
        $intermediaries = $maskForGeneratorOrganizationId === null
            ? []
            : $this->visibleIntermediariesFor($maskForGeneratorOrganizationId, $approvals->pluck('organization_id')->map(fn ($id) => (int) $id));

        $wasteIdsWithSds = File::query()
            ->where('entity_type', 'WASTE')
            ->where('file_category', 'SDS')
            ->where('is_active', true)
            ->whereIn('entity_id', $approvals->pluck('waste_id'))
            ->pluck('entity_id')
            ->all();

        return $approvals
            ->map(fn (WasteTreatmentApproval $approval) => $this->presentOne(
                $approval,
                in_array($approval->waste_id, $wasteIdsWithSds, true),
                $intermediaries[(int) $approval->organization_id] ?? null,
            ))
            ->values()
            ->all();
    }

    /** @return array<string, mixed> */
    /**
     * @param  array{id: int, legal_name: string}|null  $intermediary  T029c: si no es null, el Generador
     *                                                                  ve al Subgestor y no la sede del Gestor
     */
    private function presentOne(WasteTreatmentApproval $approval, bool $hasSds, ?array $intermediary = null): array
    {
        $waste = $approval->waste;
        $branchTreatment = $approval->branchTreatment;
        $organization = $intermediary
            ?? ($approval->organization ? ['id' => $approval->organization->id, 'legal_name' => $approval->organization->legal_name] : null);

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
            'organization' => $organization,
            'branch_treatment' => [
                'id' => $branchTreatment?->id,
                'treatment' => $branchTreatment?->treatment ? ['id' => $branchTreatment->treatment->id, 'name' => $branchTreatment->treatment->name] : null,
                'branch' => $intermediary === null && $branchTreatment?->branch ? ['id' => $branchTreatment->branch->id, 'name' => $branchTreatment->branch->name] : null,
            ],
        ];
    }
}
