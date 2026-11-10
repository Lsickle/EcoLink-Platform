<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012b (FR-008, FR-010, research R4/R5, data-model.md): el tramo que
 * LLEGA a cada parada guarda su origen (calculado o manual), duración,
 * geometría (polyline precisión 5, formato canónico SC-007) y la firma de sus
 * extremos para invalidarlo al reordenar.
 *
 * Backfill: los km de la 012 se escribieron a mano, quedan `MANUAL`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_route_stops', function (Blueprint $table) {
            $table->string('leg_km_source', 20)->nullable();
            $table->integer('leg_duration_seconds')->nullable();
            $table->text('leg_geometry')->nullable();
            $table->string('leg_km_signature', 64)->nullable();
            $table->string('leg_km_provider', 30)->nullable();
            $table->timestampTz('leg_calculated_at')->nullable();
        });

        DB::statement("UPDATE transport_route_stops SET leg_km_source = 'MANUAL' WHERE leg_km IS NOT NULL");

        DB::statement("ALTER TABLE transport_route_stops ADD CONSTRAINT transport_route_stops_leg_km_source_check CHECK (leg_km_source IS NULL OR leg_km_source IN ('CALCULATED', 'MANUAL'))");
        DB::statement("ALTER TABLE transport_route_stops ADD CONSTRAINT transport_route_stops_leg_km_calculated_check CHECK (leg_km_source IS DISTINCT FROM 'CALCULATED' OR leg_km IS NOT NULL)");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE transport_route_stops DROP CONSTRAINT IF EXISTS transport_route_stops_leg_km_calculated_check');
        DB::statement('ALTER TABLE transport_route_stops DROP CONSTRAINT IF EXISTS transport_route_stops_leg_km_source_check');

        Schema::table('transport_route_stops', function (Blueprint $table) {
            $table->dropColumn(['leg_km_source', 'leg_duration_seconds', 'leg_geometry', 'leg_km_signature', 'leg_km_provider', 'leg_calculated_at']);
        });
    }
};
