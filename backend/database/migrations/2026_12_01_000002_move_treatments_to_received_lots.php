<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Spec 028 (T003; data-model "Migración de datos" y "Triggers que cambian";
 * research R1, R3 y R4; FR-004, FR-005, FR-014, FR-018).
 *
 * Datos (deterministas, en orden de id; la migración FALLA con un mensaje
 * claro si algo no mapea):
 *   1. Cada grupo de una recepción PLATFORM cerrada recibe su manejo
 *      PER_WASTE (FR-018), con el modo que se habría sugerido (GROUPED si
 *      intermedió un Subgestor, R1) y un lote PER_WASTE por ítem del grupo.
 *   2. Entradas y cierres de saldo de la spec 025 pasan de la línea de
 *      distribución al lote de su `line.unload_reception_group_item_id`.
 *   3. Cada certificado emitido vigente registra como comprometidos los kilos
 *      que ya certificó (FR-018), tomados de los tratamientos finalizados de
 *      cada lote en orden `finished_on, finalized_at, id` y después de los
 *      cierres (`created_at, id`), como la emisión (R4, FR-009). Lo que no
 *      cubren lo tratado y lo cerrado (certificados emitidos antes de
 *      Tratamientos, p. ej. CER-2026-000003) queda como compromiso de origen
 *      heredado (`is_legacy`, Clarification 19): el certificado no cambia, las
 *      cuentas del lote cuadran y su disponible no queda negativo.
 *   4. El resumen de cantidades lo llena `quantities:backfill` (seeder
 *      `WasteQuantityBackfillSeeder`, R5), no esta migración.
 *
 * Triggers (solo los de tratamientos; los de las specs 015, 020 y 021 no se
 * tocan):
 *   - `waste_treatment_line_overflow()` → `received_lot_group_overflow()`:
 *     lo tratado (finalizado) de los lotes de un grupo no supera su tope
 *     (`unload_reception_group_cap()`: lo pesado, o lo acordado si la
 *     conciliación está acordada; R2, FR-005). Clarification 20: el cierre de
 *     saldo no cuenta contra el tope; se limita al saldo del lote
 *     (`received_lot_closable()`: agrupado, tope − tratado − cerrado; Por
 *     residuo, distribuido − tratado − cerrado).
 *   - `waste_treatment_line_is_confirmed()` y el trigger
 *     `waste_treatment_execution_inputs_confirmed_line` se eliminan (ya no se
 *     exige la distribución, FR-004); `waste_treatment_line_of_gestor()` se
 *     reemplaza por `received_lot_of_gestor()` (recepción PLATFORM cerrada
 *     del gestor) en `waste_treatment_execution_inputs_lot_guard`, que
 *     además exige el mismo tratamiento del catálogo.
 *   - `waste_treatment_balance_closures_guard` por lote (varios cierres por
 *     lote, Clarification 16; exige un tratamiento finalizado del lote con
 *     cantidad > 0).
 *   - `weight_distributions_with_treatments` se elimina (FR-014).
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->createLots();

        Schema::table('waste_treatment_execution_inputs', function (Blueprint $table) {
            $table->foreignId('received_lot_id')->nullable()->constrained('received_lots')->restrictOnDelete();
        });
        Schema::table('waste_treatment_balance_closures', function (Blueprint $table) {
            $table->foreignId('received_lot_id')->nullable()->constrained('received_lots')->restrictOnDelete();
        });

        // Los triggers viejos leen `weight_distribution_line_id`: se quitan
        // antes de remapear y de borrar la columna.
        DB::unprepared(self::DROP_LINE_TRIGGERS);

        // El remapeo no cambia lo tratado: el congelado de las entradas de un
        // tratamiento finalizado (spec 025) se suspende solo durante el UPDATE.
        DB::statement('ALTER TABLE waste_treatment_execution_inputs DISABLE TRIGGER waste_treatment_execution_inputs_frozen');

        foreach (['waste_treatment_execution_inputs', 'waste_treatment_balance_closures'] as $table) {
            DB::statement("UPDATE {$table} t SET received_lot_id = lot.id
                FROM weight_distribution_lines l
                JOIN received_lots lot ON lot.unload_reception_group_item_id = l.unload_reception_group_item_id AND lot.kind = 'PER_WASTE'
                WHERE l.id = t.weight_distribution_line_id");

            $unmapped = DB::table($table)->whereNull('received_lot_id')->orderBy('id')->pluck('id')->all();

            if ($unmapped !== []) {
                throw new RuntimeException("Spec 028 (T003): {$table} tiene filas cuya línea de distribución no corresponde a ningún lote de una recepción PLATFORM cerrada (ids: ".implode(', ', $unmapped).'). Revise esos datos antes de migrar.');
            }
        }

        DB::statement('ALTER TABLE waste_treatment_execution_inputs ENABLE TRIGGER waste_treatment_execution_inputs_frozen');

        Schema::table('waste_treatment_execution_inputs', function (Blueprint $table) {
            $table->dropUnique('wte_inputs_execution_line_unique');
            $table->dropForeign(['weight_distribution_line_id']);
            $table->dropIndex(['weight_distribution_line_id']);
            $table->dropColumn('weight_distribution_line_id');
        });
        DB::statement('ALTER TABLE waste_treatment_execution_inputs ALTER COLUMN received_lot_id SET NOT NULL');
        Schema::table('waste_treatment_execution_inputs', function (Blueprint $table) {
            $table->unique(['waste_treatment_execution_id', 'received_lot_id'], 'wte_inputs_execution_lot_unique');
            $table->index('received_lot_id');
        });

        Schema::table('waste_treatment_balance_closures', function (Blueprint $table) {
            $table->dropForeign(['weight_distribution_line_id']);
            $table->dropUnique(['weight_distribution_line_id']);
            $table->dropColumn('weight_distribution_line_id');
        });
        DB::statement('ALTER TABLE waste_treatment_balance_closures ALTER COLUMN received_lot_id SET NOT NULL');
        Schema::table('waste_treatment_balance_closures', function (Blueprint $table) {
            $table->index('received_lot_id');
        });

        DB::unprepared(self::LOT_TRIGGERS);

        $this->commitIssuedCertificates();
    }

    /**
     * Vuelve a la forma de la spec 025 solo si los datos lo permiten: cada
     * entrada y cierre en un lote PER_WASTE con una línea en una distribución
     * confirmada no anulada. Si no (lotes agrupados, tratamientos sin
     * distribución), falla con un mensaje claro.
     */
    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 028: este rollback no se corre en producción (perdería lotes, compromisos y el historial de cantidades).');
        }

        DB::unprepared(self::DROP_LOT_TRIGGERS);

        Schema::table('waste_treatment_execution_inputs', function (Blueprint $table) {
            $table->foreignId('weight_distribution_line_id')->nullable()->constrained('weight_distribution_lines')->restrictOnDelete();
        });
        Schema::table('waste_treatment_balance_closures', function (Blueprint $table) {
            $table->foreignId('weight_distribution_line_id')->nullable()->constrained('weight_distribution_lines')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE waste_treatment_execution_inputs DISABLE TRIGGER waste_treatment_execution_inputs_frozen');

        foreach (['waste_treatment_execution_inputs', 'waste_treatment_balance_closures'] as $table) {
            DB::statement("UPDATE {$table} t SET weight_distribution_line_id = l.id
                FROM received_lots lot
                JOIN weight_distribution_lines l ON l.unload_reception_group_item_id = lot.unload_reception_group_item_id
                JOIN weight_distributions d ON d.id = l.weight_distribution_id AND d.confirmed_at IS NOT NULL AND d.annulled_at IS NULL
                WHERE lot.id = t.received_lot_id AND lot.kind = 'PER_WASTE'");

            if (DB::table($table)->whereNull('weight_distribution_line_id')->exists()) {
                throw new RuntimeException("Spec 028 (T003, rollback): {$table} tiene filas sin una línea confirmada (lotes agrupados o tratados sin distribución); no se puede volver a la spec 025.");
            }
        }

        DB::statement('ALTER TABLE waste_treatment_execution_inputs ENABLE TRIGGER waste_treatment_execution_inputs_frozen');

        DB::statement('ALTER TABLE certificate_lot_commitments DISABLE TRIGGER certificate_lot_commitments_guard');
        DB::table('certificate_lot_commitments')->delete();
        DB::statement('ALTER TABLE certificate_lot_commitments ENABLE TRIGGER certificate_lot_commitments_guard');

        Schema::table('waste_treatment_execution_inputs', function (Blueprint $table) {
            $table->dropUnique('wte_inputs_execution_lot_unique');
            $table->dropForeign(['received_lot_id']);
            $table->dropIndex(['received_lot_id']);
            $table->dropColumn('received_lot_id');
            $table->unique(['waste_treatment_execution_id', 'weight_distribution_line_id'], 'wte_inputs_execution_line_unique');
            $table->index('weight_distribution_line_id');
        });
        DB::statement('ALTER TABLE waste_treatment_execution_inputs ALTER COLUMN weight_distribution_line_id SET NOT NULL');

        Schema::table('waste_treatment_balance_closures', function (Blueprint $table) {
            $table->dropForeign(['received_lot_id']);
            $table->dropIndex(['received_lot_id']);
            $table->dropColumn('received_lot_id');
            $table->unique('weight_distribution_line_id');
        });
        DB::statement('ALTER TABLE waste_treatment_balance_closures ALTER COLUMN weight_distribution_line_id SET NOT NULL');

        DB::statement('ALTER TABLE received_lots DISABLE TRIGGER USER');
        DB::table('received_lots')->delete();
        DB::statement('ALTER TABLE received_lots ENABLE TRIGGER USER');
        DB::statement('ALTER TABLE reception_group_handlings DISABLE TRIGGER USER');
        DB::table('reception_group_handlings')->delete();
        DB::statement('ALTER TABLE reception_group_handlings ENABLE TRIGGER USER');

        DB::unprepared(self::RESTORE_LINE_TRIGGERS);
    }

    /** Paso 1: manejo PER_WASTE y un lote por ítem de cada grupo cerrado de plataforma. */
    private function createLots(): void
    {
        $now = now();
        $groups = DB::table('unload_reception_groups as g')
            ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
            ->where('r.mode', 'PLATFORM')
            ->where('r.status', 'CLOSED')
            ->orderBy('g.id')
            ->get(['g.id', 'g.gestor_organization_id', 'g.treatment_id', 'r.id as reception_id', 'r.receiving_branch_id',
                DB::raw("CASE WHEN r.tenant_organization_id <> r.receiving_organization_id
                    AND EXISTS (
                        SELECT 1 FROM organization_business_roles obr
                        JOIN business_roles br ON br.id = obr.business_role_id
                        WHERE obr.organization_id = r.tenant_organization_id AND obr.is_active AND br.is_active AND br.code = 'SUBGESTOR'
                    )
                    AND EXISTS (
                        SELECT 1 FROM unload_reception_groups g2
                        JOIN unload_reception_group_items gi2 ON gi2.unload_reception_group_id = g2.id
                        JOIN transport_schedule_items tsi ON tsi.id = gi2.transport_schedule_item_id
                        JOIN waste_service_request_items wsri ON wsri.id = tsi.waste_service_request_item_id
                        JOIN waste_service_requests wsr ON wsr.id = wsri.service_request_id
                        WHERE g2.unload_reception_id = r.id AND wsr.organization_id <> r.tenant_organization_id
                    ) THEN 'GROUPED' ELSE 'PER_WASTE' END as suggested_mode")]);

        foreach ($groups as $group) {
            $handlingId = DB::table('reception_group_handlings')->insertGetId([
                'unload_reception_group_id' => $group->id,
                'gestor_organization_id' => $group->gestor_organization_id,
                'mode' => 'PER_WASTE',
                'grouped_name' => null,
                'suggested_mode' => $group->suggested_mode,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $rows = DB::table('unload_reception_group_items')->where('unload_reception_group_id', $group->id)->orderBy('id')->pluck('id')
                ->map(fn ($itemId) => [
                    'uuid' => (string) Str::uuid(),
                    'reception_group_handling_id' => $handlingId,
                    'unload_reception_group_id' => $group->id,
                    'unload_reception_group_item_id' => $itemId,
                    'kind' => 'PER_WASTE',
                    'gestor_organization_id' => $group->gestor_organization_id,
                    'receiving_branch_id' => $group->receiving_branch_id,
                    'treatment_id' => $group->treatment_id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();

            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('received_lots')->insert($chunk);
            }
        }
    }

    /**
     * Paso 3 (FR-018, R4): compromisos de los certificados emitidos vigentes,
     * con la asignación cronológica de la emisión. Se insertan con el trigger
     * desactivado (exige un borrador: el compromiso nace dentro de la
     * emisión), pero con las mismas cuentas: nunca más que lo del origen.
     */
    private function commitIssuedCertificates(): void
    {
        $sources = DB::table('certificates as c')
            ->join('certificate_items as i', 'i.certificate_id', '=', 'c.id')
            ->join('certificate_item_sources as s', 's.certificate_item_id', '=', 'i.id')
            ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
            ->leftJoin('received_lots as lot', fn ($join) => $join->on('lot.unload_reception_group_item_id', '=', 'l.unload_reception_group_item_id')->where('lot.kind', 'PER_WASTE'))
            ->whereNotNull('c.issued_at')
            ->whereNull('c.revoked_at')
            ->where('s.quantity_kg', '>', 0)
            ->orderBy('c.id')->orderBy('i.id')->orderBy('s.weight_distribution_line_id')
            ->get(['c.id as certificate_id', 'c.certificate_code', 'i.id as item_id', 's.waste_service_request_item_id', 's.quantity_kg', 'lot.id as lot_id']);

        $unmapped = $sources->whereNull('lot_id')->pluck('certificate_code')->unique()->values()->all();

        if ($unmapped !== []) {
            throw new RuntimeException('Spec 028 (T003): certificados emitidos vigentes con residuos que no corresponden a ningún lote de una recepción PLATFORM cerrada: '.implode(', ', $unmapped).'.');
        }

        /** @var array<int, list<array{execution: ?int, closure: ?int, left: string}>> $originsByLot */
        $originsByLot = [];
        $rows = [];

        foreach ($sources as $source) {
            $lotId = (int) $source->lot_id;
            $originsByLot[$lotId] ??= $this->originsOf($lotId);
            $needed = bcadd((string) $source->quantity_kg, '0', 3);

            foreach ($originsByLot[$lotId] as $index => $origin) {
                if (bccomp($needed, '0', 3) !== 1) {
                    break;
                }

                if (bccomp($origin['left'], '0', 3) !== 1) {
                    continue;
                }

                $take = bccomp($origin['left'], $needed, 3) === -1 ? $origin['left'] : $needed;
                $originsByLot[$lotId][$index]['left'] = bcsub($origin['left'], $take, 3);
                $needed = bcsub($needed, $take, 3);

                $rows[] = [
                    'certificate_id' => $source->certificate_id,
                    'certificate_item_id' => $source->item_id,
                    'waste_service_request_item_id' => $source->waste_service_request_item_id,
                    'received_lot_id' => $lotId,
                    'waste_treatment_execution_id' => $origin['execution'],
                    'waste_treatment_balance_closure_id' => $origin['closure'],
                    'quantity_kg' => $take,
                    'is_legacy' => false,
                    'created_at' => now(),
                ];
            }

            // Clarification 19: lo que no cubren lo tratado y lo cerrado queda con origen heredado.
            if (bccomp($needed, '0', 3) === 1) {
                $rows[] = [
                    'certificate_id' => $source->certificate_id,
                    'certificate_item_id' => $source->item_id,
                    'waste_service_request_item_id' => $source->waste_service_request_item_id,
                    'received_lot_id' => $lotId,
                    'waste_treatment_execution_id' => null,
                    'waste_treatment_balance_closure_id' => null,
                    'quantity_kg' => $needed,
                    'is_legacy' => true,
                    'created_at' => now(),
                ];
            }
        }

        DB::statement('ALTER TABLE certificate_lot_commitments DISABLE TRIGGER certificate_lot_commitments_guard');

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('certificate_lot_commitments')->insert($chunk);
        }

        DB::statement('ALTER TABLE certificate_lot_commitments ENABLE TRIGGER certificate_lot_commitments_guard');
    }

    /**
     * Orígenes del lote en el orden de la asignación (R4): entradas de
     * tratamientos finalizados y después los cierres.
     *
     * @return list<array{execution: ?int, closure: ?int, left: string}>
     */
    private function originsOf(int $lotId): array
    {
        $inputs = DB::table('waste_treatment_execution_inputs as i')
            ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
            ->where('i.received_lot_id', $lotId)
            ->whereNotNull('e.finalized_at')
            ->where('i.quantity_kg', '>', 0)
            ->orderBy('e.finished_on')->orderBy('e.finalized_at')->orderBy('e.id')
            ->get(['e.id', 'i.quantity_kg'])
            ->map(fn ($row) => ['execution' => (int) $row->id, 'closure' => null, 'left' => bcadd((string) $row->quantity_kg, '0', 3)]);

        $closures = DB::table('waste_treatment_balance_closures')
            ->where('received_lot_id', $lotId)
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'quantity_kg'])
            ->map(fn ($row) => ['execution' => null, 'closure' => (int) $row->id, 'left' => bcadd((string) $row->quantity_kg, '0', 3)]);

        return $inputs->concat($closures)->values()->all();
    }

    private const DROP_LINE_TRIGGERS = <<<'SQL'
        DROP TRIGGER IF EXISTS weight_distributions_with_treatments ON weight_distributions;
        DROP FUNCTION IF EXISTS weight_distributions_with_treatments();
        DROP TRIGGER IF EXISTS waste_treatment_execution_inputs_confirmed_line ON waste_treatment_execution_inputs;
        DROP FUNCTION IF EXISTS waste_treatment_execution_inputs_confirmed_line();
        DROP TRIGGER IF EXISTS waste_treatment_balance_closures_guard ON waste_treatment_balance_closures;
        DROP FUNCTION IF EXISTS waste_treatment_balance_closures_guard();
        DROP TRIGGER IF EXISTS waste_treatment_executions_guard ON waste_treatment_executions;
        DROP FUNCTION IF EXISTS waste_treatment_executions_guard();
        DROP FUNCTION IF EXISTS waste_treatment_line_overflow(bigint, numeric, bigint);
        DROP FUNCTION IF EXISTS waste_treatment_line_is_confirmed(bigint);
        DROP FUNCTION IF EXISTS waste_treatment_line_of_gestor(bigint, bigint);
    SQL;

    private const DROP_LOT_TRIGGERS = <<<'SQL'
        DROP TRIGGER IF EXISTS waste_treatment_execution_inputs_lot_guard ON waste_treatment_execution_inputs;
        DROP FUNCTION IF EXISTS waste_treatment_execution_inputs_lot_guard();
        DROP TRIGGER IF EXISTS waste_treatment_balance_closures_guard ON waste_treatment_balance_closures;
        DROP FUNCTION IF EXISTS waste_treatment_balance_closures_guard();
        DROP TRIGGER IF EXISTS waste_treatment_executions_guard ON waste_treatment_executions;
        DROP FUNCTION IF EXISTS waste_treatment_executions_guard();
        DROP FUNCTION IF EXISTS received_lot_closable(bigint);
        DROP FUNCTION IF EXISTS received_lot_group_overflow(bigint, numeric, bigint);
        DROP FUNCTION IF EXISTS received_lot_of_gestor(bigint, bigint);
        DROP FUNCTION IF EXISTS unload_reception_group_cap(bigint);
    SQL;

    private const LOT_TRIGGERS = <<<'SQL'
        CREATE OR REPLACE FUNCTION unload_reception_group_cap(p_group_id bigint) RETURNS numeric AS $$
            SELECT COALESCE(CASE WHEN g.requires_conciliation THEN COALESCE((
                SELECT c.agreed_quantity_kg FROM conciliations c
                WHERE c.unload_reception_group_id = g.id AND c.agreed_at IS NOT NULL
            ), g.received_weight_kg) ELSE g.received_weight_kg END, 0)
            FROM unload_reception_groups g WHERE g.id = p_group_id;
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION received_lot_group_overflow(p_group_id bigint, p_extra numeric, p_exclude_execution bigint) RETURNS boolean AS $$
            SELECT COALESCE((
                SELECT SUM(i.quantity_kg)
                FROM waste_treatment_execution_inputs i
                JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                JOIN received_lots l ON l.id = i.received_lot_id
                WHERE l.unload_reception_group_id = p_group_id
                  AND e.finalized_at IS NOT NULL
                  AND e.id IS DISTINCT FROM p_exclude_execution
            ), 0)
            + p_extra
            > COALESCE(unload_reception_group_cap(p_group_id), 0);
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION received_lot_closable(p_lot_id bigint) RETURNS numeric AS $$
            SELECT CASE WHEN l.kind = 'GROUPED' THEN unload_reception_group_cap(l.unload_reception_group_id)
                ELSE (
                    SELECT SUM(COALESCE(wl.quantity_kg, 0)) FROM weight_distribution_lines wl
                    JOIN weight_distributions d ON d.id = wl.weight_distribution_id
                    WHERE wl.unload_reception_group_item_id = l.unload_reception_group_item_id
                      AND d.confirmed_at IS NOT NULL
                      AND (to_jsonb(d) ->> 'annulled_at') IS NULL
                ) END
                - COALESCE((
                    SELECT SUM(i.quantity_kg) FROM waste_treatment_execution_inputs i
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE i.received_lot_id = l.id AND e.finalized_at IS NOT NULL
                ), 0)
                - COALESCE((SELECT SUM(c.quantity_kg) FROM waste_treatment_balance_closures c WHERE c.received_lot_id = l.id), 0)
            FROM received_lots l WHERE l.id = p_lot_id;
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION received_lot_of_gestor(p_lot_id bigint, p_organization_id bigint) RETURNS boolean AS $$
            SELECT EXISTS (
                SELECT 1 FROM received_lots l
                JOIN unload_reception_groups g ON g.id = l.unload_reception_group_id
                JOIN unload_receptions r ON r.id = g.unload_reception_id
                WHERE l.id = p_lot_id
                  AND r.mode = 'PLATFORM'
                  AND r.status = 'CLOSED'
                  AND g.gestor_organization_id = p_organization_id
                  AND l.gestor_organization_id = p_organization_id
            );
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION waste_treatment_executions_guard() RETURNS trigger AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'waste_treatment_executions: no se borra un tratamiento; se anula con motivo (spec 025, FR-008)';
            END IF;

            IF OLD.finalized_at IS NOT NULL OR OLD.cancelled_at IS NOT NULL THEN
                RAISE EXCEPTION 'waste_treatment_executions: el tratamiento finalizado o anulado no cambia (spec 025, FR-008, RN-TRT-026)';
            END IF;

            IF NEW.finalized_at IS NOT NULL AND EXISTS (
                SELECT 1 FROM (
                    SELECT l.unload_reception_group_id AS group_id, SUM(i.quantity_kg) AS quantity_kg
                    FROM waste_treatment_execution_inputs i
                    JOIN received_lots l ON l.id = i.received_lot_id
                    WHERE i.waste_treatment_execution_id = NEW.id
                    GROUP BY l.unload_reception_group_id
                ) x
                WHERE received_lot_group_overflow(x.group_id, x.quantity_kg, NEW.id)
            ) THEN
                RAISE EXCEPTION 'waste_treatment_executions: lo tratado supera el tope del grupo recibido (spec 028, FR-005, SC-002)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_treatment_executions_guard
            BEFORE UPDATE OR DELETE ON waste_treatment_executions
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_executions_guard();

        CREATE OR REPLACE FUNCTION waste_treatment_execution_inputs_lot_guard() RETURNS trigger AS $$
        BEGIN
            IF NOT EXISTS (
                SELECT 1 FROM waste_treatment_executions e
                JOIN received_lots l ON l.id = NEW.received_lot_id
                WHERE e.id = NEW.waste_treatment_execution_id
                  AND l.treatment_id = e.treatment_id
                  AND received_lot_of_gestor(l.id, e.organization_id)
            ) THEN
                RAISE EXCEPTION 'waste_treatment_execution_inputs: el lote debe ser de una recepción PLATFORM cerrada del mismo gestor y del mismo tratamiento (spec 028, FR-004, M3)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_treatment_execution_inputs_lot_guard
            BEFORE INSERT OR UPDATE OF received_lot_id, waste_treatment_execution_id ON waste_treatment_execution_inputs
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_execution_inputs_lot_guard();

        CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_guard() RETURNS trigger AS $$
        BEGIN
            IF TG_OP <> 'INSERT' THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre de saldo es de solo inserción (spec 025, FR-010)';
            END IF;

            IF NOT received_lot_of_gestor(NEW.received_lot_id, NEW.organization_id) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: el lote debe ser de una recepción PLATFORM cerrada del mismo gestor que cierra (spec 028, M3)';
            END IF;

            IF NOT EXISTS (
                SELECT 1 FROM waste_treatment_execution_inputs i
                JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                WHERE i.received_lot_id = NEW.received_lot_id
                  AND e.finalized_at IS NOT NULL
                  AND e.organization_id = NEW.organization_id
                  AND i.quantity_kg > 0
            ) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: el residuo debe tener al menos un tratamiento finalizado antes de cerrar el saldo (spec 025, FR-010)';
            END IF;

            -- Clarification 20: el cierre no cuenta contra el tope del grupo; se limita al saldo del lote.
            IF NEW.quantity_kg > COALESCE(received_lot_closable(NEW.received_lot_id), 0) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: lo cerrado supera el saldo del residuo (spec 028, FR-010, Clarification 20)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_treatment_balance_closures_guard
            BEFORE INSERT OR UPDATE OR DELETE ON waste_treatment_balance_closures
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_balance_closures_guard();
    SQL;

    /** Rollback: las funciones y triggers de la spec 025 (`2026_11_29_000004` a `000006`; el guard de cierres, en su versión de la 000006). */
    private const RESTORE_LINE_TRIGGERS = <<<'SQL'
        CREATE OR REPLACE FUNCTION waste_treatment_line_overflow(p_line_id bigint, p_extra numeric, p_exclude_execution bigint) RETURNS boolean AS $$
            SELECT COALESCE((
                SELECT SUM(i.quantity_kg)
                FROM waste_treatment_execution_inputs i
                JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                WHERE i.weight_distribution_line_id = p_line_id
                  AND e.finalized_at IS NOT NULL
                  AND e.id IS DISTINCT FROM p_exclude_execution
            ), 0)
            + COALESCE((SELECT c.quantity_kg FROM waste_treatment_balance_closures c WHERE c.weight_distribution_line_id = p_line_id), 0)
            + p_extra
            > COALESCE((SELECT l.quantity_kg FROM weight_distribution_lines l WHERE l.id = p_line_id), 0);
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION waste_treatment_executions_guard() RETURNS trigger AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'waste_treatment_executions: no se borra un tratamiento; se anula con motivo (spec 025, FR-008)';
            END IF;

            IF OLD.finalized_at IS NOT NULL OR OLD.cancelled_at IS NOT NULL THEN
                RAISE EXCEPTION 'waste_treatment_executions: el tratamiento finalizado o anulado no cambia (spec 025, FR-008, RN-TRT-026)';
            END IF;

            IF NEW.finalized_at IS NOT NULL AND EXISTS (
                SELECT 1 FROM waste_treatment_execution_inputs i
                WHERE i.waste_treatment_execution_id = NEW.id
                  AND waste_treatment_line_overflow(i.weight_distribution_line_id, i.quantity_kg, NEW.id)
            ) THEN
                RAISE EXCEPTION 'waste_treatment_executions: lo tratado supera lo distribuido de un residuo (spec 025, FR-005, RN-067)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_treatment_executions_guard
            BEFORE UPDATE OR DELETE ON waste_treatment_executions
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_executions_guard();

        CREATE OR REPLACE FUNCTION waste_treatment_line_is_confirmed(p_line_id bigint) RETURNS boolean AS $$
            SELECT EXISTS (
                SELECT 1 FROM weight_distribution_lines l
                JOIN weight_distributions d ON d.id = l.weight_distribution_id
                WHERE l.id = p_line_id
                  AND d.confirmed_at IS NOT NULL
                  AND (to_jsonb(d) ->> 'annulled_at') IS NULL
            );
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION waste_treatment_line_of_gestor(p_line_id bigint, p_organization_id bigint) RETURNS boolean AS $$
            SELECT EXISTS (
                SELECT 1 FROM weight_distribution_lines l
                JOIN weight_distributions d ON d.id = l.weight_distribution_id
                JOIN unload_reception_group_items gi ON gi.id = l.unload_reception_group_item_id
                JOIN unload_reception_groups g ON g.id = gi.unload_reception_group_id
                JOIN unload_receptions r ON r.id = g.unload_reception_id
                WHERE l.id = p_line_id
                  AND d.confirmed_at IS NOT NULL
                  AND (to_jsonb(d) ->> 'annulled_at') IS NULL
                  AND r.mode = 'PLATFORM'
                  AND g.gestor_organization_id = p_organization_id
            );
        $$ LANGUAGE sql STABLE;

        CREATE OR REPLACE FUNCTION waste_treatment_execution_inputs_confirmed_line() RETURNS trigger AS $$
        BEGIN
            IF NOT waste_treatment_line_is_confirmed(NEW.weight_distribution_line_id) THEN
                RAISE EXCEPTION 'waste_treatment_execution_inputs: la entrada exige una línea de una distribución confirmada no anulada (spec 025, R1)';
            END IF;

            IF NOT waste_treatment_line_of_gestor(
                NEW.weight_distribution_line_id,
                (SELECT e.organization_id FROM waste_treatment_executions e WHERE e.id = NEW.waste_treatment_execution_id)
            ) THEN
                RAISE EXCEPTION 'waste_treatment_execution_inputs: la línea debe ser del mismo gestor que el tratamiento (spec 025, M3)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_treatment_execution_inputs_confirmed_line
            BEFORE INSERT OR UPDATE OF weight_distribution_line_id, waste_treatment_execution_id ON waste_treatment_execution_inputs
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_execution_inputs_confirmed_line();

        CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_guard() RETURNS trigger AS $$
        BEGIN
            IF TG_OP <> 'INSERT' THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: el cierre de saldo es de solo inserción (spec 025, FR-010)';
            END IF;

            IF NOT waste_treatment_line_of_gestor(NEW.weight_distribution_line_id, NEW.organization_id) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: la línea debe ser de una recepción PLATFORM del mismo gestor que cierra (spec 025, M3)';
            END IF;

            IF NOT EXISTS (
                SELECT 1 FROM waste_treatment_execution_inputs i
                JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                WHERE i.weight_distribution_line_id = NEW.weight_distribution_line_id
                  AND e.finalized_at IS NOT NULL
                  AND e.organization_id = NEW.organization_id
                  AND i.quantity_kg > 0
            ) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: el residuo debe tener al menos un tratamiento finalizado antes de cerrar el saldo (spec 025, FR-010)';
            END IF;

            IF waste_treatment_line_overflow(NEW.weight_distribution_line_id, NEW.quantity_kg, NULL) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: lo cerrado supera lo distribuido del residuo (spec 025, FR-005, FR-010)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_treatment_balance_closures_guard
            BEFORE INSERT OR UPDATE OR DELETE ON waste_treatment_balance_closures
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_balance_closures_guard();

        CREATE OR REPLACE FUNCTION weight_distributions_with_treatments() RETURNS trigger AS $$
        BEGIN
            IF (to_jsonb(OLD) ->> 'annulled_at') IS NULL AND (to_jsonb(NEW) ->> 'annulled_at') IS NOT NULL AND (
                EXISTS (
                    SELECT 1
                    FROM weight_distribution_lines l
                    JOIN waste_treatment_execution_inputs i ON i.weight_distribution_line_id = l.id
                    JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                    WHERE l.weight_distribution_id = NEW.id AND e.cancelled_at IS NULL
                ) OR EXISTS (
                    SELECT 1
                    FROM weight_distribution_lines l
                    JOIN waste_treatment_balance_closures c ON c.weight_distribution_line_id = l.id
                    WHERE l.weight_distribution_id = NEW.id
                )
            ) THEN
                RAISE EXCEPTION 'weight_distributions: la distribución tiene tratamientos registrados; no se puede anular (spec 025, FR-013)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER weight_distributions_with_treatments
            BEFORE UPDATE ON weight_distributions
            FOR EACH ROW EXECUTE FUNCTION weight_distributions_with_treatments();
    SQL;
};
