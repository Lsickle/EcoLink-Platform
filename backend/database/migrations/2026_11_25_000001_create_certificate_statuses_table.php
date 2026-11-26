<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §0, research R6, D-WF-06, T003): catálogo de estados
 * de `certificates`, gobernado por el motor de Workflow genérico
 * (`entity_type = CERTIFICATE`). Mismas columnas que
 * `weight_distribution_statuses` (spec 020): catálogo BASE bajo la
 * organización plataforma, UNIQUE (tenant_organization_id, code) para
 * resolver los códigos de `workflow_transitions`.
 *
 * Desvío del DDL documentado de `certificate_statuses` (variante
 * `system_code/display_name/...`): se sigue la forma de los catálogos del
 * motor de las specs 019 y 020 (data-model §0). Filas:
 * `CertificateStatusSeeder` (DRAFT, ISSUED, REVOKED).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_statuses', function (Blueprint $table) {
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
        Schema::dropIfExists('certificate_statuses');
    }
};
