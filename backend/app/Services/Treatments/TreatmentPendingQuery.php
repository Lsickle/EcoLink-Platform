<?php

namespace App\Services\Treatments;

use App\Models\UnloadReception;
use App\Services\PdfDocumentRenderer;
use App\Services\ReceivedLots\GroupCap;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Spec 025 (T010; contracts §1; FR-001, FR-002) reescrito por la spec 028
 * (T009; contracts §2; research R1 a R3; FR-004, FR-005): residuos recibidos
 * por un gestor (`received_lots`), agrupados o por residuo, de recepciones
 * PLATFORM cerradas (las EXTERNAL no tienen lotes: las trata un tercero). Ya
 * no se exige la distribución confirmada (reemplaza el FR-001 de la 025).
 *
 * Sede de recepción = `received_lots.receiving_branch_id` (el tratamiento se
 * registra en cualquier sede del gestor con el tratamiento vigente, decisión
 * 2 del 2026-11-27); tratamiento = `received_lots.treatment_id`; "recibido
 * el" = `unload_receptions.weighed_at`. En un agrupado no hay generador,
 * solicitud ni residuo: van los conteos del grupo.
 *
 * Pendiente = con saldo (`TreatmentBalance`, mismo cálculo en SQL).
 */
final class TreatmentPendingQuery
{
    public const FILTERS = ['branch_id', 'treatment_id', 'generator_organization_id', 'received_from', 'received_to', 'gestor_organization_id', 'eligible_branch_id', 'available_only'];

    /**
     * Lotes del gestor, con o sin saldo. `null` = de todos los gestores
     * (staff de EcoLink en solo lectura, decisión 1 del 2026-11-27).
     */
    public static function lots(?int $gestorOrganizationId): Builder
    {
        return DB::table('received_lots as l')
            ->join('unload_reception_groups as g', 'g.id', '=', 'l.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->where('r.status', UnloadReception::STATUS_CLOSED)
            ->when($gestorOrganizationId !== null, fn (Builder $query) => $query->where('l.gestor_organization_id', $gestorOrganizationId));
    }

    /**
     * FR-004: pendientes con filtros, ordenados por recepción.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function pending(?int $gestorOrganizationId, array $filters = []): Builder
    {
        $query = self::withRowColumns(self::lots($gestorOrganizationId))
            ->whereRaw(self::balanceSql().' > 0')
            ->orderBy('r.weighed_at')->orderBy('l.id');

        return self::applyFilters($query, $filters);
    }

    /**
     * Contexto de lotes concretos del gestor (para crear y cerrar saldo).
     *
     * @param  list<int>  $lotIds
     * @return array<int, object>
     */
    public static function context(int $gestorOrganizationId, array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        return self::withRowColumns(self::lots($gestorOrganizationId))
            ->whereIn('l.id', $lotIds)
            ->get()
            ->keyBy('lot_id')
            ->all();
    }

    /**
     * Ids de los lotes del gestor por uuid (los ajenos o inexistentes no
     * aparecen).
     *
     * @param  list<string>  $uuids
     * @return array<string, int> uuid => id
     */
    public static function idsByUuid(int $gestorOrganizationId, array $uuids): array
    {
        $uuids = array_values(array_filter(array_unique($uuids), fn ($uuid) => is_string($uuid) && Str::isUuid($uuid)));

        if ($uuids === []) {
            return [];
        }

        return self::lots($gestorOrganizationId)->whereIn('l.uuid', $uuids)->pluck('l.id', 'l.uuid')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Contexto de lotes sin filtrar por gestor (para presentar las entradas
     * de un tratamiento ya creado).
     *
     * @param  list<int>  $lotIds
     * @return array<int, object>
     */
    public static function contextForPresentation(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        $query = DB::table('received_lots as l')
            ->join('unload_reception_groups as g', 'g.id', '=', 'l.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id');

        return self::withRowColumns($query)->whereIn('l.id', $lotIds)->get()->keyBy('lot_id')->all();
    }

    /**
     * Saldo del lote en SQL (mismo cálculo que `TreatmentBalance::forLots()`,
     * `balance_kg`).
     */
    public static function balanceSql(): string
    {
        $treated = '(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
            JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
            WHERE i.received_lot_id = l.id AND e.finalized_at IS NOT NULL)';
        $closed = '(SELECT COALESCE(SUM(c.quantity_kg), 0) FROM waste_treatment_balance_closures c WHERE c.received_lot_id = l.id)';
        // Clarification 20: el tope del grupo controla solo lo tratado.
        $groupDone = '(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
            JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
            JOIN received_lots gl ON gl.id = i.received_lot_id
            WHERE gl.unload_reception_group_id = l.unload_reception_group_id AND e.finalized_at IS NOT NULL)';
        $distributed = '(SELECT SUM(COALESCE(wl.quantity_kg, 0)) FROM weight_distribution_lines wl
            JOIN weight_distributions d ON d.id = wl.weight_distribution_id
            WHERE wl.unload_reception_group_item_id = l.unload_reception_group_item_id
            AND d.confirmed_at IS NOT NULL AND d.annulled_at IS NULL)';
        $cap = GroupCap::sql('g');

        return "(CASE WHEN l.kind = 'GROUPED' THEN {$cap} - {$treated} - {$closed}
            WHEN {$distributed} IS NOT NULL THEN {$distributed} - {$treated} - {$closed}
            ELSE {$cap} - ({$groupDone}) END)";
    }

    /** Lo que el grupo del lote todavía admite (`available_kg`), en SQL. */
    private static function availableSql(): string
    {
        return '('.GroupCap::sql('g').' - (SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
            JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
            JOIN received_lots gl ON gl.id = i.received_lot_id
            WHERE gl.unload_reception_group_id = l.unload_reception_group_id AND e.cancelled_at IS NULL))';
    }

    /**
     * Contracts §1 (acuerdo con la web): opciones de los filtros de lo que
     * el gestor tiene: sus sedes activas, los tratamientos que tiene
     * habilitados y los generadores con residuos distribuidos para él. Para
     * el staff sin gestor elegido (`null`), las sedes de recepción, los
     * tratamientos y los generadores de todas las líneas, más `gestors`.
     *
     * @return array{branches: list<array{id: int, name: string}>, treatments: list<array{id: int, name: string}>, generators: list<array{id: int, name: string}>, gestors?: list<array{id: int, name: string}>}
     */
    public static function filterOptions(?int $gestorOrganizationId, bool $withGestors = false): array
    {
        $pairs = fn ($rows) => $rows->map(fn ($row) => ['id' => (int) $row->id, 'name' => (string) $row->name])->values()->all();

        $options = [
            'branches' => $pairs(DB::table('branches')
                ->when($gestorOrganizationId !== null,
                    fn ($query) => $query->where('organization_id', $gestorOrganizationId)->where('is_active', true),
                    fn ($query) => $query->whereIn('id', self::lots(null)->select('l.receiving_branch_id')))
                ->whereNull('deleted_at')->orderBy('name')->get(['id', 'name'])),
            'treatments' => $pairs(DB::table('treatments as t')
                ->when($gestorOrganizationId !== null,
                    fn ($query) => $query->whereIn('t.id', DB::table('branch_treatments')->where('organization_id', $gestorOrganizationId)->whereNull('deleted_at')->select('treatment_id')),
                    fn ($query) => $query->whereIn('t.id', self::lots(null)->select('l.treatment_id')))
                ->orderBy('t.name')->get(['t.id', 't.name'])),
            'generators' => $pairs(DB::table('organizations as o')
                ->whereIn('o.id', self::generatorsOf($gestorOrganizationId))
                ->orderBy('o.legal_name')->get(['o.id', 'o.legal_name as name'])),
        ];

        if ($withGestors) {
            $options['gestors'] = $pairs(DB::table('organizations as o')
                ->whereIn('o.id', self::lots(null)->select('l.gestor_organization_id'))
                ->orderBy('o.legal_name')->get(['o.id', 'o.legal_name as name']));
        }

        return $options;
    }

    /**
     * Decisión 2 (2026-11-27, FR-003 ajustado): sedes del gestor donde cada
     * tratamiento está habilitado y vigente hoy, para el selector de sede.
     *
     * @param  list<array{gestor: int, treatment: int}>  $pairs
     * @return array<string, list<array{id: int, name: string}>> clave "gestor|tratamiento"
     */
    public static function eligibleBranches(array $pairs): array
    {
        if ($pairs === []) {
            return [];
        }

        $rows = TreatmentExecutionService::enabledBranchTreatments()
            ->join('branches as b', 'b.id', '=', 'branch_treatments.branch_id')
            ->whereNull('b.deleted_at')
            ->where('b.is_active', true)
            ->whereIn('branch_treatments.organization_id', array_unique(array_column($pairs, 'gestor')))
            ->whereIn('branch_treatments.treatment_id', array_unique(array_column($pairs, 'treatment')))
            ->orderBy('b.name')
            ->get(['branch_treatments.organization_id', 'branch_treatments.treatment_id', 'b.id', 'b.name']);

        $eligible = [];

        foreach ($rows as $row) {
            $key = $row->organization_id.'|'.$row->treatment_id;
            $eligible[$key] ??= [];

            if (! in_array((int) $row->id, array_column($eligible[$key], 'id'), true)) {
                $eligible[$key][] = ['id' => (int) $row->id, 'name' => (string) $row->name];
            }
        }

        return $eligible;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private static function applyFilters(Builder $query, array $filters): Builder
    {
        $zone = PdfDocumentRenderer::DISPLAY_TIMEZONE;

        return $query
            ->when($filters['gestor_organization_id'] ?? null, fn (Builder $q, $id) => $q->where('l.gestor_organization_id', (int) $id))
            // /code-review 6: el tratamiento del lote está habilitado y vigente en esa sede del gestor.
            ->when($filters['eligible_branch_id'] ?? null, fn (Builder $q, $id) => $q->whereExists(TreatmentExecutionService::enabledBranchTreatments()
                ->where('branch_treatments.branch_id', (int) $id)
                ->whereColumn('branch_treatments.organization_id', 'l.gestor_organization_id')
                ->whereColumn('branch_treatments.treatment_id', 'l.treatment_id')
                ->select(DB::raw(1))
                ->toBase()))
            ->when((bool) ($filters['available_only'] ?? false), fn (Builder $q) => $q->whereRaw(self::availableSql().' > 0'))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, $id) => $q->where('l.receiving_branch_id', (int) $id))
            ->when($filters['treatment_id'] ?? null, fn (Builder $q, $id) => $q->where('l.treatment_id', (int) $id))
            // En un agrupado, si el grupo tiene residuos de ese generador.
            ->when($filters['generator_organization_id'] ?? null, fn (Builder $q, $id) => $q->whereExists(fn ($items) => $items
                ->select(DB::raw(1))
                ->from('unload_reception_group_items as fgi')
                ->join('transport_schedule_items as ftsi', 'ftsi.id', '=', 'fgi.transport_schedule_item_id')
                ->join('waste_service_request_items as fwsri', 'fwsri.id', '=', 'ftsi.waste_service_request_item_id')
                ->join('waste_service_requests as fwsr', 'fwsr.id', '=', 'fwsri.service_request_id')
                ->whereColumn('fgi.unload_reception_group_id', 'l.unload_reception_group_id')
                ->where(fn ($own) => $own->whereNull('l.unload_reception_group_item_id')->orWhereColumn('fgi.id', 'l.unload_reception_group_item_id'))
                ->where('fwsr.organization_id', (int) $id)))
            ->when($filters['received_from'] ?? null, fn (Builder $q, $date) => $q->where('r.weighed_at', '>=', Carbon::createFromFormat('!Y-m-d', (string) $date, $zone)->utc()))
            ->when($filters['received_to'] ?? null, fn (Builder $q, $date) => $q->where('r.weighed_at', '<', Carbon::createFromFormat('!Y-m-d', (string) $date, $zone)->addDay()->utc()));
    }

    /** Generadores con residuos en lotes del gestor (filtro). */
    private static function generatorsOf(?int $gestorOrganizationId): Builder
    {
        return self::lots($gestorOrganizationId)
            ->join('unload_reception_group_items as ogi', 'ogi.unload_reception_group_id', '=', 'l.unload_reception_group_id')
            ->join('transport_schedule_items as otsi', 'otsi.id', '=', 'ogi.transport_schedule_item_id')
            ->join('waste_service_request_items as owsri', 'owsri.id', '=', 'otsi.waste_service_request_item_id')
            ->join('waste_service_requests as owsr', 'owsr.id', '=', 'owsri.service_request_id')
            ->select('owsr.organization_id');
    }

    private static function withRowColumns(Builder $query): Builder
    {
        return $query
            ->join('reception_group_handlings as h', 'h.id', '=', 'l.reception_group_handling_id')
            ->join('treatments as t', 't.id', '=', 'l.treatment_id')
            ->join('branches as b', 'b.id', '=', 'l.receiving_branch_id')
            ->leftJoin('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->leftJoin('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->leftJoin('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->leftJoin('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
            ->leftJoin('organizations as gen', 'gen.id', '=', 'wsr.organization_id')
            ->leftJoin('wastes as w', 'w.id', '=', 'tsi.waste_id')
            ->select([
                'l.id as lot_id', 'l.uuid as lot_uuid', 'l.kind', 'l.unload_reception_group_id as group_id', 'l.unload_reception_group_item_id as group_item_id',
                'h.grouped_name', 'g.waste_count', 'g.generator_count',
                'gen.id as generator_id', 'gen.legal_name as generator_name',
                'wsr.id as service_request_id', 'wsr.uuid as service_request_uuid', 'wsr.request_code as service_request_code',
                'wsri.id as request_item_id',
                'w.id as waste_id', 'w.name as waste_name', 'w.code as waste_code',
                'l.treatment_id', 't.name as treatment_name', 'l.gestor_organization_id',
                'l.receiving_branch_id as branch_id', 'b.name as branch_name', 'r.weighed_at',
            ]);
    }
}
