<?php

namespace App\Services\Treatments;

use App\Models\UnloadReception;
use App\Services\PdfDocumentRenderer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T010; contracts §1; FR-001, FR-002; research R1): residuos
 * distribuidos de un gestor.
 *
 * Una línea cuenta si es de una distribución CONFIRMADA no anulada, de una
 * recepción PLATFORM (las EXTERNAL las trata un tercero, US1-4), y su grupo es
 * del gestor (`unload_reception_groups.gestor_organization_id`, el emisor del
 * certificado, T002). Sede de recepción = `unload_receptions.receiving_branch_id`
 * (el tratamiento se registra en cualquier sede del gestor con el
 * tratamiento vigente, decisión 2 del 2026-11-27);
 * tratamiento = `unload_reception_groups.treatment_id`; "recibido el" =
 * `unload_receptions.weighed_at`.
 *
 * Pendiente = con saldo (distribuido − tratado finalizado − cerrado > 0).
 */
final class TreatmentPendingQuery
{
    public const FILTERS = ['branch_id', 'treatment_id', 'generator_organization_id', 'received_from', 'received_to', 'gestor_organization_id', 'eligible_branch_id', 'available_only'];

    /** SQL del tratado (finalizados) de `l`. */
    private const TREATED_SQL = '(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
        JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
        WHERE i.weight_distribution_line_id = l.id AND e.finalized_at IS NOT NULL)';

    /** Comprometido en tratamientos pendientes o en proceso de `l`. */
    private const COMMITTED_SQL = '(SELECT COALESCE(SUM(i.quantity_kg), 0) FROM waste_treatment_execution_inputs i
        JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
        WHERE i.weight_distribution_line_id = l.id AND e.finalized_at IS NULL AND e.cancelled_at IS NULL)';

    private const CLOSED_SQL = '(SELECT COALESCE(SUM(c.quantity_kg), 0) FROM waste_treatment_balance_closures c WHERE c.weight_distribution_line_id = l.id)';

    /**
     * Líneas del gestor, con o sin saldo. `null` = de todos los gestores
     * (staff de EcoLink en solo lectura, decisión 1 del 2026-11-27).
     */
    public static function lines(?int $gestorOrganizationId): Builder
    {
        return DB::table('weight_distribution_lines as l')
            ->join('weight_distributions as d', 'd.id', '=', 'l.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->where('r.mode', UnloadReception::MODE_PLATFORM)
            ->when($gestorOrganizationId !== null, fn (Builder $query) => $query->where('g.gestor_organization_id', $gestorOrganizationId));
    }

    /**
     * FR-001, FR-002: pendientes con filtros, ordenadas por recepción.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function pending(?int $gestorOrganizationId, array $filters = []): Builder
    {
        $query = self::withRowColumns(self::lines($gestorOrganizationId))
            ->whereRaw('COALESCE(l.quantity_kg, 0) - '.self::TREATED_SQL.' - '.self::CLOSED_SQL.' > 0')
            ->orderBy('r.weighed_at')->orderBy('l.id');

        return self::applyFilters($query, $filters);
    }

    /**
     * Contexto de líneas concretas del gestor (para crear y para el detalle).
     *
     * @param  list<int>  $lineIds
     * @return array<int, object>
     */
    public static function context(int $gestorOrganizationId, array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        return self::withRowColumns(self::lines($gestorOrganizationId))
            ->whereIn('l.id', $lineIds)
            ->get()
            ->keyBy('line_id')
            ->all();
    }

    /**
     * Contexto de líneas sin filtrar por gestor ni estado de la distribución
     * (para presentar las entradas de un tratamiento ya creado).
     *
     * @param  list<int>  $lineIds
     * @return array<int, object>
     */
    public static function contextForPresentation(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        $query = DB::table('weight_distribution_lines as l')
            ->join('weight_distributions as d', 'd.id', '=', 'l.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id');

        return self::withRowColumns($query)->whereIn('l.id', $lineIds)->get()->keyBy('line_id')->all();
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
                    fn ($query) => $query->whereIn('id', self::lines(null)->select('r.receiving_branch_id')))
                ->whereNull('deleted_at')->orderBy('name')->get(['id', 'name'])),
            'treatments' => $pairs(DB::table('treatments as t')
                ->when($gestorOrganizationId !== null,
                    fn ($query) => $query->whereIn('t.id', DB::table('branch_treatments')->where('organization_id', $gestorOrganizationId)->whereNull('deleted_at')->select('treatment_id')),
                    fn ($query) => $query->whereIn('t.id', self::lines(null)->select('g.treatment_id')))
                ->orderBy('t.name')->get(['t.id', 't.name'])),
            'generators' => $pairs(DB::table('organizations as o')
                ->whereIn('o.id', self::lines($gestorOrganizationId)->select('l.generator_organization_id'))
                ->orderBy('o.legal_name')->get(['o.id', 'o.legal_name as name'])),
        ];

        if ($withGestors) {
            $options['gestors'] = $pairs(DB::table('organizations as o')
                ->whereIn('o.id', self::lines(null)->select('g.gestor_organization_id'))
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
            ->when($filters['gestor_organization_id'] ?? null, fn (Builder $q, $id) => $q->where('g.gestor_organization_id', (int) $id))
            // /code-review 6: el tratamiento del grupo está habilitado y vigente en esa sede del gestor.
            ->when($filters['eligible_branch_id'] ?? null, fn (Builder $q, $id) => $q->whereExists(TreatmentExecutionService::enabledBranchTreatments()
                ->where('branch_treatments.branch_id', (int) $id)
                ->whereColumn('branch_treatments.organization_id', 'g.gestor_organization_id')
                ->whereColumn('branch_treatments.treatment_id', 'g.treatment_id')
                ->select(DB::raw(1))
                ->toBase()))
            ->when((bool) ($filters['available_only'] ?? false), fn (Builder $q) => $q->whereRaw('COALESCE(l.quantity_kg, 0) - '.self::TREATED_SQL.' - '.self::CLOSED_SQL.' - '.self::COMMITTED_SQL.' > 0'))
            ->when($filters['branch_id'] ?? null, fn (Builder $q, $id) => $q->where('r.receiving_branch_id', (int) $id))
            ->when($filters['treatment_id'] ?? null, fn (Builder $q, $id) => $q->where('g.treatment_id', (int) $id))
            ->when($filters['generator_organization_id'] ?? null, fn (Builder $q, $id) => $q->where('l.generator_organization_id', (int) $id))
            ->when($filters['received_from'] ?? null, fn (Builder $q, $date) => $q->where('r.weighed_at', '>=', Carbon::createFromFormat('!Y-m-d', (string) $date, $zone)->utc()))
            ->when($filters['received_to'] ?? null, fn (Builder $q, $date) => $q->where('r.weighed_at', '<', Carbon::createFromFormat('!Y-m-d', (string) $date, $zone)->addDay()->utc()));
    }

    private static function withRowColumns(Builder $query): Builder
    {
        return $query
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'tsi.waste_service_request_item_id')
            ->join('waste_service_requests as wsr', 'wsr.id', '=', 'wsri.service_request_id')
            ->join('organizations as gen', 'gen.id', '=', 'l.generator_organization_id')
            ->join('wastes as w', 'w.id', '=', 'l.waste_id')
            ->join('treatments as t', 't.id', '=', 'g.treatment_id')
            ->join('branches as b', 'b.id', '=', 'r.receiving_branch_id')
            ->select([
                'l.id as line_id', 'l.waste_id', 'l.quantity_kg',
                'gen.id as generator_id', 'gen.legal_name as generator_name',
                'wsr.id as service_request_id', 'wsr.uuid as service_request_uuid', 'wsr.request_code as service_request_code',
                'w.name as waste_name', 'w.code as waste_code',
                'g.treatment_id', 't.name as treatment_name', 'g.gestor_organization_id',
                'r.receiving_branch_id as branch_id', 'b.name as branch_name', 'r.weighed_at',
            ]);
    }
}
