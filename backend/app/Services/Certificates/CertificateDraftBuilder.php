<?php

namespace App\Services\Certificates;

use App\Models\Organization;
use App\Models\Treatment;
use App\Models\UnloadReception;
use App\Models\WasteServiceRequest;
use App\Models\WeightDistribution;
use App\Services\PdfDocumentRenderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (T015; research R2, R3, R4, R5; FR-001, FR-002, Clarification
 * 25): lado de LECTURA de la preparación del certificado de un par
 * (solicitud de servicio, gestor). No escribe nada (FR-004).
 *
 * `build()` devuelve null si el par no está listo o todo suma 0; si lo
 * está, los residuos con su cantidad, tratamiento, método precargado,
 * primera recepción y fuentes, y el Subgestor (R4).
 *
 * Lista (R2), para cada ítem que cuenta (ACCEPTED, activo, no borrado, no
 * retirado en sitio, del gestor por `waste_treatment_approval ->
 * branch_treatment.organization_id`, con su programación activa):
 *   1. su programación aparece en al menos un `unload_reception_group_item`
 *      de un grupo de ese gestor en una recepción PLATFORM (R3: lo EXTERNAL
 *      no genera certificado EcoLink y no cuenta como aparición);
 *   2. todas esas recepciones están CLOSED y ningún grupo tiene
 *      `pending_unload`;
 *   3. en su última aparición (por `stop_sequence`, luego id de recepción)
 *      no queda remanente, con la regla de
 *      `UnloadReceptionBuilder::remainders()`: pendiente = cargado −
 *      (descargado ?? cargado), sin peso cargado no hay remanente;
 *   4. cada aparición tiene exactamente una línea en una distribución
 *      confirmada no anulada.
 *
 * Tres consultas acotadas (ítems, apariciones, líneas) y el armado en
 * memoria, en vez de una sola CTE: el mismo criterio, más fácil de leer.
 */
final class CertificateDraftBuilder
{
    /** Clarification 10: tipo del tratamiento para precargar el método (mismas etiquetas que el catálogo web). */
    private const TREATMENT_TYPE_LABELS = [
        'THERMAL' => 'Térmico',
        'PHYSICOCHEMICAL' => 'Fisicoquímico',
        'BIOLOGICAL' => 'Biológico',
        'STABILIZATION' => 'Estabilización',
        'DISPOSAL' => 'Disposición final',
        'RECOVERY' => 'Aprovechamiento',
        'CHEMICAL' => 'Químico',
        'LIQUID' => 'Líquido',
        'SLUDGE' => 'Lodos',
        'PHYSICAL' => 'Físico',
    ];

    /**
     * @return array{
     *     subgestor_organization_id: ?int,
     *     items: list<array{waste_id: int, quantity_kg: string, treatment_id: int, treatment_name_snapshot: string, disposal_method: string, first_received_on: ?string, sources: list<array{weight_distribution_line_id: int, waste_service_request_item_id: int, quantity_kg: string}>}>
     * }|null
     */
    public static function build(WasteServiceRequest $request, int $gestorOrganizationId): ?array
    {
        $requestItems = self::countingItems($request->id, $gestorOrganizationId);

        if ($requestItems->isEmpty()) {
            return null;
        }

        $appearances = self::appearances($requestItems->pluck('schedule_item_id')->all(), $gestorOrganizationId)->groupBy('transport_schedule_item_id');
        $lines = self::confirmedLines($appearances->flatten(1)->pluck('group_item_id')->all());

        foreach ($requestItems as $requestItem) {
            if (! self::isReady($appearances->get($requestItem->schedule_item_id, collect()), $lines)) {
                return null;
            }
        }

        $items = self::items($requestItems, $appearances, $lines);

        if ($items === []) {
            return null;
        }

        return [
            'subgestor_organization_id' => self::subgestorFor($request, $lines->flatten(1)->pluck('weight_distribution_id')->unique()->values()->all()),
            'items' => $items,
        ];
    }

    /**
     * Pares (solicitud, gestor) de una distribución: los ítems de solicitud
     * de sus líneas y el gestor del grupo. Una recepción EXTERNAL no da
     * pares (R3).
     *
     * @return list<array{service_request_id: int, gestor_organization_id: int}>
     */
    public static function pairsForDistribution(WeightDistribution $distribution): array
    {
        return DB::table('weight_distribution_lines as l')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->where('l.weight_distribution_id', $distribution->id)
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->whereNotNull('g.gestor_organization_id')
            ->distinct()
            ->orderBy('wsri.service_request_id')->orderBy('g.gestor_organization_id')
            ->get(['wsri.service_request_id', 'g.gestor_organization_id'])
            ->map(fn (object $row) => ['service_request_id' => (int) $row->service_request_id, 'gestor_organization_id' => (int) $row->gestor_organization_id])
            ->all();
    }

    /** Clarification 10: "{tratamiento} ({tipo})", editable en el borrador. */
    public static function disposalMethodFor(Treatment $treatment): string
    {
        $label = self::TREATMENT_TYPE_LABELS[$treatment->treatment_type] ?? null;

        return $label === null ? (string) $treatment->name : "{$treatment->name} ({$label})";
    }

    /** @return Collection<int, object> */
    private static function countingItems(int $serviceRequestId, int $gestorOrganizationId): Collection
    {
        return DB::table('waste_service_request_items as wsri')
            ->join('service_item_statuses as sis', 'sis.id', '=', 'wsri.item_status_id')
            ->join('waste_treatment_approvals as wta', 'wta.id', '=', 'wsri.waste_treatment_approval_id')
            ->join('branch_treatments as bt', 'bt.id', '=', 'wta.branch_treatment_id')
            ->join('transport_schedule_items as tsi', fn ($join) => $join
                ->on('tsi.waste_service_request_item_id', '=', 'wsri.id')
                ->where('tsi.is_active', true)
                ->whereNull('tsi.deleted_at'))
            ->where('wsri.service_request_id', $serviceRequestId)
            ->where('sis.code', 'ACCEPTED')
            ->where('wsri.is_active', true)
            ->whereNull('wsri.deleted_at')
            ->whereNull('wsri.withdrawn_at')
            ->where('bt.organization_id', $gestorOrganizationId)
            ->orderBy('wsri.id')
            ->get(['wsri.id as request_item_id', 'wsri.waste_id', 'bt.treatment_id', 'tsi.id as schedule_item_id']);
    }

    /**
     * Apariciones en grupos del gestor de recepciones PLATFORM, en orden de
     * parada.
     *
     * @param  list<int>  $scheduleItemIds
     * @return Collection<int, object>
     */
    private static function appearances(array $scheduleItemIds, int $gestorOrganizationId): Collection
    {
        return DB::table('unload_reception_group_items as gi')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->leftJoin('transport_route_stops as st', 'st.id', '=', 'r.transport_route_stop_id')
            ->whereIn('gi.transport_schedule_item_id', $scheduleItemIds)
            ->where('g.gestor_organization_id', $gestorOrganizationId)
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->orderBy('st.stop_sequence')->orderBy('r.id')->orderBy('gi.id')
            ->get([
                'gi.id as group_item_id', 'gi.transport_schedule_item_id', 'gi.loaded_weight_kg', 'gi.unloaded_weight_kg',
                'g.pending_unload', 'r.status', 'r.weighed_at',
            ]);
    }

    /**
     * Líneas de distribuciones confirmadas no anuladas, por línea de grupo.
     * T042 H1 (ECO-441): las distribuciones se leen `FOR SHARE OF d`; una
     * anulación concurrente (que las toma `FOR UPDATE`) espera a que el
     * borrador quede escrito, y lo descarta, o ya terminó y aquí no aparece.
     *
     * @param  list<int>  $groupItemIds
     * @return Collection<int, Collection<int, object>>
     */
    private static function confirmedLines(array $groupItemIds): Collection
    {
        if ($groupItemIds === []) {
            return collect();
        }

        return DB::table('weight_distribution_lines as l')
            ->join('weight_distributions as d', 'd.id', '=', 'l.weight_distribution_id')
            ->whereIn('l.unload_reception_group_item_id', $groupItemIds)
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->orderBy('l.id')
            ->lock('for share of d')
            ->get(['l.id', 'l.unload_reception_group_item_id', 'l.quantity_kg', 'l.weight_distribution_id'])
            ->groupBy('unload_reception_group_item_id');
    }

    /**
     * @param  Collection<int, object>  $appearances  del ítem, en orden de parada
     * @param  Collection<int, Collection<int, object>>  $lines
     */
    private static function isReady(Collection $appearances, Collection $lines): bool
    {
        if ($appearances->isEmpty()) {
            return false;
        }

        foreach ($appearances as $appearance) {
            if ($appearance->status !== UnloadReception::STATUS_CLOSED
                || (bool) $appearance->pending_unload
                || $lines->get($appearance->group_item_id, collect())->count() !== 1) {
                return false;
            }
        }

        $last = $appearances->last();

        if ($last->loaded_weight_kg === null) {
            return true;
        }

        $loaded = (string) $last->loaded_weight_kg;
        $remaining = bcsub($loaded, $last->unloaded_weight_kg === null ? $loaded : (string) $last->unloaded_weight_kg, 3);

        return bccomp($remaining, '0', 3) !== 1;
    }

    /**
     * FR-002: un residuo por fila con la suma de sus líneas; fuera los que
     * suman 0 (Clarification 25). Si dos ítems de la solicitud llevan el
     * mismo residuo, se suman y el tratamiento es el del primero.
     *
     * @param  Collection<int, object>  $requestItems
     * @param  Collection<int, Collection<int, object>>  $appearances
     * @param  Collection<int, Collection<int, object>>  $lines
     * @return list<array<string, mixed>>
     */
    private static function items(Collection $requestItems, Collection $appearances, Collection $lines): array
    {
        $treatments = Treatment::query()->withTrashed()->whereKey($requestItems->pluck('treatment_id')->unique()->all())->get(['id', 'name', 'treatment_type'])->keyBy('id');
        $byWaste = [];

        foreach ($requestItems as $requestItem) {
            $wasteId = (int) $requestItem->waste_id;
            $byWaste[$wasteId] ??= ['treatment_id' => (int) $requestItem->treatment_id, 'quantity_kg' => '0.000', 'weighed' => [], 'sources' => []];

            foreach ($appearances->get($requestItem->schedule_item_id, collect()) as $appearance) {
                $line = $lines->get($appearance->group_item_id)->first();
                $quantity = bcadd((string) $line->quantity_kg, '0', 3);
                $byWaste[$wasteId]['quantity_kg'] = bcadd($byWaste[$wasteId]['quantity_kg'], $quantity, 3);
                $byWaste[$wasteId]['sources'][] = [
                    'weight_distribution_line_id' => (int) $line->id,
                    'waste_service_request_item_id' => (int) $requestItem->request_item_id,
                    'quantity_kg' => $quantity,
                ];

                if ($appearance->weighed_at !== null) {
                    $byWaste[$wasteId]['weighed'][] = Carbon::parse($appearance->weighed_at);
                }
            }
        }

        $items = [];

        foreach ($byWaste as $wasteId => $waste) {
            if (bccomp($waste['quantity_kg'], '0', 3) !== 1) {
                continue;
            }

            $treatment = $treatments->get($waste['treatment_id']);
            $first = collect($waste['weighed'])->sort()->first();

            $items[] = [
                'waste_id' => $wasteId,
                'quantity_kg' => $waste['quantity_kg'],
                'treatment_id' => $waste['treatment_id'],
                'treatment_name_snapshot' => (string) ($treatment?->name ?? 'Tratamiento'),
                'disposal_method' => $treatment === null ? 'Tratamiento' : self::disposalMethodFor($treatment),
                'first_received_on' => $first?->copy()->setTimezone(PdfDocumentRenderer::DISPLAY_TIMEZONE)->toDateString(),
                'sources' => $waste['sources'],
            ];
        }

        return $items;
    }

    /**
     * R4: la contraparte CHAIN/DELEGATED con el rol de negocio SUBGESTOR
     * activo; sin contraparte (solicitudes antiguas), la transportadora de la
     * distribución SUBGESTOR más reciente del par.
     *
     * @param  list<int>  $distributionIds
     */
    private static function subgestorFor(WasteServiceRequest $request, array $distributionIds): ?int
    {
        if ($request->counterparty_organization_id !== null) {
            $isIntermediated = in_array($request->effectiveFlowType(), [WasteServiceRequest::FLOW_CHAIN, WasteServiceRequest::FLOW_DELEGATED], true);
            $counterparty = $isIntermediated ? Organization::query()->find($request->counterparty_organization_id) : null;

            return $counterparty !== null && in_array('SUBGESTOR', $counterparty->activeBusinessRoleCodes(), true) ? $counterparty->id : null;
        }

        $carrierId = WeightDistribution::query()
            ->whereKey($distributionIds)
            ->where('mode', WeightDistribution::MODE_SUBGESTOR)
            ->orderByDesc('confirmed_at')->orderByDesc('id')
            ->value('carrier_organization_id');

        return $carrierId === null ? null : (int) $carrierId;
    }
}
