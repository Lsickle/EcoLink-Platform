<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 025 (T003; data-model §1; research R2 y R3; FR-007, Clarification 7):
 *
 *   - `treatments.requires_evidence`: el tratamiento del catálogo exige al
 *     menos una evidencia para finalizar (RN-TRT-024, RN-TRT-032). Arranca en
 *     false para todos; lo cambia el staff de EcoLink (catálogo global).
 *   - `treatment_execution_statuses`: catálogo del motor de Workflow
 *     (`entity_type = TREATMENT_EXECUTION`) con la forma de
 *     `weight_distribution_statuses` (specs 019–021). Reemplaza el diseño de
 *     7 estados de `esquema-bd` (D-TRT-04) por los 4 de la Clarification 4:
 *     PENDING, IN_PROGRESS, FINALIZED, CANCELLED
 *     (`TreatmentExecutionStatusSeeder`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('treatments', function (Blueprint $table) {
            $table->boolean('requires_evidence')->default(false);
        });

        Schema::create('treatment_execution_statuses', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->cascadeOnDelete();
            $table->string('code', 50);
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->integer('sort_order')->default(1);
            $table->boolean('is_initial')->default(false);
            $table->boolean('is_final')->default(false);
            $table->string('color_hex', 7)->nullable();
            $table->string('icon', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->jsonb('metadata')->nullable()->default(DB::raw("'{}'::jsonb"));
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->timestampTz('deleted_at')->nullable();

            $table->unique(['tenant_organization_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treatment_execution_statuses');

        Schema::table('treatments', function (Blueprint $table) {
            $table->dropColumn('requires_evidence');
        });
    }
};
