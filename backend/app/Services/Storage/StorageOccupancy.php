<?php

namespace App\Services\Storage;

use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Facades\DB;

/**
 * Spec 027 (FR-005, FR-006): ocupación de los espacios en su unidad (kg o
 * litros) y su nivel por los umbrales del espacio (spec 026): verde por debajo
 * del amarillo, amarillo desde `warn_pct`, rojo desde `crit_pct`.
 */
final class StorageOccupancy
{
    public const GREEN = 'GREEN';

    public const YELLOW = 'YELLOW';

    public const RED = 'RED';

    public const RANK = [self::GREEN => 0, self::YELLOW => 1, self::RED => 2];

    /**
     * Cantidad usada de cada espacio en su unidad.
     *
     * @param  list<int>  $spaceIds
     * @return array<int, string>
     */
    public static function used(array $spaceIds): array
    {
        if ($spaceIds === []) {
            return [];
        }

        $rows = DB::table('branch_locations as s')
            ->leftJoin('storage_placements as p', 'p.branch_location_id', '=', 's.id')
            ->whereIn('s.id', $spaceIds)
            ->groupBy('s.id', 's.capacity_unit')
            ->selectRaw("s.id, SUM(CASE WHEN s.capacity_unit = 'L' THEN COALESCE(p.quantity_l, 0) ELSE COALESCE(p.quantity_kg, 0) END) as used")
            ->get();

        return $rows->mapWithKeys(fn (object $row) => [(int) $row->id => TreatmentBalance::kg($row->used)])->all();
    }

    /** Porcentaje usado (2 decimales). */
    public static function percent(string $used, mixed $capacity): string
    {
        $capacity = TreatmentBalance::kg($capacity);

        return bccomp($capacity, '0', 3) === 1 ? bcdiv(bcmul($used, '100', 6), $capacity, 2) : '0.00';
    }

    public static function level(string $used, object $space): string
    {
        $percent = self::percent($used, $space->max_capacity);

        return match (true) {
            bccomp($percent, (string) $space->crit_pct, 2) >= 0 => self::RED,
            bccomp($percent, (string) $space->warn_pct, 2) >= 0 => self::YELLOW,
            default => self::GREEN,
        };
    }

    /** Lo que falta para la capacidad, en la unidad del espacio. */
    public static function free(string $used, mixed $capacity): string
    {
        $free = bcsub(TreatmentBalance::kg($capacity), $used, 3);

        return bccomp($free, '0', 3) === -1 ? '0.000' : $free;
    }
}
