<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012 (data-model.md, R4/R6): una recolección en Borrador puede no
 * tener descargue todavía (`destination_branch_id` NULL-able; el flujo viejo
 * lo sigue exigiendo por validación) y cada residuo programado guarda la
 * cantidad real al marcarse Recogido (FR-028), con su conversión a kg y m3.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transport_schedules', function (Blueprint $table) {
            $table->unsignedBigInteger('destination_branch_id')->nullable()->change();
        });

        Schema::table('transport_schedule_items', function (Blueprint $table) {
            $table->decimal('actual_quantity', 18, 3)->nullable();
            $table->decimal('actual_weight_kg', 18, 3)->nullable();
            $table->decimal('actual_volume_m3', 18, 3)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('transport_schedule_items', function (Blueprint $table) {
            $table->dropColumn(['actual_quantity', 'actual_weight_kg', 'actual_volume_m3']);
        });

        Schema::table('transport_schedules', function (Blueprint $table) {
            $table->unsignedBigInteger('destination_branch_id')->nullable(false)->change();
        });
    }
};
