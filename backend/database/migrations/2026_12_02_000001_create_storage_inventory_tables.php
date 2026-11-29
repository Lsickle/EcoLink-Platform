<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 027 (T002; data-model; research R1, R4 y R6; FR-002, FR-005, FR-008,
 * FR-013, FR-014, FR-020, FR-021): inventario de almacenamiento.
 *
 *   - `storage_placements`: saldo vigente de un residuo recibido (spec 028)
 *     en un espacio STORAGE (spec 026). Uno por residuo y espacio; en 0 queda
 *     como historia. Litros solo (y siempre) en espacios en litros.
 *   - `storage_movements`: libro de solo inserción. Desvío del data-model:
 *     litros en dos columnas (`quantity_l_out` de un origen en litros,
 *     `quantity_l_in` de un destino en litros), porque un traslado entre
 *     unidades mueve litros de salida y de entrada distintos; y un RETURN
 *     lleva en `from_location_id` el espacio del que salió (para saber cuánto
 *     regresar a cada uno, FR-012a), con `to_location_id` = ese espacio o
 *     NULL (Por ubicar).
 *   - `branch_locations.storage_alert_level`: último nivel avisado (FR-021).
 *
 * Defensa en profundidad: estancia coherente con su lote, su espacio y su
 * sede; capacidad del espacio en su unidad al confirmar (constraint trigger
 * diferido; el servicio la valida antes); sin DELETE ni TRUNCATE; el libro sin
 * UPDATE, DELETE ni TRUNCATE; y el cambio de modo del grupo (028, B1) también
 * se niega con almacenamiento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('storage_placements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('received_lot_id')->constrained('received_lots')->restrictOnDelete();
            $table->foreignId('branch_location_id')->constrained('branch_locations')->restrictOnDelete();
            $table->foreignId('storage_area_id')->constrained('storage_areas')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3)->default(0);
            $table->decimal('quantity_l', 18, 3)->nullable();
            $table->timestampTz('first_placed_at');
            $table->timestampTz('last_moved_at');
            $table->foreignId('first_placed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['received_lot_id', 'branch_location_id'], 'storage_placements_lot_location_unique');
            $table->index('storage_area_id');
        });

        DB::statement('ALTER TABLE storage_placements ADD CONSTRAINT storage_placements_quantity_kg_check CHECK (quantity_kg >= 0)');
        DB::statement('ALTER TABLE storage_placements ADD CONSTRAINT storage_placements_quantity_l_check CHECK (quantity_l IS NULL OR quantity_l >= 0)');
        DB::statement('CREATE INDEX storage_placements_stocked_index ON storage_placements (branch_location_id) WHERE quantity_kg > 0');

        Schema::create('storage_movements', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('received_lot_id')->constrained('received_lots')->restrictOnDelete();
            $table->string('type', 12);
            $table->foreignId('from_location_id')->nullable()->constrained('branch_locations')->restrictOnDelete();
            $table->foreignId('to_location_id')->nullable()->constrained('branch_locations')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3);
            $table->decimal('quantity_l_out', 18, 3)->nullable();
            $table->decimal('quantity_l_in', 18, 3)->nullable();
            $table->foreignId('waste_treatment_execution_id')->nullable()->constrained('waste_treatment_executions')->restrictOnDelete();
            $table->string('destination', 200)->nullable();
            $table->string('reference', 100)->nullable();
            $table->text('reason')->nullable();
            $table->jsonb('balances');
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['received_lot_id', 'created_at']);
            $table->index('from_location_id');
            $table->index('to_location_id');
            $table->index('waste_treatment_execution_id');
        });

        DB::statement("ALTER TABLE storage_movements ADD CONSTRAINT storage_movements_type_check CHECK (type IN ('PLACE','TRANSFER','TREATMENT','RETURN','DELIVERY','SHRINKAGE'))");
        DB::statement('ALTER TABLE storage_movements ADD CONSTRAINT storage_movements_quantity_check CHECK (quantity_kg > 0 AND (quantity_l_out IS NULL OR quantity_l_out >= 0) AND (quantity_l_in IS NULL OR quantity_l_in >= 0))');
        DB::statement("ALTER TABLE storage_movements ADD CONSTRAINT storage_movements_shape_check CHECK (CASE type
            WHEN 'PLACE' THEN from_location_id IS NULL AND to_location_id IS NOT NULL AND waste_treatment_execution_id IS NULL
            WHEN 'TRANSFER' THEN from_location_id IS NOT NULL AND to_location_id IS NOT NULL AND from_location_id <> to_location_id AND waste_treatment_execution_id IS NULL
            WHEN 'TREATMENT' THEN from_location_id IS NOT NULL AND to_location_id IS NULL AND waste_treatment_execution_id IS NOT NULL
            WHEN 'RETURN' THEN from_location_id IS NOT NULL AND (to_location_id IS NULL OR to_location_id = from_location_id) AND waste_treatment_execution_id IS NOT NULL
            WHEN 'DELIVERY' THEN from_location_id IS NOT NULL AND to_location_id IS NULL
                AND destination IS NOT NULL AND char_length(btrim(destination)) > 0 AND reference IS NOT NULL AND char_length(btrim(reference)) > 0
            WHEN 'SHRINKAGE' THEN from_location_id IS NOT NULL AND to_location_id IS NULL
                AND reason IS NOT NULL AND char_length(btrim(reason)) BETWEEN 1 AND 1000
            END)");

        Schema::table('branch_locations', function (Blueprint $table) {
            $table->string('storage_alert_level', 6)->nullable();
        });
        DB::statement("ALTER TABLE branch_locations ADD CONSTRAINT branch_locations_storage_alert_level_check CHECK (
            storage_alert_level IS NULL OR (location_type = 'STORAGE' AND storage_alert_level IN ('GREEN','YELLOW','RED')))");

        DB::unprepared(self::TRIGGERS);
        DB::unprepared(self::modeLockedFunction(withStorage: true));
    }

    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 027: este rollback no se corre en producción (perdería el inventario).');
        }

        DB::unprepared(self::modeLockedFunction(withStorage: false));
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS storage_placements_consistency ON storage_placements;
            DROP FUNCTION IF EXISTS storage_placements_consistency();
            DROP TRIGGER IF EXISTS storage_placements_capacity ON storage_placements;
            DROP FUNCTION IF EXISTS storage_placements_capacity();
            DROP TRIGGER IF EXISTS storage_placements_no_truncate ON storage_placements;
            DROP TRIGGER IF EXISTS storage_movements_append_only ON storage_movements;
            DROP TRIGGER IF EXISTS storage_movements_no_truncate ON storage_movements;
            DROP FUNCTION IF EXISTS storage_movements_append_only();
            DROP FUNCTION IF EXISTS storage_placements_no_truncate();
        SQL);

        DB::statement('ALTER TABLE branch_locations DROP CONSTRAINT IF EXISTS branch_locations_storage_alert_level_check');
        Schema::table('branch_locations', fn (Blueprint $table) => $table->dropColumn('storage_alert_level'));
        Schema::dropIfExists('storage_movements');
        Schema::dropIfExists('storage_placements');
    }

    /**
     * Trigger B1 de la 028 (`2026_12_01_000003`): con `$withStorage`, el modo
     * tampoco cambia si algún lote del grupo tiene estancias con cantidad o
     * movimientos de almacenamiento (FR-020, Clarification 17).
     */
    private static function modeLockedFunction(bool $withStorage): string
    {
        $storage = $withStorage ? <<<'SQL'
                      OR EXISTS (SELECT 1 FROM storage_placements p WHERE p.received_lot_id = l.id AND p.quantity_kg > 0)
                      OR EXISTS (SELECT 1 FROM storage_movements m WHERE m.received_lot_id = l.id)
        SQL : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION reception_group_handlings_mode_locked() RETURNS trigger AS \$\$
            BEGIN
                IF NEW.mode IS DISTINCT FROM OLD.mode AND EXISTS (
                    SELECT 1 FROM received_lots l
                    WHERE l.reception_group_handling_id = OLD.id
                      AND (
                          EXISTS (SELECT 1 FROM waste_treatment_execution_inputs i WHERE i.received_lot_id = l.id)
                          OR EXISTS (SELECT 1 FROM waste_treatment_balance_closures c WHERE c.received_lot_id = l.id)
                          OR EXISTS (SELECT 1 FROM certificate_lot_commitments k WHERE k.received_lot_id = l.id)
            {$storage}
                      )
                ) THEN
                    RAISE EXCEPTION 'reception_group_handlings: el grupo tiene movimiento (tratamientos, cierres, certificados o almacenamiento); el modo no cambia (spec 028, FR-003; spec 027, FR-020)';
                END IF;

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;
        SQL;
    }

    private const TRIGGERS = <<<'SQL'
        CREATE OR REPLACE FUNCTION storage_placements_consistency() RETURNS trigger AS $$
        DECLARE
            v_unit varchar;
        BEGIN
            IF TG_OP = 'DELETE' THEN
                RAISE EXCEPTION 'storage_placements: una estancia no se borra; queda en 0 como historia (spec 027, FR-014)';
            END IF;

            IF TG_OP = 'UPDATE' AND (
                NEW.uuid IS DISTINCT FROM OLD.uuid
                OR NEW.received_lot_id IS DISTINCT FROM OLD.received_lot_id
                OR NEW.branch_location_id IS DISTINCT FROM OLD.branch_location_id
                OR NEW.storage_area_id IS DISTINCT FROM OLD.storage_area_id
                OR NEW.organization_id IS DISTINCT FROM OLD.organization_id
            ) THEN
                RAISE EXCEPTION 'storage_placements: la estancia no cambia de residuo, espacio, área ni organización (spec 027, FR-008)';
            END IF;

            IF TG_OP = 'INSERT' AND NOT EXISTS (
                SELECT 1 FROM received_lots l
                JOIN branch_locations s ON s.id = NEW.branch_location_id
                WHERE l.id = NEW.received_lot_id
                  AND s.location_type = 'STORAGE'
                  AND s.deleted_at IS NULL
                  AND s.branch_id = l.receiving_branch_id
                  AND s.storage_area_id = NEW.storage_area_id
                  AND l.gestor_organization_id = NEW.organization_id
            ) THEN
                RAISE EXCEPTION 'storage_placements: el espacio debe ser de almacenamiento de la sede que recibió el residuo, de la misma organización (spec 027, FR-001)';
            END IF;

            SELECT s.capacity_unit INTO v_unit FROM branch_locations s WHERE s.id = NEW.branch_location_id;

            IF (v_unit = 'L') <> (NEW.quantity_l IS NOT NULL) THEN
                RAISE EXCEPTION 'storage_placements: los litros van solo, y siempre, en un espacio en litros (spec 027, FR-002)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER storage_placements_consistency
            BEFORE INSERT OR UPDATE OR DELETE ON storage_placements
            FOR EACH ROW EXECUTE FUNCTION storage_placements_consistency();

        CREATE OR REPLACE FUNCTION storage_placements_capacity() RETURNS trigger AS $$
        DECLARE
            v_unit varchar;
            v_capacity numeric;
            v_used numeric;
        BEGIN
            SELECT s.capacity_unit, s.max_capacity INTO v_unit, v_capacity FROM branch_locations s WHERE s.id = NEW.branch_location_id;

            SELECT COALESCE(SUM(CASE WHEN v_unit = 'L' THEN p.quantity_l ELSE p.quantity_kg END), 0) INTO v_used
            FROM storage_placements p WHERE p.branch_location_id = NEW.branch_location_id;

            IF v_used > v_capacity THEN
                RAISE EXCEPTION 'storage_placements: el espacio supera su capacidad (spec 027, FR-005, SC-003)';
            END IF;

            RETURN NULL;
        END;
        $$ LANGUAGE plpgsql;

        CREATE CONSTRAINT TRIGGER storage_placements_capacity
            AFTER INSERT OR UPDATE ON storage_placements
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION storage_placements_capacity();

        CREATE OR REPLACE FUNCTION storage_placements_no_truncate() RETURNS trigger AS $$
        BEGIN
            RAISE EXCEPTION '%: no se trunca (spec 027)', TG_TABLE_NAME;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER storage_placements_no_truncate BEFORE TRUNCATE ON storage_placements
            FOR EACH STATEMENT EXECUTE FUNCTION storage_placements_no_truncate();

        CREATE OR REPLACE FUNCTION storage_movements_append_only() RETURNS trigger AS $$
        BEGIN
            RAISE EXCEPTION 'storage_movements: el historial de movimientos es de solo inserción (spec 027, FR-014)';
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER storage_movements_append_only BEFORE UPDATE OR DELETE ON storage_movements
            FOR EACH ROW EXECUTE FUNCTION storage_movements_append_only();
        CREATE TRIGGER storage_movements_no_truncate BEFORE TRUNCATE ON storage_movements
            FOR EACH STATEMENT EXECUTE FUNCTION storage_movements_append_only();
    SQL;
};
