<?php

namespace App\Services\Storage;

use Illuminate\Support\Facades\DB;

/**
 * Spec 027 (research R4, FR-020): la ocupación real de los espacios, desde
 * `storage_placements`, para el bloqueo de rediseño de la spec 026
 * (`StorageLayoutService`). Cumple `StorageSpaceUsageContractTest`.
 */
final class PlacementStorageSpaceUsage implements StorageSpaceUsage
{
    public function hasStock(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        $stocked = DB::table('storage_placements')
            ->whereIn('branch_location_id', $locationIds)
            ->where(fn ($query) => $query->where('quantity_kg', '>', 0)->orWhere('quantity_l', '>', 0))
            ->distinct()->pluck('branch_location_id')->map(fn ($id) => (int) $id)->all();

        return array_values(array_filter($locationIds, fn (int $id) => in_array($id, $stocked, true)));
    }

    public function storedQuantity(int $locationId): string
    {
        return StorageOccupancy::used([$locationId])[$locationId] ?? '0.000';
    }

    /**
     * M1(a): neto salido (TREATMENT − RETURN) hacia tratamientos sin
     * finalizar ni anular. Se eligió esto (y no "cualquier estancia, aunque
     * esté en 0") para no congelar la unidad de un espacio para siempre: una
     * estancia en 0 se normaliza al reusarla (`lockedPlacement`) y un regreso
     * con la unidad cambiada va a Por ubicar (`giveBack`).
     */
    public function withPendingReturns(array $locationIds): array
    {
        if ($locationIds === []) {
            return [];
        }

        return DB::table('storage_movements as m')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'm.waste_treatment_execution_id')
            ->whereIn('m.from_location_id', $locationIds)
            ->whereIn('m.type', ['TREATMENT', 'RETURN'])
            ->whereNull('e.finalized_at')->whereNull('e.cancelled_at')
            ->groupBy('m.from_location_id')
            ->havingRaw("SUM(CASE WHEN m.type = 'TREATMENT' THEN m.quantity_kg ELSE -m.quantity_kg END) > 0")
            ->pluck('m.from_location_id')->map(fn ($id) => (int) $id)->values()->all();
    }
}
