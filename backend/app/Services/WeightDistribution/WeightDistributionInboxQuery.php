<?php

namespace App\Services\WeightDistribution;

use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionStatus;
use App\Policies\WeightDistributionPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Spec 020 (US4, T040; contracts §1, research R10, FR-020, FR-024): alcances
 * de la bandeja "Distribución de pesos". Cada pestaña es una consulta sobre
 * `unload_receptions` (una fila = un descargue), para paginar igual las filas
 * con y sin distribución:
 *
 *   - `pending`: de la transportadora, la distribución en DRAFT sin borrador
 *     guardado, y los descargues CLOSED con base en todos los grupos y SIN
 *     distribución (`needs_preparation`, FR-024);
 *   - `draft`: DRAFT con borrador guardado; `confirmed`: CONFIRMED. Las dos
 *     con la visibilidad de la distribución (`WeightDistribution::
 *     visibleTo`): transportadora, receptora PLATFORM y staff;
 *   - `awaiting_conciliation`: de la transportadora, CLOSED, sin distribución
 *     y con un grupo que requiere conciliación sin acordar.
 *
 * Solo cuenta la distribución VIGENTE (`UnloadReception::weightDistribution`
 * excluye las anuladas, FR-025): una anulada no aparece en ninguna pestaña, y
 * un descargue cuya única distribución está anulada vuelve a `pending` con
 * `needs_preparation`.
 *
 * La receptora y cualquier otro que no sea transportadora reciben `pending`
 * y `awaiting_conciliation` vacías (R10). El staff con el permiso ve todo.
 * Sin `weight_distributions.read`, nada (el controlador ya responde 403).
 */
final class WeightDistributionInboxQuery
{
    public const TAB_PENDING = WeightDistribution::TAB_PENDING;

    public const TAB_DRAFT = WeightDistribution::TAB_DRAFT;

    public const TAB_CONFIRMED = WeightDistribution::TAB_CONFIRMED;

    public const TAB_AWAITING_CONCILIATION = 'awaiting_conciliation';

    public const TABS = [self::TAB_PENDING, self::TAB_DRAFT, self::TAB_CONFIRMED, self::TAB_AWAITING_CONCILIATION];

    /** @return Builder<UnloadReception> */
    public static function tab(User $actor, string $tab): Builder
    {
        $query = UnloadReception::query();

        match ($tab) {
            self::TAB_PENDING => self::carrierSide($query, $actor)->where(fn (Builder $either) => $either
                ->whereHas('weightDistribution', fn (Builder $distribution) => self::inStatus($distribution, WeightDistributionStatus::DRAFT)->whereNull('draft_saved_at'))
                ->orWhere(fn (Builder $ready) => self::withoutDistribution($ready)->whereNotExists(fn (QueryBuilder $missing) => self::groupsWithoutBase($missing)))),
            self::TAB_DRAFT => $query->whereHas('weightDistribution', fn (Builder $distribution) => self::inStatus($distribution->visibleTo($actor), WeightDistributionStatus::DRAFT)->whereNotNull('draft_saved_at')),
            self::TAB_CONFIRMED => $query->whereHas('weightDistribution', fn (Builder $distribution) => self::inStatus($distribution->visibleTo($actor), WeightDistributionStatus::CONFIRMED)),
            self::TAB_AWAITING_CONCILIATION => self::withoutDistribution(self::carrierSide($query, $actor))
                ->whereExists(fn (QueryBuilder $awaiting) => self::groupsAwaitingConciliation($awaiting)),
        };

        return $query;
    }

    /**
     * @param  Builder<UnloadReception>  $query
     * @return Builder<UnloadReception>
     */
    public static function order(Builder $query): Builder
    {
        return $query->orderByDesc('unload_receptions.weighed_at')->orderByDesc('unload_receptions.id');
    }

    /** @return array<string, int> */
    public static function counts(User $actor): array
    {
        return collect(self::TABS)->mapWithKeys(fn (string $tab) => [$tab => self::tab($actor, $tab)->count()])->all();
    }

    /**
     * Las filas del transportador: sin el permiso u organización, nada; el
     * staff, todas.
     *
     * @param  Builder<UnloadReception>  $query
     * @return Builder<UnloadReception>
     */
    private static function carrierSide(Builder $query, User $actor): Builder
    {
        if (! $actor->hasPermission(WeightDistributionPolicy::READ_PERMISSION) || (! $actor->isPlatformStaff() && $actor->tenant_organization_id === null)) {
            return $query->whereRaw('1 = 0');
        }

        return $actor->isPlatformStaff() ? $query : $query->where('unload_receptions.tenant_organization_id', $actor->tenant_organization_id);
    }

    /**
     * @param  Builder<WeightDistribution>  $query
     * @return Builder<WeightDistribution>
     */
    private static function inStatus(Builder $query, string $code): Builder
    {
        return $query->where('weight_distribution_status_id', WeightDistributionStatus::idFor($code));
    }

    /**
     * CLOSED, con al menos un grupo y sin distribución.
     *
     * @param  Builder<UnloadReception>  $query
     * @return Builder<UnloadReception>
     */
    private static function withoutDistribution(Builder $query): Builder
    {
        return $query->where('unload_receptions.status', UnloadReception::STATUS_CLOSED)
            ->whereHas('groups')
            ->doesntHave('weightDistribution');
    }

    /**
     * FR-001 (espejo de `UnloadReceptionGroup::conciliatedWeightKg()`):
     * grupos de la recepción sin base: los que requieren conciliación sin
     * acordar, o sin peso de báscula.
     */
    private static function groupsWithoutBase(QueryBuilder $query): void
    {
        $query->select(DB::raw(1))
            ->from('unload_reception_groups as g')
            ->whereColumn('g.unload_reception_id', 'unload_receptions.id')
            ->where(fn (QueryBuilder $missing) => $missing
                ->where(fn (QueryBuilder $conciliation) => $conciliation->where('g.requires_conciliation', true)->whereNotExists(fn (QueryBuilder $agreed) => self::agreedConciliation($agreed)))
                ->orWhere(fn (QueryBuilder $scale) => $scale->where('g.requires_conciliation', false)->whereNull('g.received_weight_kg')));
    }

    private static function groupsAwaitingConciliation(QueryBuilder $query): void
    {
        $query->select(DB::raw(1))
            ->from('unload_reception_groups as g')
            ->whereColumn('g.unload_reception_id', 'unload_receptions.id')
            ->where('g.requires_conciliation', true)
            ->whereNotExists(fn (QueryBuilder $agreed) => self::agreedConciliation($agreed));
    }

    private static function agreedConciliation(QueryBuilder $query): void
    {
        $query->select(DB::raw(1))
            ->from('conciliations as c')
            ->whereColumn('c.unload_reception_group_id', 'g.id')
            ->whereNotNull('c.agreed_at');
    }

    /**
     * Columnas calculadas de la fila (contracts §1), en la misma consulta:
     * grupos, generadores distintos (por la cadena del data-model) y total de
     * las bases congeladas de la vigente (null sin distribución).
     *
     * @param  Builder<UnloadReception>  $query
     * @return Builder<UnloadReception>
     */
    public static function withRowColumns(Builder $query): Builder
    {
        return $query->select('unload_receptions.*')
            ->withCount('groups')
            ->selectSub(fn (QueryBuilder $generators) => $generators
                ->selectRaw('count(distinct wsr.organization_id)')
                ->from('unload_reception_group_items as gi')
                ->join('unload_reception_groups as gg', 'gg.id', '=', 'gi.unload_reception_group_id')
                ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
                ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
                ->join('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
                ->whereColumn('gg.unload_reception_id', 'unload_receptions.id'), 'generator_count')
            ->selectSub(fn (QueryBuilder $total) => $total
                ->selectRaw('sum(wdg.base_kg)')
                ->from('weight_distribution_groups as wdg')
                ->join('weight_distributions as wd', 'wd.id', '=', 'wdg.weight_distribution_id')
                ->whereColumn('wd.unload_reception_id', 'unload_receptions.id')
                ->whereNull('wd.annulled_at'), 'total_base_kg');
    }
}
