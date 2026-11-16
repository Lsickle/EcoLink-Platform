<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 016 (data-model §1, research R1, T003, FR-011): tramos del recorrido.
 * Cada fila es un período con un vehículo y una tripulación: `START` al
 * salir del inicio, `TRANSFER` (transbordo, decisión 2) o `CREW_CHANGE`
 * (decisión 3). El tramo vigente es el de mayor `sequence`; las columnas del
 * recorrido siguen siendo los recursos vigentes. Gap de esquema declarado: la
 * tabla no está en `esquema-bd`.
 *
 *   - Solo inserción: el trigger `transport_route_segments_append_only`
 *     rechaza todo UPDATE y DELETE (mismo patrón que
 *     `transport_route_checkpoints`, spec 014, pero sin anulación).
 *   - `started_at` es la hora del servidor; `recorded_by` NULL solo con
 *     `source = BACKFILL`; motivo obligatorio salvo en `START`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transport_route_segments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('transport_route_id')->constrained('transport_routes')->restrictOnDelete();
            $table->integer('sequence');
            $table->string('kind', 20);
            $table->foreignId('vehicle_id')->constrained('vehicles')->restrictOnDelete();
            $table->foreignId('transport_personnel_id')->constrained('transport_personnel')->restrictOnDelete();
            $table->foreignId('assistant_personnel_id')->nullable()->constrained('transport_personnel')->restrictOnDelete();
            $table->timestampTz('started_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('reason')->nullable();
            $table->string('source', 20)->default('USER');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['transport_route_id', 'sequence']);
        });

        DB::statement("ALTER TABLE transport_route_segments ADD CONSTRAINT transport_route_segments_kind_check CHECK (kind IN ('START','TRANSFER','CREW_CHANGE'))");
        DB::statement("ALTER TABLE transport_route_segments ADD CONSTRAINT transport_route_segments_source_check CHECK (source IN ('USER','BACKFILL'))");
        DB::statement("ALTER TABLE transport_route_segments ADD CONSTRAINT transport_route_segments_reason_check CHECK (kind = 'START' OR reason IS NOT NULL)");
        DB::statement("ALTER TABLE transport_route_segments ADD CONSTRAINT transport_route_segments_recorded_by_check CHECK (source = 'BACKFILL' OR recorded_by IS NOT NULL)");
        DB::statement('ALTER TABLE transport_route_segments ADD CONSTRAINT transport_route_segments_assistant_differs_check CHECK (assistant_personnel_id IS NULL OR assistant_personnel_id <> transport_personnel_id)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION transport_route_segments_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'transport_route_segments: los tramos del recorrido no se modifican ni se borran (FR-011)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER transport_route_segments_append_only
                BEFORE UPDATE OR DELETE ON transport_route_segments
                FOR EACH ROW EXECUTE FUNCTION transport_route_segments_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS transport_route_segments_append_only ON transport_route_segments; DROP FUNCTION IF EXISTS transport_route_segments_append_only();');
        Schema::dropIfExists('transport_route_segments');
    }
};
