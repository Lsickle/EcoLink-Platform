<?php

namespace App\Services\ReceivedLots;

use App\Models\Organization;
use App\Models\UnloadReception;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use Illuminate\Support\Collection;

/**
 * Criterio único de "intermedió un Subgestor" en un descargue (spec 020,
 * research R3, Clarification 19), extraído de
 * `WeightDistributionReadiness::modeFor()` para que la spec 028 (research R1,
 * FR-001) sugiera el modo Agrupado con el mismo criterio sin duplicarlo:
 * la transportadora (`unload_receptions.tenant_organization_id`) tiene el
 * rol de negocio SUBGESTOR activo, no es la receptora y llevó residuos de al
 * menos otro generador.
 */
final class SubgestorIntermediation
{
    /**
     * @param  Collection<int, array<string, mixed>>|null  $lines  de {@see WeightDistributionMatrix::deriveLines()}; se derivan si faltan
     */
    public static function applies(UnloadReception $reception, ?Collection $lines = null): bool
    {
        $carrierId = $reception->tenant_organization_id;

        if ($carrierId === $reception->receiving_organization_id) {
            return false;
        }

        $carrier = Organization::query()->find($carrierId);

        if ($carrier === null || ! in_array('SUBGESTOR', $carrier->activeBusinessRoleCodes(), true)) {
            return false;
        }

        $lines ??= WeightDistributionMatrix::deriveLines($reception);

        return $lines->contains(fn (array $line) => $line['generator_organization_id'] !== $carrierId);
    }
}
