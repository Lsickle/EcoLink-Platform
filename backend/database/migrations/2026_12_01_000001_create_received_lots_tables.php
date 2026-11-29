<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 028 (T002; data-model "Tablas nuevas" y "Columnas nuevas"; research
 * R1, R4 y R5; FR-001 a FR-003, FR-009, FR-011, FR-019 a FR-023):
 *
 *   - `reception_group_handlings`: cómo maneja el gestor un grupo (tratamiento
 *     + gestor) de una recepción PLATFORM cerrada: GROUPED (un solo residuo
 *     agrupado, con nombre) o PER_WASTE. Los grupos de la spec 015 quedan
 *     congelados al cerrar (`2026_11_14_000007`), por eso el modo vive aquí.
 *     Es además el punto de serialización del grupo (`FOR UPDATE`).
 *   - `received_lots`: la unidad que se trata, se certifica y (spec 027) se
 *     almacena. GROUPED: un lote por grupo, sin ítem; PER_WASTE: uno por ítem
 *     del grupo. Resumen de cantidades del lote (FR-020).
 *   - `certificate_lot_commitments`: kilos de un tratamiento finalizado o de
 *     un cierre de saldo asignados a un certificado emitido (FR-009);
 *     `released_at` al revocarlo (FR-011). Clarification 19: o de origen
 *     heredado (`is_legacy`), que solo crea la migración de datos para los
 *     certificados emitidos antes de Tratamientos.
 *   - `waste_quantity_events`: historial de cantidades, solo inserción
 *     (FR-023).
 *   - Resumen de cantidades por etapa en `waste_service_request_items`
 *     (FR-019).
 *
 * Defensa en profundidad (triggers): el manejo es del gestor del grupo de
 * una recepción PLATFORM cerrada y su grupo no cambia; el lote coincide con
 * su manejo, grupo, ítem, sede y tratamiento, y su identidad no cambia; el
 * compromiso es coherente con su certificado, lote y origen, nunca supera lo
 * tratado más lo cerrado del lote ni lo de su origen, se inserta solo en un
 * borrador (dentro de la emisión) y solo se libera una vez, con el
 * certificado revocado; el historial no se modifica.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reception_group_handlings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unload_reception_group_id')->unique()->constrained('unload_reception_groups')->restrictOnDelete();
            $table->foreignId('gestor_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('mode', 12);
            $table->string('grouped_name', 150)->nullable();
            $table->string('suggested_mode', 12);
            $table->foreignId('chosen_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('chosen_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->index('gestor_organization_id');
        });

        DB::statement("ALTER TABLE reception_group_handlings ADD CONSTRAINT reception_group_handlings_mode_check CHECK (mode IN ('GROUPED','PER_WASTE'))");
        DB::statement("ALTER TABLE reception_group_handlings ADD CONSTRAINT reception_group_handlings_suggested_mode_check CHECK (suggested_mode IN ('GROUPED','PER_WASTE'))");
        DB::statement("ALTER TABLE reception_group_handlings ADD CONSTRAINT reception_group_handlings_grouped_name_check CHECK (
            mode <> 'GROUPED' OR (grouped_name IS NOT NULL AND char_length(btrim(grouped_name)) > 0))");
        DB::statement('ALTER TABLE reception_group_handlings ADD CONSTRAINT reception_group_handlings_version_check CHECK (version >= 1)');

        Schema::create('received_lots', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('reception_group_handling_id')->constrained('reception_group_handlings')->cascadeOnDelete();
            $table->foreignId('unload_reception_group_id')->constrained('unload_reception_groups')->restrictOnDelete();
            $table->foreignId('unload_reception_group_item_id')->nullable()->constrained('unload_reception_group_items')->restrictOnDelete();
            $table->string('kind', 12);
            $table->foreignId('gestor_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('receiving_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('treatment_id')->constrained('treatments')->restrictOnDelete();
            $table->decimal('unloaded_kg', 18, 3)->nullable();
            $table->decimal('conciliated_kg', 18, 3)->nullable();
            $table->decimal('treated_kg', 18, 3)->nullable();
            $table->decimal('certified_kg', 18, 3)->nullable();
            $table->decimal('delivered_kg', 18, 3)->nullable();
            $table->timestampsTz();

            $table->index('reception_group_handling_id');
            $table->index('unload_reception_group_id');
            $table->index(['gestor_organization_id', 'treatment_id']);
        });

        DB::statement("ALTER TABLE received_lots ADD CONSTRAINT received_lots_kind_check CHECK (kind IN ('GROUPED','PER_WASTE'))");
        DB::statement("ALTER TABLE received_lots ADD CONSTRAINT received_lots_kind_item_check CHECK ((kind = 'GROUPED') = (unload_reception_group_item_id IS NULL))");

        foreach (['unloaded_kg', 'conciliated_kg', 'treated_kg', 'certified_kg', 'delivered_kg'] as $column) {
            DB::statement("ALTER TABLE received_lots ADD CONSTRAINT received_lots_{$column}_check CHECK ({$column} IS NULL OR {$column} >= 0)");
        }

        DB::statement("CREATE UNIQUE INDEX received_lots_grouped_group_unique ON received_lots (unload_reception_group_id) WHERE kind = 'GROUPED'");
        DB::statement("CREATE UNIQUE INDEX received_lots_per_waste_item_unique ON received_lots (unload_reception_group_item_id) WHERE kind = 'PER_WASTE'");

        Schema::create('certificate_lot_commitments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->constrained('certificates')->restrictOnDelete();
            $table->foreignId('certificate_item_id')->constrained('certificate_items')->restrictOnDelete();
            $table->foreignId('waste_service_request_item_id')->constrained('waste_service_request_items')->restrictOnDelete();
            $table->foreignId('received_lot_id')->constrained('received_lots')->restrictOnDelete();
            $table->foreignId('waste_treatment_execution_id')->nullable()->constrained('waste_treatment_executions')->restrictOnDelete();
            $table->foreignId('waste_treatment_balance_closure_id')->nullable()->constrained('waste_treatment_balance_closures')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3);
            // Clarification 19: kilos de un certificado emitido antes de Tratamientos (spec 025), sin tratamiento ni cierre.
            $table->boolean('is_legacy')->default(false);
            $table->timestampTz('released_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('certificate_id');
            $table->index('waste_service_request_item_id');
            $table->index('waste_treatment_execution_id');
            $table->index('waste_treatment_balance_closure_id');
        });

        DB::statement('ALTER TABLE certificate_lot_commitments ADD CONSTRAINT certificate_lot_commitments_origin_check CHECK (
            num_nonnulls(waste_treatment_execution_id, waste_treatment_balance_closure_id) + (CASE WHEN is_legacy THEN 1 ELSE 0 END) = 1)');
        DB::statement('ALTER TABLE certificate_lot_commitments ADD CONSTRAINT certificate_lot_commitments_quantity_check CHECK (quantity_kg > 0)');
        DB::statement('CREATE INDEX certificate_lot_commitments_active_lot_index ON certificate_lot_commitments (received_lot_id) WHERE released_at IS NULL');

        Schema::create('waste_quantity_events', function (Blueprint $table) {
            $table->id();
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id');
            $table->string('stage', 20);
            $table->decimal('old_kg', 18, 3)->nullable();
            $table->decimal('new_kg', 18, 3)->nullable();
            $table->string('source', 30);
            $table->jsonb('source_ref')->nullable();
            $table->text('reason')->nullable();
            // Code-review 3: RESTRICT (el historial es legal; SET NULL chocaría con el trigger de solo inserción).
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id', 'created_at']);
        });

        DB::statement("ALTER TABLE waste_quantity_events ADD CONSTRAINT waste_quantity_events_subject_type_check CHECK (subject_type IN ('REQUEST_ITEM','RECEIVED_LOT'))");
        DB::statement("ALTER TABLE waste_quantity_events ADD CONSTRAINT waste_quantity_events_stage_check CHECK (stage IN ('INITIAL','LOADED','UNLOADED','CONCILIATED','DISTRIBUTED','TREATED','CERTIFIED','DELIVERED'))");
        DB::statement("ALTER TABLE waste_quantity_events ADD CONSTRAINT waste_quantity_events_source_check CHECK (source IN ('SERVICE_REQUEST','COLLECTION','RECEPTION_CLOSE','CONCILIATION','DISTRIBUTION_CONFIRM','DISTRIBUTION_ANNUL','TREATMENT','BALANCE_CLOSURE','CERTIFICATE_ISSUE','CERTIFICATE_REVOKE','HANDLING_CHANGE','MANUAL','BACKFILL','STORAGE'))");
        DB::statement("ALTER TABLE waste_quantity_events ADD CONSTRAINT waste_quantity_events_reason_check CHECK (
            (reason IS NULL OR char_length(reason) <= 1000)
            AND (source <> 'MANUAL' OR (reason IS NOT NULL AND char_length(btrim(reason)) > 0)))");

        Schema::table('waste_service_request_items', function (Blueprint $table) {
            foreach (self::REQUEST_ITEM_COLUMNS as $column) {
                $table->decimal($column, 18, 3)->nullable();
            }
        });

        foreach (self::REQUEST_ITEM_COLUMNS as $column) {
            DB::statement("ALTER TABLE waste_service_request_items ADD CONSTRAINT waste_service_request_items_{$column}_check CHECK ({$column} IS NULL OR {$column} >= 0)");
        }

        DB::unprepared(self::TRIGGERS);
    }

    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 028: este rollback no se corre en producción (perdería lotes, compromisos y el historial de cantidades).');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS waste_quantity_events_append_only ON waste_quantity_events;
            DROP TRIGGER IF EXISTS waste_quantity_events_no_truncate ON waste_quantity_events;
            DROP FUNCTION IF EXISTS waste_quantity_events_append_only();
            DROP TRIGGER IF EXISTS certificate_lot_commitments_guard ON certificate_lot_commitments;
            DROP FUNCTION IF EXISTS certificate_lot_commitments_guard();
            DROP TRIGGER IF EXISTS received_lots_consistency ON received_lots;
            DROP FUNCTION IF EXISTS received_lots_consistency();
            DROP TRIGGER IF EXISTS reception_group_handlings_consistency ON reception_group_handlings;
            DROP FUNCTION IF EXISTS reception_group_handlings_consistency();
        SQL);

        Schema::table('waste_service_request_items', function (Blueprint $table) {
            $table->dropColumn(self::REQUEST_ITEM_COLUMNS);
        });

        Schema::dropIfExists('waste_quantity_events');
        Schema::dropIfExists('certificate_lot_commitments');
        Schema::dropIfExists('received_lots');
        Schema::dropIfExists('reception_group_handlings');
    }

    private const REQUEST_ITEM_COLUMNS = ['initial_kg', 'loaded_kg', 'unloaded_kg', 'conciliated_kg', 'distributed_kg', 'treated_kg', 'certified_kg'];

    private const TRIGGERS = <<<'SQL'
        CREATE OR REPLACE FUNCTION reception_group_handlings_consistency() RETURNS trigger AS $$
        BEGIN
            IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'reception_group_handlings: el manejo de un grupo no se borra (spec 028, R1)';
            END IF;

            IF TG_OP = 'UPDATE' AND (
                NEW.unload_reception_group_id IS DISTINCT FROM OLD.unload_reception_group_id
                OR NEW.gestor_organization_id IS DISTINCT FROM OLD.gestor_organization_id
                OR NEW.suggested_mode IS DISTINCT FROM OLD.suggested_mode
            ) THEN
                RAISE EXCEPTION 'reception_group_handlings: el grupo, el gestor y el modo sugerido no cambian (spec 028, R1)';
            END IF;

            IF TG_OP = 'INSERT' AND NOT EXISTS (
                SELECT 1 FROM unload_reception_groups g
                JOIN unload_receptions r ON r.id = g.unload_reception_id
                WHERE g.id = NEW.unload_reception_group_id
                  AND g.gestor_organization_id = NEW.gestor_organization_id
                  AND r.mode = 'PLATFORM'
                  AND r.status = 'CLOSED'
            ) THEN
                RAISE EXCEPTION 'reception_group_handlings: el grupo debe ser del gestor y de una recepción PLATFORM cerrada (spec 028, FR-001)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER reception_group_handlings_consistency
            BEFORE INSERT OR UPDATE OR DELETE ON reception_group_handlings
            FOR EACH ROW EXECUTE FUNCTION reception_group_handlings_consistency();

        CREATE OR REPLACE FUNCTION received_lots_consistency() RETURNS trigger AS $$
        BEGIN
            IF TG_OP = 'UPDATE' AND (
                NEW.uuid IS DISTINCT FROM OLD.uuid
                OR NEW.reception_group_handling_id IS DISTINCT FROM OLD.reception_group_handling_id
                OR NEW.unload_reception_group_id IS DISTINCT FROM OLD.unload_reception_group_id
                OR NEW.unload_reception_group_item_id IS DISTINCT FROM OLD.unload_reception_group_item_id
                OR NEW.kind IS DISTINCT FROM OLD.kind
                OR NEW.gestor_organization_id IS DISTINCT FROM OLD.gestor_organization_id
                OR NEW.receiving_branch_id IS DISTINCT FROM OLD.receiving_branch_id
                OR NEW.treatment_id IS DISTINCT FROM OLD.treatment_id
            ) THEN
                RAISE EXCEPTION 'received_lots: la identidad del lote no cambia; solo su resumen de cantidades (spec 028, R1)';
            END IF;

            IF TG_OP = 'INSERT' AND NOT EXISTS (
                SELECT 1 FROM reception_group_handlings h
                JOIN unload_reception_groups g ON g.id = h.unload_reception_group_id
                JOIN unload_receptions r ON r.id = g.unload_reception_id
                WHERE h.id = NEW.reception_group_handling_id
                  AND g.id = NEW.unload_reception_group_id
                  AND h.mode = NEW.kind
                  AND g.gestor_organization_id = NEW.gestor_organization_id
                  AND g.treatment_id = NEW.treatment_id
                  AND r.receiving_branch_id = NEW.receiving_branch_id
                  AND (NEW.unload_reception_group_item_id IS NULL OR EXISTS (
                      SELECT 1 FROM unload_reception_group_items gi
                      WHERE gi.id = NEW.unload_reception_group_item_id AND gi.unload_reception_group_id = g.id
                  ))
            ) THEN
                RAISE EXCEPTION 'received_lots: el lote debe coincidir con su manejo, grupo, ítem, sede y tratamiento (spec 028, R1)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER received_lots_consistency
            BEFORE INSERT OR UPDATE ON received_lots
            FOR EACH ROW EXECUTE FUNCTION received_lots_consistency();

        CREATE OR REPLACE FUNCTION certificate_lot_commitments_guard() RETURNS trigger AS $$
        DECLARE
            v_origin_kg numeric;
        BEGIN
            IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'certificate_lot_commitments: un compromiso no se borra; se libera al revocar el certificado (spec 028, FR-011)';
            END IF;

            IF TG_OP = 'UPDATE' THEN
                IF OLD.released_at IS NOT NULL OR NEW.released_at IS NULL
                    OR NEW.certificate_id IS DISTINCT FROM OLD.certificate_id
                    OR NEW.certificate_item_id IS DISTINCT FROM OLD.certificate_item_id
                    OR NEW.waste_service_request_item_id IS DISTINCT FROM OLD.waste_service_request_item_id
                    OR NEW.received_lot_id IS DISTINCT FROM OLD.received_lot_id
                    OR NEW.waste_treatment_execution_id IS DISTINCT FROM OLD.waste_treatment_execution_id
                    OR NEW.waste_treatment_balance_closure_id IS DISTINCT FROM OLD.waste_treatment_balance_closure_id
                    OR NEW.quantity_kg IS DISTINCT FROM OLD.quantity_kg
                    OR NEW.is_legacy IS DISTINCT FROM OLD.is_legacy
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'certificate_lot_commitments: solo se libera una vez (released_at) (spec 028, FR-011)';
                END IF;

                IF NOT EXISTS (SELECT 1 FROM certificates c WHERE c.id = NEW.certificate_id AND c.revoked_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'certificate_lot_commitments: solo se liberan los kilos de un certificado revocado (spec 028, FR-011)';
                END IF;

                RETURN NEW;
            END IF;

            IF NEW.is_legacy THEN
                RAISE EXCEPTION 'certificate_lot_commitments: el origen heredado solo lo crea la migración de datos, nunca la emisión (spec 028, Clarification 19)';
            END IF;

            IF NOT EXISTS (
                SELECT 1 FROM certificates c
                JOIN certificate_items i ON i.certificate_id = c.id
                JOIN received_lots l ON l.id = NEW.received_lot_id
                WHERE c.id = NEW.certificate_id
                  AND i.id = NEW.certificate_item_id
                  AND c.issued_at IS NULL
                  AND l.gestor_organization_id = c.gestor_organization_id
            ) THEN
                RAISE EXCEPTION 'certificate_lot_commitments: el compromiso se registra al emitir, sobre un lote del gestor emisor (spec 028, FR-009)';
            END IF;

            IF NEW.waste_treatment_execution_id IS NOT NULL THEN
                SELECT SUM(i.quantity_kg) INTO v_origin_kg
                FROM waste_treatment_execution_inputs i
                JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                WHERE i.waste_treatment_execution_id = NEW.waste_treatment_execution_id
                  AND i.received_lot_id = NEW.received_lot_id
                  AND e.finalized_at IS NOT NULL;

                IF v_origin_kg IS NULL OR COALESCE((
                    SELECT SUM(k.quantity_kg) FROM certificate_lot_commitments k
                    WHERE k.waste_treatment_execution_id = NEW.waste_treatment_execution_id
                      AND k.received_lot_id = NEW.received_lot_id AND k.released_at IS NULL
                ), 0) + NEW.quantity_kg > v_origin_kg THEN
                    RAISE EXCEPTION 'certificate_lot_commitments: lo comprometido supera lo tratado del tratamiento finalizado en el lote (spec 028, FR-009, SC-002)';
                END IF;
            ELSE
                SELECT c.quantity_kg INTO v_origin_kg
                FROM waste_treatment_balance_closures c
                WHERE c.id = NEW.waste_treatment_balance_closure_id AND c.received_lot_id = NEW.received_lot_id;

                IF v_origin_kg IS NULL OR COALESCE((
                    SELECT SUM(k.quantity_kg) FROM certificate_lot_commitments k
                    WHERE k.waste_treatment_balance_closure_id = NEW.waste_treatment_balance_closure_id AND k.released_at IS NULL
                ), 0) + NEW.quantity_kg > v_origin_kg THEN
                    RAISE EXCEPTION 'certificate_lot_commitments: lo comprometido supera lo cerrado del lote (spec 028, FR-009, SC-002)';
                END IF;
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER certificate_lot_commitments_guard
            BEFORE INSERT OR UPDATE OR DELETE ON certificate_lot_commitments
            FOR EACH ROW EXECUTE FUNCTION certificate_lot_commitments_guard();

        CREATE OR REPLACE FUNCTION waste_quantity_events_append_only() RETURNS trigger AS $$
        BEGIN
            RAISE EXCEPTION 'waste_quantity_events: el historial de cantidades es de solo inserción (spec 028, FR-023)';
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER waste_quantity_events_append_only
            BEFORE UPDATE OR DELETE ON waste_quantity_events
            FOR EACH ROW EXECUTE FUNCTION waste_quantity_events_append_only();

        CREATE TRIGGER waste_quantity_events_no_truncate
            BEFORE TRUNCATE ON waste_quantity_events
            FOR EACH STATEMENT EXECUTE FUNCTION waste_quantity_events_append_only();
    SQL;
};
