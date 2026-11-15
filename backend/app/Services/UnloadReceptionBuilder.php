<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroupItem;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Spec 015 (US1, T010, FR-001 a FR-004, decisión 1, research R2): lo que va a
 * bordo para el punto de descargue U, agrupado por tratamiento + gestor.
 *
 *   - A bordo para U: los ítems activos de las recolecciones RECOGIDAS del
 *     recorrido con `unload_stop_id = U` (el residuo adicional de la 014 es un
 *     ítem más de su programación, así que entra en su grupo; reemplaza la
 *     T047a). Las No recogidas y canceladas no entran.
 *   - Clave del grupo: `(branch_treatments.treatment_id,
 *     branch_treatments.organization_id)` del tratamiento aprobado del ítem
 *     (`transport_schedule_items -> waste_service_request_items ->
 *     waste_treatment_approvals -> branch_treatments`). El gestor es la
 *     organización dueña de la sede del tratamiento, también en la cadena y
 *     la delegada.
 *   - Peso: suma de `actual_weight_kg`; los ítems sin peso se cuentan en
 *     `missing_weight_count` (FR-004, "comparación incompleta").
 *   - "Sigue a bordo" (FR-003): lo recogido que va a OTRO descargue del
 *     recorrido todavía pendiente, agrupado igual.
 *
 * US4 (T027, R3, aclaración 7): también van a bordo para U los remanentes de
 * descargues parciales anteriores del recorrido cuya receptora es la misma
 * organización dueña de la planta de U, con su peso pendiente por ítem (lo
 * cargado en su último descargue menos el reparto estimado de lo descargado,
 * `unload_reception_group_items.unloaded_weight_kg`). Los remanentes de otra
 * receptora salen en "sigue a bordo" con `reason = REMAINDER`.
 */
final class UnloadReceptionBuilder
{
    public const REASON_OTHER_PLANT = 'OTHER_PLANT';

    /** US4 (R3): remanente de un parcial anterior que va a otra receptora. */
    public const REASON_REMAINDER = 'REMAINDER';

    /**
     * @return array{
     *     groups: list<array{treatment_id: int, gestor_organization_id: int, waste_count: int, generator_count: int, loaded_weight_kg: string, missing_weight_count: int, items: list<array{transport_schedule_item_id: int, loaded_weight_kg: ?string}>}>,
     *     still_on_board: list<array{treatment_id: int, gestor_organization_id: int, waste_count: int, loaded_weight_kg: string, missing_weight_count: int, unload_stop_id: int, reason: string}>
     * }
     */
    public static function forStop(TransportRouteStop $unloadStop): array
    {
        $pendingOtherUnloadIds = TransportRouteStop::query()
            ->where('transport_route_id', $unloadStop->transport_route_id)
            ->where('stop_type', TransportRouteStop::TYPE_UNLOAD)
            ->where('execution_status', TransportRouteStop::STATUS_PENDING)
            ->whereKeyNot($unloadStop->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $pickups = TransportRouteStop::query()
            ->where('transport_route_id', $unloadStop->transport_route_id)
            ->where('stop_type', TransportRouteStop::TYPE_PICKUP)
            ->where('execution_status', TransportRouteStop::STATUS_COLLECTED)
            ->whereIn('unload_stop_id', [$unloadStop->id, ...$pendingOtherUnloadIds])
            ->get(['id', 'transport_schedule_id', 'unload_stop_id']);

        $unloadStopBySchedule = $pickups->mapWithKeys(fn (TransportRouteStop $pickup) => [(int) $pickup->transport_schedule_id => (int) $pickup->unload_stop_id]);
        $rows = self::onBoardRows($unloadStopBySchedule->keys()->all())
            ->map(fn (TransportScheduleItem $row) => [...$row->getAttributes(), 'unload_stop_id' => $unloadStopBySchedule[(int) $row->transport_schedule_id]]);

        [$here, $elsewhere] = $rows->partition(fn (array $row) => $row['unload_stop_id'] === (int) $unloadStop->id);

        // US4 (R3): remanentes de parciales anteriores, con su peso pendiente.
        $remainders = self::remainders((int) $unloadStop->transport_route_id, (int) $unloadStop->stop_sequence);
        $receivingOrganizationId = (int) Branch::query()->whereKey($unloadStop->unload_branch_id)->value('organization_id');
        $remainderRows = self::rowsForItems(array_keys($remainders))
            ->map(fn (TransportScheduleItem $row) => [
                ...$row->getAttributes(),
                'actual_weight_kg' => $remainders[(int) $row->id]['remaining_kg'],
                'unload_stop_id' => $remainders[(int) $row->id]['receiving_organization_id'] === $receivingOrganizationId ? (int) $unloadStop->id : null,
            ]);
        [$remainderHere, $remainderElsewhere] = $remainderRows->partition(fn (array $row) => $row['unload_stop_id'] !== null);
        $here = $here->concat($remainderHere)->values();

        return [
            'groups' => self::group($here)->map(fn (Collection $items) => [
                'treatment_id' => (int) $items->first()['treatment_id'],
                'gestor_organization_id' => (int) $items->first()['gestor_organization_id'],
                'waste_count' => $items->count(),
                'generator_count' => $items->pluck('generator_organization_id')->unique()->count(),
                'loaded_weight_kg' => self::sum($items),
                'missing_weight_count' => $items->whereNull('actual_weight_kg')->count(),
                'items' => $items->map(fn (array $row) => [
                    'transport_schedule_item_id' => (int) $row['id'],
                    'loaded_weight_kg' => $row['actual_weight_kg'] === null ? null : bcadd((string) $row['actual_weight_kg'], '0', 3),
                ])->values()->all(),
            ])->values()->all(),
            'still_on_board' => $elsewhere->groupBy(fn (array $row) => $row['unload_stop_id'])
                ->flatMap(fn (Collection $rowsForStop, int $stopId) => self::group($rowsForStop)->map(fn (Collection $items) => [
                    'treatment_id' => (int) $items->first()['treatment_id'],
                    'gestor_organization_id' => (int) $items->first()['gestor_organization_id'],
                    'waste_count' => $items->count(),
                    'loaded_weight_kg' => self::sum($items),
                    'missing_weight_count' => $items->whereNull('actual_weight_kg')->count(),
                    'unload_stop_id' => $stopId,
                    'reason' => self::REASON_OTHER_PLANT,
                ])->values())
                ->values()
                ->concat(self::group($remainderElsewhere)->map(fn (Collection $items) => [
                    'treatment_id' => (int) $items->first()['treatment_id'],
                    'gestor_organization_id' => (int) $items->first()['gestor_organization_id'],
                    'waste_count' => $items->count(),
                    'loaded_weight_kg' => self::sum($items),
                    'missing_weight_count' => 0,
                    'unload_stop_id' => null,
                    'reason' => self::REASON_REMAINDER,
                ])->values())
                ->all(),
        ];
    }

    /**
     * Spec 015 (T028a, aclaración 12): el punto U recibe un remanente de un
     * parcial anterior del recorrido (misma organización receptora), así que
     * no se salta aunque no le llegue ninguna recolección propia.
     */
    public static function hasOfferableRemainder(TransportRouteStop $unloadStop): bool
    {
        return self::offerableRemainders($unloadStop) !== [];
    }

    /**
     * Spec 015 (T038a, aclaración 18): el remanente que se ofrece en U, por
     * ítem (`transport_schedule_item_id` => kg pendientes): el de parciales
     * anteriores del recorrido cuya receptora es la dueña de la planta de U.
     *
     * @return array<int, string>
     */
    public static function offerableRemainders(TransportRouteStop $unloadStop): array
    {
        $receivingOrganizationId = (int) Branch::query()->whereKey($unloadStop->unload_branch_id)->value('organization_id');
        $offerable = [];

        foreach (self::remainders((int) $unloadStop->transport_route_id, (int) $unloadStop->stop_sequence) as $itemId => $remainder) {
            if ($remainder['receiving_organization_id'] === $receivingOrganizationId) {
                $offerable[$itemId] = $remainder['remaining_kg'];
            }
        }

        return $offerable;
    }

    /**
     * US4 (T027, R3): peso pendiente por ítem de los descargues ya declarados
     * del recorrido (antes del punto `$beforeSequence`, o todos si es NULL).
     * Para cada ítem cuenta solo su ÚLTIMO descargue (el remanente que se
     * ofreció en un punto posterior se vuelve a declarar ahí): pendiente =
     * cargado - descargado estimado. Los ítems sin peso no dejan remanente.
     *
     * @return array<int, array{remaining_kg: string, receiving_organization_id: int, unload_reception_group_id: int}>
     */
    public static function remainders(int $routeId, ?int $beforeSequence = null): array
    {
        $latest = UnloadReceptionGroupItem::query()
            ->join('unload_reception_groups as g', 'g.id', '=', 'unload_reception_group_items.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_route_stops as st', 'st.id', '=', 'r.transport_route_stop_id')
            ->where('r.transport_route_id', $routeId)
            ->where('r.status', '!=', UnloadReception::STATUS_OPEN)
            ->when($beforeSequence !== null, fn ($query) => $query->where('st.stop_sequence', '<', $beforeSequence))
            ->orderBy('st.stop_sequence')
            ->orderBy('r.id')
            ->get([
                'unload_reception_group_items.transport_schedule_item_id', 'unload_reception_group_items.loaded_weight_kg',
                'unload_reception_group_items.unloaded_weight_kg', 'g.id as group_id', 'r.receiving_organization_id',
            ])
            ->keyBy('transport_schedule_item_id');

        $remainders = [];

        foreach ($latest as $itemId => $row) {
            if ($row->loaded_weight_kg === null) {
                continue;
            }

            $loaded = (string) $row->loaded_weight_kg;
            $remaining = bcsub($loaded, $row->unloaded_weight_kg === null ? $loaded : (string) $row->unloaded_weight_kg, 3);

            if (bccomp($remaining, '0', 3) === 1) {
                $remainders[(int) $itemId] = [
                    'remaining_kg' => $remaining,
                    'receiving_organization_id' => (int) $row->receiving_organization_id,
                    'unload_reception_group_id' => (int) $row->group_id,
                ];
            }
        }

        return $remainders;
    }

    /**
     * Ítems activos de esas programaciones con su tratamiento, gestor y
     * Generador. Un ítem sin evaluación aprobada no tiene grupo (no debería
     * existir: solo se programan ítems Aceptados con evaluación).
     *
     * @param  list<int>  $scheduleIds
     * @return Collection<int, TransportScheduleItem>
     */
    private static function onBoardRows(array $scheduleIds): Collection
    {
        if ($scheduleIds === []) {
            return collect();
        }

        return self::rowsQuery()->whereIn('transport_schedule_items.transport_schedule_id', $scheduleIds)->get(self::ROW_COLUMNS);
    }

    /**
     * US4: los mismos datos para ítems puntuales (remanentes).
     *
     * @param  list<int>  $itemIds
     * @return Collection<int, TransportScheduleItem>
     */
    private static function rowsForItems(array $itemIds): Collection
    {
        if ($itemIds === []) {
            return collect();
        }

        return self::rowsQuery()->whereIn('transport_schedule_items.id', $itemIds)->get(self::ROW_COLUMNS);
    }

    private const ROW_COLUMNS = [
        'transport_schedule_items.id', 'transport_schedule_items.transport_schedule_id', 'transport_schedule_items.actual_weight_kg',
        'bt.treatment_id', 'bt.organization_id as gestor_organization_id', 'wsr.organization_id as generator_organization_id',
    ];

    /** @return Builder<TransportScheduleItem> */
    private static function rowsQuery(): Builder
    {
        return TransportScheduleItem::query()
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'transport_schedule_items.waste_service_request_item_id')
            ->join('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
            ->join('waste_treatment_approvals as wta', 'wta.id', '=', 'wsri.waste_treatment_approval_id')
            ->join('branch_treatments as bt', 'bt.id', '=', 'wta.branch_treatment_id')
            ->where('transport_schedule_items.is_active', true)
            ->orderBy('transport_schedule_items.id');
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<string, Collection<int, array<string, mixed>>>
     */
    private static function group(Collection $rows): Collection
    {
        return $rows->groupBy(fn (array $row) => $row['treatment_id'].'|'.$row['gestor_organization_id'])
            ->map(fn (Collection $items) => $items->values());
    }

    /** @param  Collection<int, array<string, mixed>>  $items */
    private static function sum(Collection $items): string
    {
        return $items->whereNotNull('actual_weight_kg')
            ->reduce(fn (string $carry, array $row) => bcadd($carry, (string) $row['actual_weight_kg'], 3), '0.000');
    }
}
