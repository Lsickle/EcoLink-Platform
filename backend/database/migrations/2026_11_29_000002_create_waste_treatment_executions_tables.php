<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 025 (T003; data-model §2 y §3; research R1, R2 y R6; FR-003 a FR-009):
 *
 *   - `waste_treatment_executions`: un tratamiento (registro único, sin
 *     etapas, Clarification 2) del gestor (`organization_id`) en una sede y un
 *     tratamiento del catálogo con su habilitación (`branch_treatment_id`).
 *     Código `TRT-{año}-{000001}` por gestor (`document_sequences`). Estado
 *     por el motor (`treatment_execution_status_id`). Los CHECK de estado van
 *     sobre `finalized_at`/`cancelled_at` (un CHECK no lee el catálogo).
 *     `version` para `expected_version` (R6).
 *   - `waste_treatment_execution_inputs`: la entrada es la **línea de
 *     distribución de pesos confirmada** (R1; desvío del canon, que la ataba a
 *     `manifest_unload_items`), una vez por tratamiento. La cantidad puede ser
 *     0 mientras está en proceso; al finalizar se exige > 0 (servicio).
 *     Cantidades en kg con la precisión de `weight_distribution_lines`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_treatment_executions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('code', 20)->unique();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('treatment_id')->constrained('treatments')->restrictOnDelete();
            $table->foreignId('branch_treatment_id')->constrained('branch_treatments')->restrictOnDelete();
            $table->foreignId('treatment_execution_status_id')->constrained('treatment_execution_statuses')->restrictOnDelete();
            $table->date('started_on')->nullable();
            $table->date('finished_on')->nullable();
            $table->string('method_applied', 200)->nullable();
            $table->text('observations')->nullable();
            $table->foreignId('responsible_user_id')->constrained('users')->restrictOnDelete();
            $table->string('cancellation_reason', 500)->nullable();
            $table->integer('version')->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('finalized_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('cancelled_at')->nullable();
            $table->timestampsTz();

            $table->index(['organization_id', 'treatment_execution_status_id']);
            $table->index(['organization_id', 'branch_id', 'treatment_id']);
        });

        DB::statement('ALTER TABLE waste_treatment_executions ADD CONSTRAINT waste_treatment_executions_dates_check CHECK (
            started_on IS NULL OR finished_on IS NULL OR finished_on >= started_on)');
        DB::statement('ALTER TABLE waste_treatment_executions ADD CONSTRAINT waste_treatment_executions_finalized_check CHECK (
            finalized_at IS NULL OR (finalized_by IS NOT NULL AND started_on IS NOT NULL AND finished_on IS NOT NULL))');
        DB::statement('ALTER TABLE waste_treatment_executions ADD CONSTRAINT waste_treatment_executions_cancelled_check CHECK (
            (cancelled_at IS NULL AND cancelled_by IS NULL AND cancellation_reason IS NULL)
            OR (cancelled_at IS NOT NULL AND cancelled_by IS NOT NULL AND cancellation_reason IS NOT NULL AND char_length(btrim(cancellation_reason)) > 0))');
        DB::statement('ALTER TABLE waste_treatment_executions ADD CONSTRAINT waste_treatment_executions_final_state_check CHECK (
            finalized_at IS NULL OR cancelled_at IS NULL)');
        DB::statement('ALTER TABLE waste_treatment_executions ADD CONSTRAINT waste_treatment_executions_version_check CHECK (version >= 1)');

        Schema::create('waste_treatment_execution_inputs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('waste_treatment_execution_id')->constrained('waste_treatment_executions')->cascadeOnDelete();
            $table->foreignId('weight_distribution_line_id')->constrained('weight_distribution_lines')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3)->default(0);
            $table->timestampsTz();

            $table->unique(['waste_treatment_execution_id', 'weight_distribution_line_id'], 'wte_inputs_execution_line_unique');
            $table->index('weight_distribution_line_id');
        });

        DB::statement('ALTER TABLE waste_treatment_execution_inputs ADD CONSTRAINT waste_treatment_execution_inputs_quantity_check CHECK (quantity_kg >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_treatment_execution_inputs');
        Schema::dropIfExists('waste_treatment_executions');
    }
};
