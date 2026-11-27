<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 025 (T003; data-model §4 a §6; FR-006, FR-007, FR-010; Clarifications
 * 6, 7 y 8):
 *
 *   - `waste_treatment_outputs`: subproductos y residuos resultantes como
 *     registro descriptivo (no se crean residuos del catálogo, RN-TRT-022/023
 *     con desvío de RN-075/076).
 *   - `waste_treatment_execution_files`: evidencias (fila en `files`,
 *     `entity_type = TREATMENT_EXECUTION`, categoría `TREATMENT_EVIDENCE`).
 *   - `waste_treatment_balance_closures`: cierre del saldo de una línea con
 *     justificación, una vez por línea y solo inserción (no se revierte).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_treatment_outputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_treatment_execution_id')->constrained('waste_treatment_executions')->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('description', 300);
            $table->decimal('quantity', 18, 3);
            $table->foreignId('measurement_unit_id')->constrained('measurement_units')->restrictOnDelete();
            $table->string('destination', 300)->nullable();
            $table->timestampsTz();

            $table->index('waste_treatment_execution_id');
        });

        DB::statement("ALTER TABLE waste_treatment_outputs ADD CONSTRAINT waste_treatment_outputs_kind_check CHECK (kind IN ('SUBPRODUCT','RESULTING_WASTE'))");
        DB::statement('ALTER TABLE waste_treatment_outputs ADD CONSTRAINT waste_treatment_outputs_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE waste_treatment_outputs ADD CONSTRAINT waste_treatment_outputs_description_check CHECK (char_length(btrim(description)) > 0)');

        Schema::create('waste_treatment_execution_files', function (Blueprint $table) {
            $table->foreignId('waste_treatment_execution_id')->constrained('waste_treatment_executions')->restrictOnDelete();
            $table->foreignId('file_id')->unique()->constrained('files')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['waste_treatment_execution_id', 'file_id']);
        });

        Schema::create('waste_treatment_balance_closures', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('weight_distribution_line_id')->unique()->constrained('weight_distribution_lines')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3);
            $table->string('justification', 500);
            $table->foreignId('closed_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::statement('ALTER TABLE waste_treatment_balance_closures ADD CONSTRAINT waste_treatment_balance_closures_quantity_check CHECK (quantity_kg > 0)');
        DB::statement('ALTER TABLE waste_treatment_balance_closures ADD CONSTRAINT waste_treatment_balance_closures_justification_check CHECK (char_length(btrim(justification)) > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_treatment_balance_closures');
        Schema::dropIfExists('waste_treatment_execution_files');
        Schema::dropIfExists('waste_treatment_outputs');
    }
};
