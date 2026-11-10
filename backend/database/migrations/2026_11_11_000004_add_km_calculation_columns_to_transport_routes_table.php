<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012b (FR-008 a FR-011, research R4/R5, data-model.md): tramo de
 * regreso a la base y estado del cálculo de km del recorrido. El job de km NO
 * cambia `version` (R4); `km_calc_version` es la versión para la que se pidió.
 *
 * Backfill: el regreso de la 012 se escribió a mano (`MANUAL`); todas las
 * filas, incluidas las `GROUP`, quedan `IDLE` por el default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_routes', function (Blueprint $table) {
            $table->string('return_leg_km_source', 20)->nullable();
            $table->integer('return_leg_duration_seconds')->nullable();
            $table->text('return_leg_geometry')->nullable();
            $table->string('return_leg_km_signature', 64)->nullable();
            $table->string('return_leg_km_provider', 30)->nullable();
            $table->timestampTz('return_leg_calculated_at')->nullable();
            $table->integer('total_duration_seconds')->nullable();
            $table->string('km_calc_status', 20)->default('IDLE');
            $table->integer('km_calc_version')->nullable();
            $table->timestampTz('km_calc_requested_at')->nullable();
            $table->timestampTz('km_calc_finished_at')->nullable();
            $table->text('km_calc_message')->nullable();
        });

        DB::statement("UPDATE transport_routes SET return_leg_km_source = 'MANUAL' WHERE return_leg_km IS NOT NULL");

        DB::statement("ALTER TABLE transport_routes ADD CONSTRAINT transport_routes_return_leg_km_source_check CHECK (return_leg_km_source IS NULL OR return_leg_km_source IN ('CALCULATED', 'MANUAL'))");
        DB::statement("ALTER TABLE transport_routes ADD CONSTRAINT transport_routes_return_leg_km_calculated_check CHECK (return_leg_km_source IS DISTINCT FROM 'CALCULATED' OR return_leg_km IS NOT NULL)");
        DB::statement(
            'ALTER TABLE transport_routes ADD CONSTRAINT transport_routes_km_calc_status_check CHECK ('
            ."km_calc_status IN ('IDLE', 'PENDING', 'DONE', 'PARTIAL', 'UNAVAILABLE', 'QUOTA_EXCEEDED', 'NOT_CONFIGURED'))"
        );
    }

    public function down(): void
    {
        foreach (['transport_routes_km_calc_status_check', 'transport_routes_return_leg_km_calculated_check', 'transport_routes_return_leg_km_source_check'] as $constraint) {
            DB::statement("ALTER TABLE transport_routes DROP CONSTRAINT IF EXISTS {$constraint}");
        }

        Schema::table('transport_routes', function (Blueprint $table) {
            $table->dropColumn([
                'return_leg_km_source', 'return_leg_duration_seconds', 'return_leg_geometry', 'return_leg_km_signature',
                'return_leg_km_provider', 'return_leg_calculated_at', 'total_duration_seconds', 'km_calc_status',
                'km_calc_version', 'km_calc_requested_at', 'km_calc_finished_at', 'km_calc_message',
            ]);
        });
    }
};
