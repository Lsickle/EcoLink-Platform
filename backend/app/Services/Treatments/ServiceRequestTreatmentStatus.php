<?php

namespace App\Services\Treatments;

use App\Models\Organization;
use App\Models\ReceivedLot;
use App\Models\UnloadReception;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T018; contracts §12; FR-016, US4-3): estado de tratamiento de
 * cada ítem de una solicitud, para el detalle que ven el generador, el
 * Subgestor y el gestor. Solo estado y fechas: nunca evidencias,
 * observaciones ni códigos de los tratamientos.
 *
 * Spec 028 (T016; research R6; FR-015; SC-005): por ítem, desde sus lotes
 * recibidos (el agrupado de su grupo o su propio lote Por residuo) de
 * recepciones PLATFORM cerradas:
 *   - sin lotes → `null` (no recibido aún, o lo trata un gestor externo);
 *   - lo certificado (emitidos vigentes) alcanza lo distribuido (> 0) →
 *     `CERTIFIED`, con las fechas del certificado;
 *   - solo Por residuo y, en cada lote, lo tratado y cerrado alcanza lo
 *     distribuido (con la distribución confirmada) → `TREATED`;
 *   - algún lote (o el agrupado) con algo tratado, en curso o cerrado →
 *     `IN_PROGRESS`;
 *   - si no → `PENDING`.
 * Fechas (si no está certificado): primer inicio y último fin de los
 * tratamientos finalizados de sus lotes (en un agrupado, los del agrupado).
 * Nunca se exponen cantidades ni nombres de otros generadores.
 */
final class ServiceRequestTreatmentStatus
{
    public const PENDING = 'PENDING';

    public const IN_PROGRESS = 'IN_PROGRESS';

    public const TREATED = 'TREATED';

    /** Spec 028 (R6): su certificado emitido vigente cubre lo distribuido. */
    public const CERTIFIED = 'CERTIFIED';

    /**
     * Clarification 15 (B3): `null` = ve todos los ítems: el staff, el
     * generador dueño, su matriz directa (RN-188, mismo criterio que la spec
     * 021) y el Subgestor (contraparte distinta del gestor). Cualquier otro,
     * su organización: solo los ítems que trata.
     */
    public static function gestorScopeFor(User $actor, WasteServiceRequest $request): ?int
    {
        $organizationId = $actor->tenant_organization_id;
        $parentId = Organization::query()->whereKey($request->organization_id)->value('parent_organization_id');

        $seesAll = $actor->isPlatformStaff()
            || $organizationId === $request->organization_id
            || ($parentId !== null && $organizationId === (int) $parentId)
            || ($organizationId === $request->counterparty_organization_id
                && $request->counterparty_organization_id !== $request->gestor_organization_id);

        return $seesAll ? null : (int) $organizationId;
    }

    /**
     * `$onlyGestorId` (Clarification 15, B3): el gestor destino solo ve el
     * estado de los ítems que trata él; los de otro gestor quedan en `null`.
     *
     * @param  list<int>  $requestItemIds
     * @return array<int, array{treatment_status: ?string, treated_from: ?string, treated_until: ?string}>
     */
    public static function forItems(array $requestItemIds, ?int $onlyGestorId = null): array
    {
        $result = array_fill_keys($requestItemIds, ['treatment_status' => null, 'treated_from' => null, 'treated_until' => null]);

        if ($requestItemIds === []) {
            return $result;
        }

        $lots = DB::table('received_lots as l')
            ->join('unload_reception_groups as g', 'g.id', '=', 'l.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('unload_reception_group_items as gi', fn ($join) => $join
                ->on('gi.unload_reception_group_id', '=', 'l.unload_reception_group_id')
                ->where(fn ($own) => $own->whereNull('l.unload_reception_group_item_id')->orWhereColumn('gi.id', 'l.unload_reception_group_item_id')))
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->whereIn('tsi.waste_service_request_item_id', $requestItemIds)
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->where('r.status', UnloadReception::STATUS_CLOSED)
            ->when($onlyGestorId !== null, fn ($query) => $query->where('l.gestor_organization_id', $onlyGestorId))
            ->distinct()
            ->get(['l.id', 'l.kind', 'l.gestor_organization_id', 'tsi.waste_service_request_item_id as item_id']);

        if ($lots->isEmpty()) {
            return $result;
        }

        $lotIds = $lots->pluck('id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $balances = TreatmentBalance::forLots($lotIds);
        $dates = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.received_lot_id', $lotIds)
            ->whereNotNull('e.finalized_at')
            ->groupBy('i.received_lot_id')
            ->get(['i.received_lot_id', DB::raw('MIN(e.started_on) as treated_from'), DB::raw('MAX(e.finished_on) as treated_until')])
            ->keyBy('received_lot_id');
        $gestorIds = $lots->pluck('gestor_organization_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
        $certified = self::certifiedByItem($requestItemIds, $gestorIds);
        $distributed = self::distributedByItem($requestItemIds, $onlyGestorId);

        foreach ($lots->groupBy('item_id') as $itemId => $itemLots) {
            $itemId = (int) $itemId;
            $itemBalances = $itemLots->map(fn (object $lot) => $balances[(int) $lot->id]);
            $itemDates = $itemLots->map(fn (object $lot) => $dates->get($lot->id))->filter();
            $distributedKg = $distributed[$itemId] ?? null;
            $isCertified = $distributedKg !== null && bccomp($distributedKg, '0', 3) === 1
                && isset($certified[$itemId]) && bccomp($certified[$itemId]['kg'], $distributedKg, 3) !== -1;

            $status = match (true) {
                $isCertified => self::CERTIFIED,
                $itemBalances->every(fn (array $balance) => $balance['kind'] === ReceivedLot::KIND_PER_WASTE
                    && $balance['distribution'] === TreatmentBalance::DISTRIBUTION_CONFIRMED
                    && bccomp($balance['balance_kg'], '0', 3) !== 1) => self::TREATED,
                $itemBalances->contains(fn (array $balance) => bccomp($balance['treated_kg'], '0', 3) === 1
                    || bccomp($balance['in_progress_kg'], '0', 3) === 1
                    || bccomp($balance['closed_kg'], '0', 3) === 1) => self::IN_PROGRESS,
                default => self::PENDING,
            };

            $result[$itemId] = [
                'treatment_status' => $status,
                'treated_from' => $isCertified ? $certified[$itemId]['from'] : $itemDates->pluck('treated_from')->filter()->min(),
                'treated_until' => $isCertified ? $certified[$itemId]['until'] : $itemDates->pluck('treated_until')->filter()->max(),
            ];
        }

        return $result;
    }

    /**
     * Lo certificado por ítem en certificados emitidos vigentes de esos
     * gestores, con sus fechas.
     *
     * @param  list<int>  $requestItemIds
     * @param  list<int>  $gestorIds
     * @return array<int, array{kg: string, from: ?string, until: ?string}>
     */
    private static function certifiedByItem(array $requestItemIds, array $gestorIds): array
    {
        return DB::table('certificate_item_sources as s')
            ->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->join('certificates as c', 'c.id', '=', 'i.certificate_id')
            ->whereIn('s.waste_service_request_item_id', $requestItemIds)
            ->whereIn('c.gestor_organization_id', $gestorIds)
            ->whereNotNull('c.issued_at')
            ->whereNull('c.revoked_at')
            ->groupBy('s.waste_service_request_item_id')
            ->get(['s.waste_service_request_item_id', DB::raw('SUM(s.quantity_kg) as kg'), DB::raw('MIN(i.treated_from) as treated_from'), DB::raw('MAX(i.treated_until) as treated_until')])
            ->mapWithKeys(fn (object $row) => [(int) $row->waste_service_request_item_id => [
                'kg' => TreatmentBalance::kg($row->kg),
                'from' => $row->treated_from === null ? null : (string) $row->treated_from,
                'until' => $row->treated_until === null ? null : (string) $row->treated_until,
            ]])
            ->all();
    }

    /**
     * Lo distribuido por ítem (distribuciones confirmadas no anuladas de
     * recepciones PLATFORM; del gestor dado si hay alcance).
     *
     * @param  list<int>  $requestItemIds
     * @return array<int, string>
     */
    private static function distributedByItem(array $requestItemIds, ?int $onlyGestorId): array
    {
        return DB::table('weight_distribution_lines as wl')
            ->join('weight_distributions as d', 'd.id', '=', 'wl.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'wl.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->whereIn('tsi.waste_service_request_item_id', $requestItemIds)
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->when($onlyGestorId !== null, fn ($query) => $query->where('g.gestor_organization_id', $onlyGestorId))
            ->groupBy('tsi.waste_service_request_item_id')
            ->get(['tsi.waste_service_request_item_id', DB::raw('SUM(COALESCE(wl.quantity_kg, 0)) as kg')])
            ->mapWithKeys(fn (object $row) => [(int) $row->waste_service_request_item_id => TreatmentBalance::kg($row->kg)])
            ->all();
    }
}
