<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012 (research R1/R6/R12, data-model.md): las paradas distinguen
 * recolección (`PICKUP`, con su `transport_schedule`) y descargue (`UNLOAD`,
 * con la planta). `transport_schedule_id` pasa a NULL-able y conserva su
 * UNIQUE (una programación en una sola parada). El UNIQUE de orden se recrea
 * DIFERIBLE para renumerar en una transacción sin colisiones (R9).
 *
 * Las filas actuales quedan `PICKUP` con `execution_status` NULL (R15).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_route_stops', function (Blueprint $table) {
            $table->unsignedBigInteger('transport_schedule_id')->nullable()->change();
            $table->string('stop_type', 20)->default('PICKUP');
            $table->foreignId('unload_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('unload_stop_id')->nullable()->constrained('transport_route_stops')->nullOnDelete();
            $table->foreignId('unload_request_id')->nullable()->constrained('unload_requests')->nullOnDelete();
            $table->timestampTz('planned_arrival_at')->nullable();
            $table->decimal('leg_km', 10, 2)->nullable();
            $table->string('execution_status', 20)->nullable();
            $table->text('not_collected_reason')->nullable();
            $table->timestampTz('executed_at')->nullable();
            $table->foreignId('executed_by')->nullable()->constrained('users')->nullOnDelete();
        });

        DB::statement('ALTER TABLE transport_route_stops DROP CONSTRAINT IF EXISTS transport_route_stops_transport_route_id_stop_sequence_unique');
        DB::statement('DROP INDEX IF EXISTS transport_route_stops_transport_route_id_stop_sequence_unique');
        DB::statement(
            'ALTER TABLE transport_route_stops ADD CONSTRAINT transport_route_stops_route_sequence_unique '
            .'UNIQUE (transport_route_id, stop_sequence) DEFERRABLE INITIALLY DEFERRED'
        );
        DB::statement(
            'ALTER TABLE transport_route_stops ADD CONSTRAINT transport_route_stops_type_check CHECK ('
            ."(stop_type = 'PICKUP' AND transport_schedule_id IS NOT NULL AND unload_branch_id IS NULL) "
            ."OR (stop_type = 'UNLOAD' AND transport_schedule_id IS NULL AND unload_branch_id IS NOT NULL))"
        );
        DB::statement(
            'ALTER TABLE transport_route_stops ADD CONSTRAINT transport_route_stops_execution_status_check CHECK ('
            ."execution_status IS NULL OR execution_status IN ('PENDING', 'COLLECTED', 'NOT_COLLECTED', 'CANCELLED', 'UNLOADED', 'SKIPPED'))"
        );
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE transport_route_stops DROP CONSTRAINT IF EXISTS transport_route_stops_execution_status_check');
        DB::statement('ALTER TABLE transport_route_stops DROP CONSTRAINT IF EXISTS transport_route_stops_type_check');
        DB::statement('ALTER TABLE transport_route_stops DROP CONSTRAINT IF EXISTS transport_route_stops_route_sequence_unique');
        DB::statement('DELETE FROM transport_route_stops WHERE transport_schedule_id IS NULL');

        Schema::table('transport_route_stops', function (Blueprint $table) {
            foreach (['unload_branch_id', 'unload_stop_id', 'unload_request_id', 'executed_by'] as $foreign) {
                $table->dropConstrainedForeignId($foreign);
            }

            $table->dropColumn(['stop_type', 'planned_arrival_at', 'leg_km', 'execution_status', 'not_collected_reason', 'executed_at']);
            $table->unsignedBigInteger('transport_schedule_id')->nullable(false)->change();
            $table->unique(['transport_route_id', 'stop_sequence']);
        });
    }
};
