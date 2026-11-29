<?php

namespace App\Services\Quantities;

use App\Models\TransportRouteStop;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Policies\ServiceRequestPolicy;
use App\Services\Treatments\ServiceRequestTreatmentStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (contracts §5; FR-024, FR-025; Clarification 14; SC-005): quién
 * ve y quién corrige el resumen de cantidades de un residuo de solicitud.
 *
 *   - Ver: quien ve la solicitud (`ServiceRequestPolicy::view`). El staff, el
 *     generador dueño, su matriz y el Subgestor (contraparte distinta del
 *     gestor) ven todas las etapas de su residuo (el mismo alcance que el
 *     estado de tratamiento de la spec 025, `gestorScopeFor()`); el gestor,
 *     solo desde la descargada y solo de los residuos que trata (nunca datos
 *     de otros generadores: las cantidades son por residuo). Los demás,
 *     nada.
 *   - Corregir (FR-024): solo inicial, cargada, descargada y conciliada, con
 *     `waste_quantities.correct`, por el ADMINISTRADOR de la organización
 *     responsable de la etapa (inicial: el generador; cargada: el
 *     transportador de la ruta que lo recogió; descargada y conciliada: el
 *     gestor receptor de un descargue cerrado del residuo) o el staff.
 */
final class WasteQuantityAccess
{
    public const PERMISSION = 'waste_quantities.correct';

    public const CORRECTABLE = [
        WasteQuantityEvent::STAGE_INITIAL, WasteQuantityEvent::STAGE_LOADED,
        WasteQuantityEvent::STAGE_UNLOADED, WasteQuantityEvent::STAGE_CONCILIATED,
    ];

    public const ITEM_STAGES = [
        WasteQuantityEvent::STAGE_INITIAL, WasteQuantityEvent::STAGE_LOADED, WasteQuantityEvent::STAGE_UNLOADED,
        WasteQuantityEvent::STAGE_CONCILIATED, WasteQuantityEvent::STAGE_DISTRIBUTED, WasteQuantityEvent::STAGE_TREATED,
        WasteQuantityEvent::STAGE_CERTIFIED,
    ];

    /** Etapas que ve un gestor de los residuos que trata. */
    public const GESTOR_STAGES = [
        WasteQuantityEvent::STAGE_UNLOADED, WasteQuantityEvent::STAGE_CONCILIATED, WasteQuantityEvent::STAGE_DISTRIBUTED,
        WasteQuantityEvent::STAGE_TREATED, WasteQuantityEvent::STAGE_CERTIFIED,
    ];

    /**
     * Etapas visibles y corregibles de varios ítems de una solicitud, con un
     * número fijo de consultas (code-review 5).
     *
     * Visibles: todas para el staff, el generador, su matriz y el Subgestor;
     * para el gestor del ítem, desde la descargada; y la cargada para los
     * transportadores del ítem (code-review 4: lo que corrigen también lo
     * ven). Corregibles ⊆ visibles.
     *
     * @param  iterable<WasteServiceRequestItem>  $items
     * @return array<int, array{visible: list<string>, correctable: list<string>}>
     */
    public static function forItems(User $actor, WasteServiceRequest $request, iterable $items): array
    {
        $items = collect($items)->keyBy('id');
        $result = $items->map(fn () => ['visible' => [], 'correctable' => []])->all();

        if ($items->isEmpty() || ! (new ServiceRequestPolicy)->view($actor, $request)) {
            return $result;
        }

        $ids = $items->keys()->map(fn ($id) => (int) $id)->all();
        $scope = ServiceRequestTreatmentStatus::gestorScopeFor($actor, $request);
        $gestors = self::gestorsOf($items->pluck('waste_treatment_approval_id', 'id')->all());
        $carriers = self::carriersOf($ids);
        $receivers = self::receiversOf($ids);
        $organizationId = (int) $actor->tenant_organization_id;
        $mayCorrect = $actor->hasPermission(self::PERMISSION);
        $isStaff = $actor->isPlatformStaff();
        $isAdmin = $mayCorrect && ! $isStaff && $actor->hasRole('ADMINISTRADOR');

        foreach ($ids as $id) {
            $isCarrier = in_array($organizationId, $carriers[$id] ?? [], true);
            $visible = match (true) {
                $scope === null => self::ITEM_STAGES,
                ($gestors[$id] ?? null) === $scope => self::GESTOR_STAGES,
                default => [],
            };

            if ($isCarrier && ! in_array(WasteQuantityEvent::STAGE_LOADED, $visible, true)) {
                $visible[] = WasteQuantityEvent::STAGE_LOADED;
            }

            $visible = array_values(array_intersect(self::ITEM_STAGES, $visible));
            $correctable = [];

            if ($mayCorrect && $visible !== []) {
                if ($isStaff) {
                    $correctable = self::CORRECTABLE;
                } elseif ($isAdmin) {
                    $correctable = array_values(array_filter([
                        $request->organization_id === $organizationId ? WasteQuantityEvent::STAGE_INITIAL : null,
                        $isCarrier ? WasteQuantityEvent::STAGE_LOADED : null,
                        ...(in_array($organizationId, $receivers[$id] ?? [], true) ? [WasteQuantityEvent::STAGE_UNLOADED, WasteQuantityEvent::STAGE_CONCILIATED] : []),
                    ]));
                }
            }

            $result[$id] = ['visible' => $visible, 'correctable' => array_values(array_intersect($correctable, $visible))];
        }

        return $result;
    }

    /**
     * Etapas visibles del ítem para el actor (vacío = no lo ve).
     *
     * @return list<string>
     */
    public static function visibleStages(User $actor, WasteServiceRequest $request, WasteServiceRequestItem $item): array
    {
        return self::forItems($actor, $request, [$item])[$item->id]['visible'];
    }

    /**
     * Etapas que el actor puede corregir en el ítem.
     *
     * @return list<string>
     */
    public static function correctableStages(User $actor, WasteServiceRequest $request, WasteServiceRequestItem $item): array
    {
        return self::forItems($actor, $request, [$item])[$item->id]['correctable'];
    }

    /** Gestor que trata el ítem (el de su evaluación). */
    public static function gestorOf(WasteServiceRequestItem $item): ?int
    {
        return self::gestorsOf([$item->id => $item->waste_treatment_approval_id])[$item->id] ?? null;
    }

    /**
     * @param  array<int, ?int>  $approvalByItem  ítem => evaluación
     * @return array<int, int>
     */
    private static function gestorsOf(array $approvalByItem): array
    {
        $byApproval = DB::table('waste_treatment_approvals as a')
            ->join('branch_treatments as bt', 'bt.id', '=', 'a.branch_treatment_id')
            ->whereIn('a.id', array_values(array_filter($approvalByItem)))
            ->pluck('bt.organization_id', 'a.id');

        return collect($approvalByItem)->filter(fn ($approvalId) => $approvalId !== null && $byApproval->has($approvalId))
            ->map(fn ($approvalId) => (int) $byApproval[$approvalId])->all();
    }

    /**
     * Transportadores de cada ítem: la organización de los recorridos que lo
     * recogieron (parada Recogida o Descargada de su programación, B4) o lo
     * descargaron (`unload_receptions.tenant_organization_id`).
     *
     * @param  list<int>  $itemIds
     * @return array<int, list<int>>
     */
    private static function carriersOf(array $itemIds): array
    {
        $pickups = DB::table('transport_schedule_items as tsi')
            ->join('transport_route_stops as s', 's.transport_schedule_id', '=', 'tsi.transport_schedule_id')
            ->join('transport_routes as r', 'r.id', '=', 's.transport_route_id')
            ->whereIn('tsi.waste_service_request_item_id', $itemIds)
            ->where('tsi.is_active', true)
            ->whereIn('s.execution_status', [TransportRouteStop::STATUS_COLLECTED, TransportRouteStop::STATUS_UNLOADED])
            ->get(['tsi.waste_service_request_item_id as item_id', 'r.organization_id']);
        $unloads = DB::table('unload_reception_group_items as gi')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->whereIn('tsi.waste_service_request_item_id', $itemIds)
            ->get(['tsi.waste_service_request_item_id as item_id', 'r.tenant_organization_id as organization_id']);

        return self::groupOrganizations($pickups->concat($unloads));
    }

    /**
     * Receptoras de los descargues cerrados de cada ítem.
     *
     * @param  list<int>  $itemIds
     * @return array<int, list<int>>
     */
    private static function receiversOf(array $itemIds): array
    {
        return self::groupOrganizations(DB::table('unload_reception_group_items as gi')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->whereIn('tsi.waste_service_request_item_id', $itemIds)
            ->where('r.status', 'CLOSED')
            ->get(['tsi.waste_service_request_item_id as item_id', 'r.receiving_organization_id as organization_id']));
    }

    /**
     * @param  Collection<int, object{item_id: int, organization_id: int}>  $rows
     * @return array<int, list<int>>
     */
    private static function groupOrganizations(Collection $rows): array
    {
        return $rows->groupBy('item_id')
            ->map(fn (Collection $group) => $group->pluck('organization_id')->map(fn ($id) => (int) $id)->unique()->values()->all())
            ->mapWithKeys(fn (array $organizations, $itemId) => [(int) $itemId => $organizations])
            ->all();
    }

    /**
     * Tipo de lote de cada ítem (GROUPED si alguna parte está en un agrupado;
     * si no, PER_WASTE; sin lotes, no aparece).
     *
     * @param  list<int>  $requestItemIds
     * @return array<int, string>
     */
    public static function lotKinds(array $requestItemIds): array
    {
        if ($requestItemIds === []) {
            return [];
        }

        return DB::table('received_lots as l')
            ->join('unload_reception_group_items as gi', fn ($join) => $join
                ->on('gi.unload_reception_group_id', '=', 'l.unload_reception_group_id')
                ->where(fn ($own) => $own->whereNull('l.unload_reception_group_item_id')->orWhereColumn('gi.id', 'l.unload_reception_group_item_id')))
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->whereIn('tsi.waste_service_request_item_id', $requestItemIds)
            ->groupBy('tsi.waste_service_request_item_id')
            ->selectRaw("tsi.waste_service_request_item_id as id, MAX(CASE WHEN l.kind = 'GROUPED' THEN 1 ELSE 0 END) as grouped")
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => (int) $row->grouped === 1 ? 'GROUPED' : 'PER_WASTE'])
            ->all();
    }
}
