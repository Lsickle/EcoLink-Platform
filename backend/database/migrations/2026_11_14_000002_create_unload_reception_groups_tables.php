<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015 (data-model §2 y §3, research R2, R3 y R5, T003):
 *
 *   - `unload_reception_groups`: lo que va a bordo para la planta con un mismo
 *     tratamiento y gestor (decisión 1), con lo declarado (FR-002), lo recibido
 *     y la tolerancia copiada al evaluar (FR-012);
 *   - `unload_reception_group_items`: trazabilidad del grupo a cada residuo
 *     programado (FR-017). `unloaded_weight_kg` es un ESTIMADO proporcional,
 *     solo para el remanente (R3); no es "la macro" (decisión 5).
 *
 * Los CHECK garantizan que nunca se declare más de lo cargado, que el parcial
 * lleve motivo y que el remanente sea cargado − declarado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unload_reception_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unload_reception_id')->constrained('unload_receptions')->cascadeOnDelete();
            $table->foreignId('treatment_id')->constrained('treatments')->restrictOnDelete();
            $table->foreignId('gestor_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->integer('waste_count');
            $table->integer('generator_count');
            $table->decimal('loaded_weight_kg', 18, 3);
            $table->integer('missing_weight_count')->default(0);
            $table->decimal('declared_unload_kg', 18, 3)->nullable();
            $table->text('partial_reason')->nullable();
            $table->decimal('remaining_kg', 18, 3)->default(0);
            $table->decimal('received_weight_kg', 18, 3)->nullable();
            $table->decimal('discrepancy_kg', 18, 3)->nullable();
            $table->decimal('discrepancy_percentage', 8, 2)->nullable();
            $table->decimal('tolerance_percent', 5, 2)->nullable();
            $table->foreignId('tolerance_source_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->boolean('requires_conciliation')->default(false);
            $table->boolean('pending_unload')->default(false);
            $table->timestampsTz();

            $table->unique(['unload_reception_id', 'treatment_id', 'gestor_organization_id']);
            $table->index('gestor_organization_id');
        });

        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_counts_check CHECK (waste_count >= 0 AND generator_count >= 0 AND missing_weight_count >= 0 AND loaded_weight_kg >= 0)');
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_declared_check CHECK (declared_unload_kg IS NULL OR (declared_unload_kg >= 0 AND declared_unload_kg <= loaded_weight_kg))');
        DB::statement("ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_partial_reason_check CHECK (declared_unload_kg IS NULL OR declared_unload_kg >= loaded_weight_kg OR (partial_reason IS NOT NULL AND btrim(partial_reason) <> ''))");
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_remaining_check CHECK (declared_unload_kg IS NULL OR remaining_kg = loaded_weight_kg - declared_unload_kg)');
        DB::statement('ALTER TABLE unload_reception_groups ADD CONSTRAINT unload_reception_groups_tolerance_check CHECK (tolerance_percent IS NULL OR tolerance_percent BETWEEN 0 AND 100)');

        Schema::create('unload_reception_group_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unload_reception_group_id')->constrained('unload_reception_groups')->cascadeOnDelete();
            $table->foreignId('transport_schedule_item_id')->constrained('transport_schedule_items')->restrictOnDelete();
            $table->decimal('loaded_weight_kg', 18, 3)->nullable();
            $table->decimal('unloaded_weight_kg', 18, 3)->nullable();
            $table->timestampsTz();

            $table->unique(['unload_reception_group_id', 'transport_schedule_item_id']);
            $table->index('transport_schedule_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unload_reception_group_items');
        Schema::dropIfExists('unload_reception_groups');
    }
};
