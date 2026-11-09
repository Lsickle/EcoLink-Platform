<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012 (research R1, data-model.md): un recorrido de recolección es una
 * fila de `transport_routes` con `route_kind = 'TRIP'`. Las filas actuales
 * (y las que crea el Tablero de Despacho) quedan `GROUP` y no cambian.
 *
 * D-PRG-03: vehículo y conductor nunca NULL en un TRIP, también en Borrador
 * (CHECK `transport_routes_trip_required_check`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_routes', function (Blueprint $table) {
            $table->string('route_kind', 20)->default('GROUP');
            $table->foreignId('transport_status_id')->nullable()->constrained('transport_statuses')->restrictOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->restrictOnDelete();
            $table->foreignId('transport_personnel_id')->nullable()->constrained('transport_personnel')->restrictOnDelete();
            $table->foreignId('assistant_personnel_id')->nullable()->constrained('transport_personnel')->restrictOnDelete();
            $table->foreignId('start_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->timestampTz('departure_at')->nullable();
            $table->timestampTz('planned_end_at')->nullable();
            $table->decimal('return_leg_km', 10, 2)->nullable();
            $table->decimal('total_km', 10, 2)->nullable();
            $table->boolean('km_is_partial')->default(true);
            $table->integer('pickup_count')->default(0);
            $table->integer('unload_count')->default(0);
            $table->decimal('planned_max_load_kg', 18, 3)->nullable();
            $table->decimal('planned_max_load_m3', 18, 3)->nullable();
            $table->boolean('has_missing_weight')->default(false);
            $table->boolean('has_missing_volume')->default(false);
            $table->integer('version')->default(1);
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('finished_at')->nullable();
            $table->foreignId('finished_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancellation_reason')->nullable();

            $table->index(['organization_id', 'route_kind', 'route_date']);
            $table->index(['vehicle_id', 'route_date']);
            $table->index(['transport_personnel_id', 'route_date']);
        });

        DB::statement("ALTER TABLE transport_routes ADD CONSTRAINT transport_routes_route_kind_check CHECK (route_kind IN ('GROUP', 'TRIP'))");
        DB::statement(
            'ALTER TABLE transport_routes ADD CONSTRAINT transport_routes_trip_required_check CHECK ('
            ."route_kind <> 'TRIP' OR (transport_status_id IS NOT NULL AND vehicle_id IS NOT NULL "
            .'AND transport_personnel_id IS NOT NULL AND start_branch_id IS NOT NULL AND departure_at IS NOT NULL))'
        );
        DB::statement(
            'ALTER TABLE transport_routes ADD CONSTRAINT transport_routes_assistant_differs_check CHECK ('
            .'assistant_personnel_id IS NULL OR assistant_personnel_id <> transport_personnel_id)'
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE transport_routes DROP CONSTRAINT IF EXISTS transport_routes_assistant_differs_check');
        DB::statement('ALTER TABLE transport_routes DROP CONSTRAINT IF EXISTS transport_routes_trip_required_check');
        DB::statement('ALTER TABLE transport_routes DROP CONSTRAINT IF EXISTS transport_routes_route_kind_check');

        Schema::table('transport_routes', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'route_kind', 'route_date']);
            $table->dropIndex(['vehicle_id', 'route_date']);
            $table->dropIndex(['transport_personnel_id', 'route_date']);

            foreach (['transport_status_id', 'vehicle_id', 'transport_personnel_id', 'assistant_personnel_id', 'start_branch_id', 'confirmed_by', 'started_by', 'finished_by', 'cancelled_by'] as $foreign) {
                $table->dropConstrainedForeignId($foreign);
            }

            $table->dropColumn([
                'route_kind', 'departure_at', 'planned_end_at', 'return_leg_km', 'total_km', 'km_is_partial',
                'pickup_count', 'unload_count', 'planned_max_load_kg', 'planned_max_load_m3',
                'has_missing_weight', 'has_missing_volume', 'version', 'confirmed_at', 'started_at',
                'finished_at', 'cancelled_at', 'cancellation_reason',
            ]);
        });
    }
};
