<?php

namespace App\Services\Quantities;

use App\Models\Certificate;
use App\Models\ReceivedLot;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\User;
use App\Models\WasteQuantityEvent;
use App\Models\WasteTreatmentExecution;
use App\Models\WeightDistribution;
use App\Services\ReceivedLots\GroupCap;
use App\Services\ReceivedLots\SubgestorIntermediation;
use App\Services\WeightDistribution\LargestRemainder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028 (T013; research R5; FR-019 a FR-023; Clarifications 10 a 13, 15 y
 * 18): resumen de cantidades por etapa de cada residuo de solicitud
 * (`waste_service_request_items.*_kg`) y de cada lote recibido
 * (`received_lots.*_kg`), con su historial (`waste_quantity_events`).
 *
 * Un solo servicio con un método por proceso. Cada uno RECALCULA desde las
 * tablas de verdad la etapa que su proceso cambia, para los ítems y lotes
 * involucrados, escribe solo si cambia y registra el evento con su origen.
 * Se llama DENTRO de la transacción del proceso (no en listeners ni en cola):
 * el resumen nunca queda desfasado de lo que lo causó y, si el proceso se
 * revierte, el resumen y el historial también.
 *
 * Reglas (FR-022):
 *   - inicial: el peso estimado del ítem (`estimated_weight`, kg).
 *   - cargada: Σ `transport_schedule_items.actual_weight_kg` activos; al
 *     cerrar el descargue, si sigue vacía, la inicial.
 *   - descargada: por cada descargue cerrado en que aparece el ítem (se
 *     suman): con Subgestor (mismo criterio que la distribución,
 *     {@see SubgestorIntermediation}), lo que bajó ese residuo según la
 *     recepción (`unloaded_weight_kg`, o lo cargado si falta; Clarification
 *     11); sin Subgestor, su parte del peso del grupo proporcional a lo
 *     cargado (`LargestRemainder`, el reparto de la distribución automática;
 *     Clarification 12).
 *   - conciliada (ítem) = descargada (Clarification 15); la acordada se ve en
 *     el agrupado.
 *   - distribuida: Σ líneas de distribuciones confirmadas no anuladas.
 *   - tratada: Por residuo, Σ entradas de tratamientos finalizados de sus
 *     lotes; agrupado, Σ compromisos vigentes del ítem (Clarification 13).
 *   - certificada: Σ fuentes de certificados emitidos vigentes.
 *   - Lote: descargada = lo pesado del grupo (agrupado) o la parte del ítem;
 *     conciliada = el tope del grupo (agrupado) o la del ítem; tratada = Σ
 *     entradas finalizadas; certificada = Σ compromisos vigentes; entregada
 *     a otro gestor = Σ entregas desde el almacenamiento (spec 027).
 * Vacía (NULL) mientras la etapa no ocurra.
 *
 * Bloqueo: el último del proceso, después del orden global de la spec 028
 * (distribuciones → manejos → ejecución o certificado): los lotes y luego los
 * ítems `FOR UPDATE` en orden de id, y se recalcula con la fila bloqueada
 * (dos procesos que tocan el mismo ítem desde grupos distintos no se pisan).
 */
final class WasteQuantityLedger
{
    private const ITEMS = 'waste_service_request_items';

    private const LOTS = 'received_lots';

    /**
     * Inicial al crear la solicitud (FR-021).
     *
     * @param  list<int>  $requestItemIds
     */
    public static function onServiceRequestSaved(array $requestItemIds, ?User $actor = null): void
    {
        self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $requestItemIds, [
            WasteQuantityEvent::STAGE_INITIAL => fn (array $ids) => self::initialValues($ids),
        ], WasteQuantityEvent::SOURCE_SERVICE_REQUEST, [], $actor);
    }

    /**
     * Cargada al marcar "Recogido" o corregir lo recogido (FR-021).
     *
     * @param  list<int>  $requestItemIds
     * @param  array<string, mixed>  $sourceRef
     */
    public static function onCollected(array $requestItemIds, ?User $actor = null, array $sourceRef = []): void
    {
        self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $requestItemIds, [
            WasteQuantityEvent::STAGE_LOADED => fn (array $ids) => self::loadedValues($ids),
        ], WasteQuantityEvent::SOURCE_COLLECTION, $sourceRef, $actor);
    }

    /** Cierre del descargue: cargada (si falta), descargada y conciliada de sus ítems y lotes (FR-021, FR-022). */
    public static function onReceptionClosed(UnloadReception $reception, ?User $actor = null): void
    {
        $ref = ['unload_reception_id' => $reception->id];
        $itemIds = DB::table('unload_reception_group_items as gi')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->where('g.unload_reception_id', $reception->id)
            ->pluck('tsi.waste_service_request_item_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        $lotIds = DB::table('received_lots as l')
            ->join('unload_reception_groups as g', 'g.id', '=', 'l.unload_reception_group_id')
            ->where('g.unload_reception_id', $reception->id)
            ->pluck('l.id')->map(fn ($id) => (int) $id)->all();

        self::refreshLots($lotIds, WasteQuantityEvent::SOURCE_RECEPTION_CLOSE, $actor, $ref);

        self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $itemIds, [
            WasteQuantityEvent::STAGE_LOADED => fn (array $ids, Collection $rows) => self::loadedAtCloseValues($ids, $rows),
            WasteQuantityEvent::STAGE_UNLOADED => fn (array $ids) => self::unloadedValues($ids),
            WasteQuantityEvent::STAGE_CONCILIATED => fn (array $ids) => self::unloadedValues($ids),
        ], WasteQuantityEvent::SOURCE_RECEPTION_CLOSE, $ref, $actor);
    }

    /** Conciliación acordada: la conciliada del agrupado (Clarification 15). */
    public static function onConciliationAgreed(UnloadReceptionGroup $group, ?User $actor = null): void
    {
        $lotIds = DB::table('received_lots')->where('unload_reception_group_id', $group->id)->pluck('id')->map(fn ($id) => (int) $id)->all();

        self::apply(WasteQuantityEvent::SUBJECT_RECEIVED_LOT, $lotIds, [
            WasteQuantityEvent::STAGE_CONCILIATED => fn (array $ids) => self::lotConciliatedValues($ids),
        ], WasteQuantityEvent::SOURCE_CONCILIATION, ['unload_reception_group_id' => $group->id], $actor);
    }

    /** Distribución confirmada o anulada: la distribuida de sus ítems. */
    public static function onDistributionChanged(WeightDistribution $distribution, string $source, ?User $actor = null): void
    {
        $itemIds = DB::table('weight_distribution_lines as wl')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'wl.unload_reception_group_item_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->where('wl.weight_distribution_id', $distribution->id)
            ->pluck('tsi.waste_service_request_item_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $itemIds, [
            WasteQuantityEvent::STAGE_DISTRIBUTED => fn (array $ids) => self::distributedValues($ids),
        ], $source, ['weight_distribution_id' => $distribution->id], $actor);
    }

    /** Tratamiento finalizado: la tratada de sus lotes y, Por residuo, de sus ítems. */
    public static function onTreatmentFinalized(WasteTreatmentExecution $execution, ?User $actor = null): void
    {
        $ref = ['waste_treatment_execution_id' => $execution->id];
        $lotIds = DB::table('waste_treatment_execution_inputs')->where('waste_treatment_execution_id', $execution->id)->pluck('received_lot_id')->map(fn ($id) => (int) $id)->all();

        self::apply(WasteQuantityEvent::SUBJECT_RECEIVED_LOT, $lotIds, [
            WasteQuantityEvent::STAGE_TREATED => fn (array $ids) => self::lotTreatedValues($ids),
        ], WasteQuantityEvent::SOURCE_TREATMENT, $ref, $actor);

        $itemIds = DB::table('received_lots as l')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->whereIn('l.id', $lotIds)
            ->where('l.kind', ReceivedLot::KIND_PER_WASTE)
            ->pluck('tsi.waste_service_request_item_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $itemIds, [
            WasteQuantityEvent::STAGE_TREATED => fn (array $ids) => self::treatedValues($ids),
        ], WasteQuantityEvent::SOURCE_TREATMENT, $ref, $actor);
    }

    /** Emisión o revocación: certificada de ítems y lotes; tratada del ítem en un agrupado (Clarification 13). */
    public static function onCertificateChanged(Certificate $certificate, string $source, ?User $actor = null): void
    {
        $ref = ['certificate_id' => $certificate->id];
        $lotIds = DB::table('certificate_lot_commitments')->where('certificate_id', $certificate->id)->pluck('received_lot_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        self::apply(WasteQuantityEvent::SUBJECT_RECEIVED_LOT, $lotIds, [
            WasteQuantityEvent::STAGE_CERTIFIED => fn (array $ids) => self::lotCertifiedValues($ids),
        ], $source, $ref, $actor);

        $itemIds = DB::table('certificate_item_sources as s')
            ->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->where('i.certificate_id', $certificate->id)
            ->pluck('s.waste_service_request_item_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $itemIds, [
            WasteQuantityEvent::STAGE_TREATED => fn (array $ids) => self::treatedValues($ids),
            WasteQuantityEvent::STAGE_CERTIFIED => fn (array $ids) => self::certifiedValues($ids),
        ], $source, $ref, $actor);
    }

    /**
     * Spec 027 (FR-012, Clarification 16, research R4): la entregada a otro
     * gestor del lote = Σ entregas desde el almacenamiento (DELIVERY), origen
     * STORAGE. No toca la tratada ni el saldo.
     *
     * @param  array<string, mixed>  $sourceRef
     */
    public static function onStorageDelivered(ReceivedLot $lot, ?User $actor = null, array $sourceRef = []): void
    {
        self::apply(WasteQuantityEvent::SUBJECT_RECEIVED_LOT, [$lot->id], [
            WasteQuantityEvent::STAGE_DELIVERED => fn (array $ids) => self::lotDeliveredValues($ids),
        ], WasteQuantityEvent::SOURCE_STORAGE, $sourceRef, $actor);
    }

    /**
     * Descargada y conciliada de lotes recién creados (cierre o cambio de modo).
     *
     * @param  list<int>  $lotIds
     * @param  array<string, mixed>  $sourceRef
     */
    public static function refreshLots(array $lotIds, string $source, ?User $actor = null, array $sourceRef = []): void
    {
        self::apply(WasteQuantityEvent::SUBJECT_RECEIVED_LOT, $lotIds, [
            WasteQuantityEvent::STAGE_UNLOADED => fn (array $ids) => self::lotUnloadedValues($ids),
            WasteQuantityEvent::STAGE_CONCILIATED => fn (array $ids) => self::lotConciliatedValues($ids),
        ], $source, $sourceRef, $actor);
    }

    /**
     * FR-024: corrección a mano de una etapa (la valida `WasteQuantityCorrection`).
     * Devuelve si cambió.
     */
    public static function correct(int $requestItemId, string $stage, string $valueKg, string $reason, User $actor): bool
    {
        // Code-review 2: cambió solo si `apply()` escribió algo (mismo valor → sin evento).
        return self::apply(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, [$requestItemId], [
            $stage => fn (array $ids) => [$ids[0] => self::kg($valueKg)],
        ], WasteQuantityEvent::SOURCE_MANUAL, [], $actor, $reason) > 0;
    }

    /**
     * Lo que hoy tendría cada etapa de los ítems (sin escribir), para el
     * backfill.
     *
     * @param  list<int>  $requestItemIds
     * @return array<string, array<int, ?string>> etapa => (id => kg)
     */
    public static function computeItemStages(array $requestItemIds): array
    {
        $rows = DB::table(self::ITEMS)->whereIn('id', $requestItemIds)->get(['id', 'initial_kg', 'loaded_kg']);
        $initial = self::initialValues($requestItemIds);
        $loaded = self::loadedValues($requestItemIds);
        $unloaded = self::unloadedValues($requestItemIds);

        foreach ($rows as $row) {
            // Cargada = inicial si no hay registro de cargue y el residuo ya se descargó.
            if (! array_key_exists((int) $row->id, $loaded) && array_key_exists((int) $row->id, $unloaded) && isset($initial[(int) $row->id])) {
                $loaded[(int) $row->id] = $initial[(int) $row->id];
            }
        }

        return [
            WasteQuantityEvent::STAGE_INITIAL => $initial,
            WasteQuantityEvent::STAGE_LOADED => $loaded,
            WasteQuantityEvent::STAGE_UNLOADED => $unloaded,
            WasteQuantityEvent::STAGE_CONCILIATED => $unloaded,
            WasteQuantityEvent::STAGE_DISTRIBUTED => self::distributedValues($requestItemIds),
            WasteQuantityEvent::STAGE_TREATED => self::treatedValues($requestItemIds),
            WasteQuantityEvent::STAGE_CERTIFIED => self::certifiedValues($requestItemIds),
        ];
    }

    /**
     * Backfill (T015, FR-018): llena con su valor de hoy, evento BACKFILL,
     * solo las etapas que todavía no tienen historial en cada ítem o lote
     * (nunca pisa un valor de un proceso ni una corrección manual), así que
     * correrlo de nuevo no cambia nada.
     *
     * @param  list<int>  $requestItemIds
     * @param  list<int>  $lotIds
     */
    public static function backfill(array $requestItemIds, array $lotIds): int
    {
        $before = WasteQuantityEvent::query()->count();
        $withoutHistory = function (string $subjectType, array $ids, string $stage, array $values): array {
            $done = WasteQuantityEvent::query()->where('subject_type', $subjectType)->where('stage', $stage)->whereIn('subject_id', $ids)
                ->pluck('subject_id')->map(fn ($id) => (int) $id)->flip();

            return array_filter($values, fn ($value, $id) => ! $done->has($id) && $value !== null, ARRAY_FILTER_USE_BOTH);
        };

        $fill = fn (string $subjectType, array $ids, array $valuesByStage) => self::apply($subjectType, $ids, array_combine(
            array_keys($valuesByStage),
            array_map(fn (string $stage, array $values) => fn (array $locked) => $withoutHistory($subjectType, $locked, $stage, $values), array_keys($valuesByStage), $valuesByStage),
        ), WasteQuantityEvent::SOURCE_BACKFILL, [], null, onlyGiven: true);

        if ($requestItemIds !== []) {
            $fill(WasteQuantityEvent::SUBJECT_REQUEST_ITEM, $requestItemIds, self::computeItemStages($requestItemIds));
        }

        if ($lotIds !== []) {
            $fill(WasteQuantityEvent::SUBJECT_RECEIVED_LOT, $lotIds, [
                WasteQuantityEvent::STAGE_UNLOADED => self::lotUnloadedValues($lotIds),
                WasteQuantityEvent::STAGE_CONCILIATED => self::lotConciliatedValues($lotIds),
                WasteQuantityEvent::STAGE_TREATED => self::lotTreatedValues($lotIds),
                WasteQuantityEvent::STAGE_CERTIFIED => self::lotCertifiedValues($lotIds),
            ]);
        }

        return WasteQuantityEvent::query()->count() - $before;
    }

    /**
     * Bloquea las filas, recalcula cada etapa y escribe solo lo que cambia,
     * con un evento por cambio.
     *
     * @param  list<int>  $ids
     * @param  array<string, callable(list<int>, Collection<int, object>): array<int, ?string>>  $stages
     * @param  array<string, mixed>  $sourceRef
     * @param  bool  $onlyGiven  solo las filas que la etapa devuelve (las demás no se tocan)
     * @return int eventos registrados (cambios escritos)
     */
    private static function apply(string $subjectType, array $ids, array $stages, string $source, array $sourceRef, ?User $actor, ?string $reason = null, bool $onlyGiven = false): int
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));

        if ($ids === []) {
            return 0;
        }

        $table = $subjectType === WasteQuantityEvent::SUBJECT_RECEIVED_LOT ? self::LOTS : self::ITEMS;
        $columns = array_map(fn (string $stage) => WasteQuantityEvent::STAGE_COLUMNS[$stage], array_keys($stages));
        $rows = DB::table($table)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id', ...$columns])->keyBy('id');
        $ids = $rows->keys()->map(fn ($id) => (int) $id)->all();

        if ($ids === []) {
            return 0;
        }

        $now = now();
        $events = [];
        $updates = [];

        foreach ($stages as $stage => $compute) {
            $column = WasteQuantityEvent::STAGE_COLUMNS[$stage];
            $values = $compute($ids, $rows);

            foreach ($ids as $id) {
                // Corrección manual y backfill: solo las filas con valor dado.
                if (! array_key_exists($id, $values) && ($onlyGiven || $source === WasteQuantityEvent::SOURCE_MANUAL)) {
                    continue;
                }

                $old = $rows[$id]->{$column} === null ? null : self::kg($rows[$id]->{$column});
                $new = $values[$id] ?? null;

                if ($old === $new) {
                    continue;
                }

                $updates[$id][$column] = $new;
                $events[] = [
                    'subject_type' => $subjectType,
                    'subject_id' => $id,
                    'stage' => $stage,
                    'old_kg' => $old,
                    'new_kg' => $new,
                    'source' => $source,
                    'source_ref' => $sourceRef === [] ? null : json_encode($sourceRef),
                    'reason' => $reason,
                    'user_id' => $actor?->id,
                    'created_at' => $now,
                ];
            }
        }

        foreach ($updates as $id => $values) {
            DB::table($table)->where('id', $id)->update($values);
        }

        foreach (array_chunk($events, 500) as $chunk) {
            WasteQuantityEvent::query()->insert($chunk);
        }

        return count($events);
    }

    /** @return array<int, string> */
    private static function initialValues(array $ids): array
    {
        return DB::table(self::ITEMS)->whereIn('id', $ids)->whereNotNull('estimated_weight')
            ->pluck('estimated_weight', 'id')->map(fn ($kg) => self::kg($kg))->all();
    }

    /** @return array<int, string> */
    private static function loadedValues(array $ids): array
    {
        return DB::table('transport_schedule_items')
            ->whereIn('waste_service_request_item_id', $ids)
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereNotNull('actual_weight_kg')
            ->groupBy('waste_service_request_item_id')
            ->selectRaw('waste_service_request_item_id as id, SUM(actual_weight_kg) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->kg)])
            ->all();
    }

    /**
     * Al cerrar: la cargada se conserva si ya existe (también una corrección
     * manual); si no, lo recogido o, sin registro de cargue, la inicial.
     *
     * @param  Collection<int, object>  $rows
     * @return array<int, ?string>
     */
    private static function loadedAtCloseValues(array $ids, Collection $rows): array
    {
        $loaded = self::loadedValues($ids);
        $initial = self::initialValues($ids);
        $values = [];

        foreach ($ids as $id) {
            $current = $rows[$id]->loaded_kg ?? null;
            $values[$id] = $current !== null ? self::kg($current) : ($loaded[$id] ?? $initial[$id] ?? null);
        }

        return $values;
    }

    /**
     * Descargada de cada ítem: Σ de su parte en cada grupo de un descargue
     * cerrado.
     *
     * @return array<int, string>
     */
    private static function unloadedValues(array $ids): array
    {
        $values = [];

        foreach (self::sharesByGroupItem(requestItemIds: $ids) as $share) {
            $values[$share['request_item_id']] = bcadd($values[$share['request_item_id']] ?? '0', $share['kg'], 3);
        }

        return $values;
    }

    /**
     * Parte de cada ítem de grupo de recepciones cerradas, por ítem de
     * solicitud o por ítem de grupo.
     *
     * @param  list<int>|null  $requestItemIds
     * @param  list<int>|null  $groupItemIds
     * @return list<array{group_item_id: int, request_item_id: int, kg: string}>
     */
    private static function sharesByGroupItem(?array $requestItemIds = null, ?array $groupItemIds = null): array
    {
        $appearances = DB::table('unload_reception_group_items as gi')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->where('r.status', UnloadReception::STATUS_CLOSED)
            ->when($requestItemIds !== null, fn ($query) => $query->whereIn('tsi.waste_service_request_item_id', $requestItemIds))
            ->when($groupItemIds !== null, fn ($query) => $query->whereIn('gi.id', $groupItemIds))
            ->get(['gi.id', 'gi.unload_reception_group_id', 'gi.loaded_weight_kg', 'gi.unloaded_weight_kg', 'tsi.waste_service_request_item_id', 'g.unload_reception_id', 'g.received_weight_kg']);

        if ($appearances->isEmpty()) {
            return [];
        }

        $receptions = UnloadReception::query()->whereIn('id', $appearances->pluck('unload_reception_id')->unique())->get()->keyBy('id');
        $subgestor = $receptions->map(fn (UnloadReception $reception) => SubgestorIntermediation::applies($reception));
        $groupItems = DB::table('unload_reception_group_items')->whereIn('unload_reception_group_id', $appearances->pluck('unload_reception_group_id')->unique())
            ->orderBy('id')->get(['id', 'unload_reception_group_id', 'loaded_weight_kg'])->groupBy('unload_reception_group_id');

        $splits = [];
        $shares = [];

        foreach ($appearances as $appearance) {
            if ($subgestor[$appearance->unload_reception_id] ?? false) {
                $kg = $appearance->unloaded_weight_kg ?? $appearance->loaded_weight_kg;
            } else {
                $groupId = (int) $appearance->unload_reception_group_id;
                $splits[$groupId] ??= $appearance->received_weight_kg === null ? [] : LargestRemainder::split(
                    self::kg($appearance->received_weight_kg),
                    $groupItems[$groupId]->mapWithKeys(fn (object $item) => [(int) $item->id => $item->loaded_weight_kg === null ? null : (string) $item->loaded_weight_kg])->all(),
                );
                $kg = $splits[$groupId][(int) $appearance->id] ?? null;
            }

            if ($kg !== null) {
                $shares[] = ['group_item_id' => (int) $appearance->id, 'request_item_id' => (int) $appearance->waste_service_request_item_id, 'kg' => self::kg($kg)];
            }
        }

        return $shares;
    }

    /** @return array<int, string> */
    private static function distributedValues(array $ids): array
    {
        return DB::table('weight_distribution_lines as wl')
            ->join('weight_distributions as d', 'd.id', '=', 'wl.weight_distribution_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'wl.unload_reception_group_item_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->whereIn('tsi.waste_service_request_item_id', $ids)
            ->whereNotNull('d.confirmed_at')
            ->whereNull('d.annulled_at')
            ->groupBy('tsi.waste_service_request_item_id')
            ->selectRaw('tsi.waste_service_request_item_id as id, SUM(COALESCE(wl.quantity_kg, 0)) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->kg)])
            ->all();
    }

    /** @return array<int, string> */
    private static function treatedValues(array $ids): array
    {
        $perWaste = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->join('received_lots as l', 'l.id', '=', 'i.received_lot_id')
            ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
            ->join('transport_schedule_items as tsi', 'tsi.id', '=', 'gi.transport_schedule_item_id')
            ->where('l.kind', ReceivedLot::KIND_PER_WASTE)
            ->whereNotNull('e.finalized_at')
            ->whereIn('tsi.waste_service_request_item_id', $ids)
            ->groupBy('tsi.waste_service_request_item_id')
            ->selectRaw('tsi.waste_service_request_item_id as id, SUM(i.quantity_kg) as kg')
            ->get();

        $grouped = DB::table('certificate_lot_commitments as k')
            ->join('received_lots as l', 'l.id', '=', 'k.received_lot_id')
            ->where('l.kind', ReceivedLot::KIND_GROUPED)
            ->whereNull('k.released_at')
            ->whereIn('k.waste_service_request_item_id', $ids)
            ->groupBy('k.waste_service_request_item_id')
            ->selectRaw('k.waste_service_request_item_id as id, SUM(k.quantity_kg) as kg')
            ->get();

        $values = [];

        foreach ($perWaste->concat($grouped) as $row) {
            $values[(int) $row->id] = bcadd($values[(int) $row->id] ?? '0', self::kg($row->kg), 3);
        }

        return $values;
    }

    /** @return array<int, string> */
    private static function certifiedValues(array $ids): array
    {
        return DB::table('certificate_item_sources as s')
            ->join('certificate_items as i', 'i.id', '=', 's.certificate_item_id')
            ->join('certificates as c', 'c.id', '=', 'i.certificate_id')
            ->whereIn('s.waste_service_request_item_id', $ids)
            ->whereNotNull('c.issued_at')
            ->whereNull('c.revoked_at')
            ->groupBy('s.waste_service_request_item_id')
            ->selectRaw('s.waste_service_request_item_id as id, SUM(s.quantity_kg) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->kg)])
            ->all();
    }

    /** @return array<int, string> */
    private static function lotUnloadedValues(array $lotIds): array
    {
        $lots = DB::table('received_lots as l')
            ->join('unload_reception_groups as g', 'g.id', '=', 'l.unload_reception_group_id')
            ->whereIn('l.id', $lotIds)
            ->get(['l.id', 'l.kind', 'l.unload_reception_group_item_id', 'g.received_weight_kg']);
        $shares = collect(self::sharesByGroupItem(groupItemIds: $lots->pluck('unload_reception_group_item_id')->filter()->map(fn ($id) => (int) $id)->values()->all()))
            ->keyBy('group_item_id');
        $values = [];

        foreach ($lots as $lot) {
            $kg = $lot->kind === ReceivedLot::KIND_GROUPED ? $lot->received_weight_kg : ($shares[(int) $lot->unload_reception_group_item_id]['kg'] ?? null);

            if ($kg !== null) {
                $values[(int) $lot->id] = self::kg($kg);
            }
        }

        return $values;
    }

    /** @return array<int, string> */
    private static function lotConciliatedValues(array $lotIds): array
    {
        $values = self::lotUnloadedValues($lotIds);
        $grouped = DB::table('received_lots')->whereIn('id', $lotIds)->where('kind', ReceivedLot::KIND_GROUPED)->get(['id', 'unload_reception_group_id']);
        $caps = GroupCap::forGroups($grouped->pluck('unload_reception_group_id')->map(fn ($id) => (int) $id)->all());

        foreach ($grouped as $lot) {
            $values[(int) $lot->id] = $caps[(int) $lot->unload_reception_group_id];
        }

        return $values;
    }

    /** @return array<int, string> */
    private static function lotTreatedValues(array $lotIds): array
    {
        return DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->whereIn('i.received_lot_id', $lotIds)
            ->whereNotNull('e.finalized_at')
            ->groupBy('i.received_lot_id')
            ->selectRaw('i.received_lot_id as id, SUM(i.quantity_kg) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->kg)])
            ->all();
    }

    /** @return array<int, string> */
    private static function lotDeliveredValues(array $lotIds): array
    {
        return DB::table('storage_movements')
            ->whereIn('received_lot_id', $lotIds)
            ->where('type', 'DELIVERY')
            ->groupBy('received_lot_id')
            ->selectRaw('received_lot_id as id, SUM(quantity_kg) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->kg)])
            ->all();
    }

    /** @return array<int, string> */
    private static function lotCertifiedValues(array $lotIds): array
    {
        return DB::table('certificate_lot_commitments')
            ->whereIn('received_lot_id', $lotIds)
            ->whereNull('released_at')
            ->groupBy('received_lot_id')
            ->selectRaw('received_lot_id as id, SUM(quantity_kg) as kg')
            ->get()
            ->mapWithKeys(fn (object $row) => [(int) $row->id => self::kg($row->kg)])
            ->all();
    }

    private static function kg(mixed $value): string
    {
        return bcadd((string) $value, '0', 3);
    }
}
