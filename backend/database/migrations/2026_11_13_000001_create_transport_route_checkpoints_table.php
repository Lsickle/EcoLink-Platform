<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 014 (data-model §1, research R1/R2, T003): marcas de paso del
 * recorrido -- llegada y salida por parada, y salida del punto de inicio
 * (`transport_route_stop_id` NULL). Gap de esquema declarado: la tabla no
 * está en `esquema-bd`.
 *
 *   - Una marca vigente por punto y tipo (FR-005): único parcial con
 *     `COALESCE(transport_route_stop_id, 0)`.
 *   - Solo inserción salvo la anulación, una sola vez (RN-187, FR-004): el
 *     trigger `transport_route_checkpoints_append_only` rechaza DELETE y todo
 *     UPDATE que no sea pasar `voided_at`/`voided_by`/`void_reason` de NULL a
 *     un valor. Mismo patrón que `2026_11_12_000004`/`000006` (spec 013).
 *   - `sync_status`/`device_captured_at`/`offline_integrity_hash` reservados
 *     para la app (RN-184, RN-185); `recorded_at` es la hora del servidor
 *     (RN-186).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transport_route_checkpoints', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('transport_route_id')->constrained('transport_routes')->restrictOnDelete();
            $table->foreignId('transport_route_stop_id')->nullable()->constrained('transport_route_stops')->restrictOnDelete();
            $table->string('checkpoint_type', 20);
            $table->timestampTz('recorded_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('source', 20)->default('USER');
            $table->string('sync_status', 30)->default('SYNCED');
            $table->timestampTz('device_captured_at')->nullable();
            $table->string('offline_integrity_hash', 128)->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('void_reason')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['transport_route_id', 'recorded_at']);
        });

        DB::statement("ALTER TABLE transport_route_checkpoints ADD CONSTRAINT transport_route_checkpoints_type_check CHECK (checkpoint_type IN ('ARRIVAL','DEPARTURE'))");
        DB::statement("ALTER TABLE transport_route_checkpoints ADD CONSTRAINT transport_route_checkpoints_source_check CHECK (source IN ('USER','BACKFILL'))");
        DB::statement("ALTER TABLE transport_route_checkpoints ADD CONSTRAINT transport_route_checkpoints_start_departure_check CHECK (transport_route_stop_id IS NOT NULL OR checkpoint_type = 'DEPARTURE')");
        DB::statement("ALTER TABLE transport_route_checkpoints ADD CONSTRAINT transport_route_checkpoints_recorded_by_check CHECK (source = 'BACKFILL' OR recorded_by IS NOT NULL)");
        DB::statement('ALTER TABLE transport_route_checkpoints ADD CONSTRAINT transport_route_checkpoints_void_check CHECK ((voided_at IS NULL) = (voided_by IS NULL) AND (voided_at IS NULL) = (void_reason IS NULL))');
        DB::statement('CREATE UNIQUE INDEX transport_route_checkpoints_active_unique ON transport_route_checkpoints (transport_route_id, (COALESCE(transport_route_stop_id, 0)), checkpoint_type) WHERE voided_at IS NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION transport_route_checkpoints_append_only() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'transport_route_checkpoints: las marcas no se borran (RN-187)';
                END IF;

                IF OLD.voided_at IS NOT NULL THEN
                    RAISE EXCEPTION 'transport_route_checkpoints: la marca ya está anulada (RN-187)';
                END IF;

                IF NEW.id IS DISTINCT FROM OLD.id
                    OR NEW.uuid IS DISTINCT FROM OLD.uuid
                    OR NEW.tenant_organization_id IS DISTINCT FROM OLD.tenant_organization_id
                    OR NEW.transport_route_id IS DISTINCT FROM OLD.transport_route_id
                    OR NEW.transport_route_stop_id IS DISTINCT FROM OLD.transport_route_stop_id
                    OR NEW.checkpoint_type IS DISTINCT FROM OLD.checkpoint_type
                    OR NEW.recorded_at IS DISTINCT FROM OLD.recorded_at
                    OR NEW.recorded_by IS DISTINCT FROM OLD.recorded_by
                    OR NEW.source IS DISTINCT FROM OLD.source
                    OR NEW.sync_status IS DISTINCT FROM OLD.sync_status
                    OR NEW.device_captured_at IS DISTINCT FROM OLD.device_captured_at
                    OR NEW.offline_integrity_hash IS DISTINCT FROM OLD.offline_integrity_hash
                    OR NEW.created_at IS DISTINCT FROM OLD.created_at THEN
                    RAISE EXCEPTION 'transport_route_checkpoints: solo se puede anular la marca (RN-187)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER transport_route_checkpoints_append_only
                BEFORE UPDATE OR DELETE ON transport_route_checkpoints
                FOR EACH ROW EXECUTE FUNCTION transport_route_checkpoints_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS transport_route_checkpoints_append_only ON transport_route_checkpoints; DROP FUNCTION IF EXISTS transport_route_checkpoints_append_only();');
        Schema::dropIfExists('transport_route_checkpoints');
    }
};
