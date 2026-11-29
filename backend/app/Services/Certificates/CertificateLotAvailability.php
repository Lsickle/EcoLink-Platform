<?php

namespace App\Services\Certificates;

use App\Exceptions\CodedUnprocessable;
use App\Models\Certificate;
use App\Models\CertificateLotCommitment;
use App\Models\ReceivedLot;
use App\Services\Treatments\TreatmentBalance;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (T011; research R4; FR-007 a FR-013, FR-012a; Clarifications 3 a
 * 6; SC-002, SC-004): un certificado se emite cuando, para cada residuo, lo
 * tratado y aún no comprometido de su lote alcanza lo distribuido.
 *
 *   - **Necesidad** de un ítem en un lote: Σ de sus fuentes
 *     (`certificate_item_sources`) cuya línea cae en ese lote (Agrupado:
 *     cualquier ítem del grupo; Por residuo: el propio).
 *   - **Disponible** de un lote (FR-007): Σ entradas de tratamientos
 *     finalizados + Σ cierres de saldo − Σ compromisos vigentes (también los
 *     de origen heredado, Clarification 19; nunca negativo). Por residuo,
 *     nunca más que lo distribuido a su residuo (lo tratado de más es
 *     diferencia y no se certifica, FR-012a, Clarification 9).
 *   - **Asignación** (FR-009, Clarification 6): por ítem (orden de id) y por
 *     fuente, toma de los orígenes del lote en orden `finished_on,
 *     finalized_at, id` de los tratamientos y después de los cierres
 *     (`created_at, id`); parte un origen si hace falta.
 *   - **Fechas y método** (FR-010): `treated_from` = el menor inicio y
 *     `treated_until` el mayor fin de los tratamientos usados; un cierre
 *     aporta las del último tratamiento finalizado de su lote (la 025 exige
 *     al menos uno). Método = los métodos aplicados distintos, en el orden de
 *     la asignación (`CertificateTreatmentSummary::joinedMethods`).
 *
 * ORDEN DE BLOQUEO GLOBAL (el mismo que tratamientos y cierres de saldo):
 * distribuciones `FOR SHARE` → `reception_group_handlings` de los lotes del
 * certificado `FOR UPDATE` en orden de id ({@see self::lockLotsOf()}) →
 * certificado `FOR UPDATE`. Así dos emisiones sobre el mismo agrupado se
 * serializan y la segunda ve lo que comprometió la primera (FR-009, SC-002);
 * un tratamiento, cierre o cambio de modo del grupo espera o ya terminó. El
 * trigger `certificate_lot_commitments_guard` es la defensa en profundidad
 * (nunca más que lo del origen).
 */
final class CertificateLotAvailability
{
    /**
     * Bloquea los manejos de los grupos de los lotes que usa el certificado
     * (por sus fuentes y por sus compromisos), en orden de id.
     *
     * @return list<int>
     */
    public static function lockLotsOf(Certificate $certificate): array
    {
        $lotIds = array_values(array_unique([
            ...self::sources([$certificate->id])->pluck('lot_id')->filter()->map(fn ($id) => (int) $id)->all(),
            ...DB::table('certificate_lot_commitments')->where('certificate_id', $certificate->id)->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all(),
        ]));

        return TreatmentBalance::lockForLots($lotIds);
    }

    /**
     * FR-008, FR-009: dentro de la emisión (manejos y certificado ya
     * bloqueados). Si algún lote no alcanza, o un ítem queda sin fechas
     * reales, 422 `TREATMENT_PENDING` con `missing` por lote y `pending` por
     * ítem. Si alcanza, registra los compromisos y devuelve, por ítem, las
     * fechas y los métodos.
     *
     * @return array<int, array{treated_from: ?string, treated_until: ?string, methods: list<string>}>
     */
    public static function allocate(Certificate $certificate): array
    {
        $plan = self::plan([$certificate->id])[$certificate->id];

        if (! $plan['ready']) {
            $certificate->loadMissing('generatorOrganization:id,legal_name');
            $items = $certificate->items()->with('waste:id,name')->get()->keyBy('id');

            throw CodedUnprocessable::because(CertificateService::TREATMENT_PENDING, 'items', 'Para emitir, lo tratado y aún no certificado debe alcanzar la cantidad de cada residuo del certificado.', [
                'missing' => $plan['missing'],
                'pending' => collect($plan['items'])->filter(fn (array $item) => ! $item['ready'])->map(fn (array $item, int $itemId) => [
                    'item_id' => $itemId,
                    'waste' => ['id' => $items[$itemId]?->waste_id, 'name' => $items[$itemId]?->waste?->name],
                    'generator' => ['id' => $certificate->generator_organization_id, 'name' => $certificate->generatorOrganization?->legal_name],
                    'balance_kg' => $item['missing_kg'],
                ])->values()->all(),
            ]);
        }

        $now = now();
        $rows = array_map(fn (array $piece) => [
            'certificate_id' => $certificate->id,
            'certificate_item_id' => $piece['item_id'],
            'waste_service_request_item_id' => $piece['request_item_id'],
            'received_lot_id' => $piece['lot_id'],
            'waste_treatment_execution_id' => $piece['execution_id'],
            'waste_treatment_balance_closure_id' => $piece['closure_id'],
            'quantity_kg' => $piece['quantity_kg'],
            'created_at' => $now,
        ], $plan['pieces']);

        foreach (array_chunk($rows, 500) as $chunk) {
            CertificateLotCommitment::query()->insert($chunk);
        }

        return array_map(fn (array $item) => [
            'treated_from' => $item['treated_from'],
            'treated_until' => $item['treated_until'],
            'methods' => $item['methods'],
        ], $plan['items']);
    }

    /** FR-011: al revocar, los kilos comprometidos vuelven a estar disponibles. */
    public static function release(Certificate $certificate): int
    {
        return CertificateLotCommitment::query()
            ->where('certificate_id', $certificate->id)
            ->whereNull('released_at')
            ->update(['released_at' => now()]);
    }

    /**
     * FR-012 (filtro "listos para emitir"): de los certificados dados, los
     * que hoy se podrían emitir (cada uno por separado).
     *
     * @param  list<int>  $certificateIds
     * @return list<int>
     */
    public static function readyCertificateIds(array $certificateIds): array
    {
        return array_keys(array_filter(self::plan($certificateIds), fn (array $plan) => $plan['ready']));
    }

    /**
     * Simulación de la asignación de cada certificado contra lo disponible
     * hoy (sin bloquear ni escribir), independiente para cada uno.
     *
     * @param  list<int>  $certificateIds
     * @return array<int, array{ready: bool, missing: list<array<string, mixed>>, pieces: list<array<string, mixed>>, items: array<int, array<string, mixed>>}>
     */
    public static function plan(array $certificateIds): array
    {
        $certificateIds = array_values(array_unique(array_map('intval', $certificateIds)));

        if ($certificateIds === []) {
            return [];
        }

        $sources = self::sources($certificateIds);
        $itemIds = DB::table('certificate_items')->whereIn('certificate_id', $certificateIds)->orderBy('id')->get(['id', 'certificate_id']);
        $lotIds = $sources->pluck('lot_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
        $lots = self::lotsInfo($lotIds);
        $origins = self::origins($lotIds);
        $lastTreatment = self::lastTreatmentByLot($lotIds);

        $plans = [];

        foreach ($certificateIds as $certificateId) {
            $state = $origins;
            $left = array_map(fn (array $lot) => $lot['available_kg'], $lots);
            $plan = ['pieces' => [], 'items' => [], 'lot_needed' => [], 'lot_uncovered' => []];

            foreach ($itemIds->where('certificate_id', $certificateId) as $item) {
                $plan['items'][(int) $item->id] = ['lots' => [], 'missing_kg' => '0.000', 'executions' => [], 'from' => [], 'until' => [], 'methods' => []];
            }

            foreach ($sources->where('certificate_id', $certificateId) as $source) {
                $itemId = (int) $source->item_id;
                $lotId = $source->lot_id === null ? null : (int) $source->lot_id;
                $need = TreatmentBalance::kg($source->quantity_kg);
                $key = $lotId ?? 0;
                $plan['items'][$itemId]['lots'][$key] ??= ['needed' => '0.000', 'uncovered' => '0.000'];
                $plan['items'][$itemId]['lots'][$key]['needed'] = bcadd($plan['items'][$itemId]['lots'][$key]['needed'], $need, 3);
                $plan['lot_needed'][$key] = bcadd($plan['lot_needed'][$key] ?? '0', $need, 3);

                if ($lotId !== null) {
                    foreach ($state[$lotId] ?? [] as $index => $origin) {
                        if (bccomp($need, '0', 3) !== 1 || bccomp($left[$lotId], '0', 3) !== 1) {
                            break;
                        }

                        if (bccomp($origin['left'], '0', 3) !== 1) {
                            continue;
                        }

                        $take = self::minKg($origin['left'], $need, $left[$lotId]);
                        $state[$lotId][$index]['left'] = bcsub($origin['left'], $take, 3);
                        $left[$lotId] = bcsub($left[$lotId], $take, 3);
                        $need = bcsub($need, $take, 3);

                        $plan['pieces'][] = [
                            'item_id' => $itemId,
                            'request_item_id' => (int) $source->request_item_id,
                            'lot_id' => $lotId,
                            'execution_id' => $origin['execution_id'],
                            'closure_id' => $origin['closure_id'],
                            'quantity_kg' => $take,
                        ];

                        $dated = $origin['execution_id'] !== null ? $origin : ($lastTreatment[$lotId] ?? null);

                        if ($dated !== null) {
                            $plan['items'][$itemId]['from'][] = $dated['started_on'];
                            $plan['items'][$itemId]['until'][] = $dated['finished_on'];
                            $method = trim((string) $dated['method']);

                            if ($method !== '' && ! in_array($method, $plan['items'][$itemId]['methods'], true)) {
                                $plan['items'][$itemId]['methods'][] = $method;
                            }

                            $plan['items'][$itemId]['executions'][$dated['execution_id']] = ['uuid' => $dated['uuid'], 'code' => $dated['code']];
                        }
                    }
                }

                if (bccomp($need, '0', 3) === 1) {
                    $plan['items'][$itemId]['lots'][$key]['uncovered'] = bcadd($plan['items'][$itemId]['lots'][$key]['uncovered'], $need, 3);
                    $plan['items'][$itemId]['missing_kg'] = bcadd($plan['items'][$itemId]['missing_kg'], $need, 3);
                    $plan['lot_uncovered'][$key] = bcadd($plan['lot_uncovered'][$key] ?? '0', $need, 3);
                }
            }

            $plans[$certificateId] = self::finish($plan, $lots);
        }

        return $plans;
    }

    /**
     * Fuentes de los certificados con el lote al que caen (null si su grupo
     * no tiene lotes: p. ej. una recepción sin manejo).
     *
     * @param  list<int>  $certificateIds
     * @return Collection<int, object{certificate_id: int, item_id: int, request_item_id: int, line_id: int, quantity_kg: string, lot_id: ?int}>
     */
    public static function sources(array $certificateIds): Collection
    {
        return DB::table('certificate_items as i')
            ->join('certificate_item_sources as s', 's.certificate_item_id', '=', 'i.id')
            ->join('weight_distribution_lines as wl', 'wl.id', '=', 's.weight_distribution_line_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'wl.unload_reception_group_item_id')
            ->leftJoin('received_lots as lot', fn ($join) => $join
                ->on(fn ($match) => $match
                    ->where(fn ($grouped) => $grouped->where('lot.kind', ReceivedLot::KIND_GROUPED)->whereColumn('lot.unload_reception_group_id', 'gi.unload_reception_group_id'))
                    ->orWhere(fn ($perWaste) => $perWaste->where('lot.kind', ReceivedLot::KIND_PER_WASTE)->whereColumn('lot.unload_reception_group_item_id', 'gi.id'))))
            ->whereIn('i.certificate_id', $certificateIds)
            ->orderBy('i.id')->orderBy('s.weight_distribution_line_id')
            ->get(['i.certificate_id', 'i.id as item_id', 's.waste_service_request_item_id as request_item_id', 's.weight_distribution_line_id as line_id', 's.quantity_kg', 'lot.id as lot_id']);
    }

    /**
     * FR-007: disponible para certificar de cada lote (y su nombre).
     *
     * @param  list<int>  $lotIds
     * @return array<int, array{uuid: string, kind: string, name: ?string, available_kg: string}>
     */
    public static function lotsInfo(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        $balances = TreatmentBalance::forLots($lotIds);
        $committed = DB::table('certificate_lot_commitments')->whereIn('received_lot_id', $lotIds)->whereNull('released_at')
            ->groupBy('received_lot_id')->selectRaw('received_lot_id, SUM(quantity_kg) as kg')->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->received_lot_id => TreatmentBalance::kg($row->kg)]);
        $rows = DB::table('received_lots as l')
            ->join('reception_group_handlings as h', 'h.id', '=', 'l.reception_group_handling_id')
            ->leftJoin('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->leftJoin('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->leftJoin('wastes as w', 'w.id', '=', 'tsi.waste_id')
            ->whereIn('l.id', $lotIds)
            ->get(['l.id', 'l.uuid', 'l.kind', 'h.grouped_name', 'w.name as waste_name']);

        $info = [];

        foreach ($rows as $row) {
            $balance = $balances[(int) $row->id];
            $certifiable = bcadd($balance['treated_kg'], $balance['closed_kg'], 3);

            if ($row->kind === ReceivedLot::KIND_PER_WASTE) {
                $certifiable = self::minKg($certifiable, $balance['distributed_kg'] ?? '0.000');
            }

            $available = bcsub($certifiable, $committed[(int) $row->id] ?? '0.000', 3);

            $info[(int) $row->id] = [
                'uuid' => (string) $row->uuid,
                'kind' => (string) $row->kind,
                'name' => $row->kind === ReceivedLot::KIND_GROUPED ? $row->grouped_name : $row->waste_name,
                'available_kg' => bccomp($available, '0', 3) === -1 ? '0.000' : $available,
            ];
        }

        return $info;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  array<int, array<string, mixed>>  $lots
     * @return array<string, mixed>
     */
    private static function finish(array $plan, array $lots): array
    {
        $lotRow = fn (int $lotId, string $needed, string $uncovered) => [
            'lot_uuid' => $lots[$lotId]['uuid'] ?? null,
            'kind' => $lots[$lotId]['kind'] ?? null,
            'name' => $lots[$lotId]['name'] ?? null,
            'needed_kg' => $needed,
            'available_kg' => $lots[$lotId]['available_kg'] ?? '0.000',
            'missing_kg' => $uncovered,
        ];

        $items = [];
        $ready = true;

        foreach ($plan['items'] as $itemId => $item) {
            $itemReady = bccomp($item['missing_kg'], '0', 3) !== 1 && $item['from'] !== [] && $item['until'] !== [];
            $ready = $ready && $itemReady;

            $items[$itemId] = [
                'lots' => array_values(array_map(fn (int $lotId, array $lot) => $lotRow($lotId, $lot['needed'], $lot['uncovered']), array_keys($item['lots']), $item['lots'])),
                'ready' => $itemReady,
                'missing_kg' => $item['missing_kg'],
                'treated_from' => $item['from'] === [] ? null : min($item['from']),
                'treated_until' => $item['until'] === [] ? null : max($item['until']),
                'methods' => $item['methods'],
                'executions' => array_values($item['executions']),
            ];
        }

        $missing = [];

        foreach ($plan['lot_uncovered'] as $lotId => $uncovered) {
            $missing[] = $lotRow((int) $lotId, $plan['lot_needed'][$lotId], $uncovered);
        }

        return ['ready' => $ready && $plan['items'] !== [], 'missing' => $missing, 'pieces' => $plan['pieces'], 'items' => $items];
    }

    /**
     * Orígenes de cada lote en el orden de la asignación (R4): entradas de
     * tratamientos finalizados y después los cierres, con lo que les queda
     * sin comprometer.
     *
     * @param  list<int>  $lotIds
     * @return array<int, list<array{execution_id: ?int, closure_id: ?int, left: string, started_on: ?string, finished_on: ?string, method: ?string, uuid: ?string, code: ?string}>>
     */
    private static function origins(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        $committedByExecution = DB::table('certificate_lot_commitments')->whereIn('received_lot_id', $lotIds)->whereNull('released_at')->whereNotNull('waste_treatment_execution_id')
            ->groupBy('received_lot_id', 'waste_treatment_execution_id')->selectRaw('received_lot_id, waste_treatment_execution_id, SUM(quantity_kg) as kg')->get()
            ->mapWithKeys(fn (object $row) => [$row->received_lot_id.':'.$row->waste_treatment_execution_id => TreatmentBalance::kg($row->kg)]);
        $committedByClosure = DB::table('certificate_lot_commitments')->whereIn('received_lot_id', $lotIds)->whereNull('released_at')->whereNotNull('waste_treatment_balance_closure_id')
            ->groupBy('waste_treatment_balance_closure_id')->selectRaw('waste_treatment_balance_closure_id, SUM(quantity_kg) as kg')->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->waste_treatment_balance_closure_id => TreatmentBalance::kg($row->kg)]);

        $origins = array_fill_keys($lotIds, []);

        $inputs = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.received_lot_id', $lotIds)
            ->whereNotNull('e.finalized_at')
            ->where('i.quantity_kg', '>', 0)
            ->orderBy('e.finished_on')->orderBy('e.finalized_at')->orderBy('e.id')
            ->get(['i.received_lot_id', 'i.quantity_kg', 'e.id', 'e.uuid', 'e.code', 'e.started_on', 'e.finished_on', 'e.method_applied']);

        foreach ($inputs as $input) {
            $origins[(int) $input->received_lot_id][] = [
                'execution_id' => (int) $input->id,
                'closure_id' => null,
                'left' => bcsub(TreatmentBalance::kg($input->quantity_kg), $committedByExecution[$input->received_lot_id.':'.$input->id] ?? '0.000', 3),
                'started_on' => (string) $input->started_on,
                'finished_on' => (string) $input->finished_on,
                'method' => $input->method_applied,
                'uuid' => (string) $input->uuid,
                'code' => (string) $input->code,
            ];
        }

        $closures = DB::table('waste_treatment_balance_closures')->whereIn('received_lot_id', $lotIds)->orderBy('created_at')->orderBy('id')->get(['id', 'received_lot_id', 'quantity_kg']);

        foreach ($closures as $closure) {
            $origins[(int) $closure->received_lot_id][] = [
                'execution_id' => null,
                'closure_id' => (int) $closure->id,
                'left' => bcsub(TreatmentBalance::kg($closure->quantity_kg), $committedByClosure[(int) $closure->id] ?? '0.000', 3),
                'started_on' => null, 'finished_on' => null, 'method' => null, 'uuid' => null, 'code' => null,
            ];
        }

        return $origins;
    }

    /**
     * El último tratamiento finalizado de cada lote (fechas y método que
     * aporta un cierre de saldo).
     *
     * @param  list<int>  $lotIds
     * @return array<int, array{execution_id: int, started_on: string, finished_on: string, method: ?string, uuid: string, code: string}>
     */
    private static function lastTreatmentByLot(array $lotIds): array
    {
        if ($lotIds === []) {
            return [];
        }

        return DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.received_lot_id', $lotIds)
            ->whereNotNull('e.finalized_at')
            ->where('i.quantity_kg', '>', 0)
            ->orderBy('e.finished_on')->orderBy('e.finalized_at')->orderBy('e.id')
            ->get(['i.received_lot_id', 'e.id', 'e.uuid', 'e.code', 'e.started_on', 'e.finished_on', 'e.method_applied'])
            ->mapWithKeys(fn (object $row) => [(int) $row->received_lot_id => [
                'execution_id' => (int) $row->id,
                'started_on' => (string) $row->started_on,
                'finished_on' => (string) $row->finished_on,
                'method' => $row->method_applied,
                'uuid' => (string) $row->uuid,
                'code' => (string) $row->code,
            ]])
            ->all();
    }

    /** El menor de varios kg (bcmath). */
    private static function minKg(string ...$values): string
    {
        return array_reduce($values, fn (?string $carry, string $value) => $carry === null || bccomp($value, $carry, 3) === -1 ? $value : $carry);
    }
}
