<?php

namespace App\Services\ReceivedLots;

use App\Models\UnloadReceptionGroup;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (research R2, Clarification 8, FR-005): tope de lo que se trata de
 * un grupo recibido (y de su agrupado): lo pesado en planta mientras no haya
 * conciliación acordada; después, lo acordado (la misma base que usa la
 * distribución, `UnloadReceptionGroup::conciliatedWeightKg()`). Se calcula,
 * no se guarda. La función SQL `unload_reception_group_cap()` (migración
 * `2026_12_01_000002`) es su espejo para los triggers.
 */
final class GroupCap
{
    public static function of(UnloadReceptionGroup $group): string
    {
        return self::kg($group->conciliatedWeightKg() ?? $group->received_weight_kg);
    }

    /**
     * Tope de varios grupos en una consulta.
     *
     * @param  list<int>  $groupIds
     * @return array<int, string>
     */
    public static function forGroups(array $groupIds): array
    {
        if ($groupIds === []) {
            return [];
        }

        return DB::table('unload_reception_groups as g')
            ->whereIn('g.id', array_values(array_unique($groupIds)))
            ->get(['g.id', DB::raw(self::sql('g').' as cap_kg')])
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->cap_kg)])
            ->all();
    }

    /** Expresión SQL del tope del grupo con alias `$alias`. */
    public static function sql(string $alias = 'g'): string
    {
        return "COALESCE(CASE WHEN {$alias}.requires_conciliation THEN COALESCE((
            SELECT cc.agreed_quantity_kg FROM conciliations cc
            WHERE cc.unload_reception_group_id = {$alias}.id AND cc.agreed_at IS NOT NULL
        ), {$alias}.received_weight_kg) ELSE {$alias}.received_weight_kg END, 0)";
    }

    private static function kg(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 3);
    }
}
