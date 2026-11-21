<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 001 (data-model, research R1, R3, R6, T003): una fila por archivo de
 * carga masiva de Generadores aceptado. El proceso en cola avanza por bloques
 * con el cursor `next_group_index` (R1).
 *
 * Estados: QUEUED -> PROCESSING -> COMPLETED | FAILED (finales).
 * `tenant_organization_id` = tenant del actor (NULL para staff);
 * `acting_organization_id` = en cuyo nombre se ejecuta.
 *
 * Gap de esquema declarado (research R9): no está en `esquema-bd`; se refleja
 * al cerrar la spec (T039).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generator_bulk_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignId('acting_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('link_as', 20)->nullable();
            $table->string('status', 20);
            $table->string('original_filename', 255);
            $table->char('file_sha256', 64);
            $table->bigInteger('file_size_bytes');
            $table->string('storage_disk', 50);
            $table->string('stored_path', 500)->nullable();
            $table->timestampTz('file_purged_at')->nullable();
            $table->integer('total_rows')->nullable();
            $table->integer('total_groups')->nullable();
            $table->integer('next_group_index')->default(0);
            $table->integer('processed_rows')->default(0);
            $table->integer('created_count')->default(0);
            $table->integer('linked_existing_count')->default(0);
            $table->integer('error_count')->default(0);
            $table->jsonb('parse_errors')->default(DB::raw("'[]'::jsonb"));
            $table->string('failure_reason', 255)->nullable();
            $table->integer('failed_at_row')->nullable();
            $table->string('request_ip', 45)->nullable();
            $table->string('request_user_agent', 500)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            // Limpieza de archivos a los 30 días (R3).
            $table->index('created_at');
        });

        // Historial "mis cargas recientes" (FR-009) y el filtro de staff por organización.
        DB::statement('CREATE INDEX generator_bulk_imports_created_by_created_at_index ON generator_bulk_imports (created_by, created_at DESC)');
        DB::statement('CREATE INDEX generator_bulk_imports_acting_organization_id_created_at_index ON generator_bulk_imports (acting_organization_id, created_at DESC)');
        DB::statement("ALTER TABLE generator_bulk_imports ADD CONSTRAINT generator_bulk_imports_status_check CHECK (status IN ('QUEUED','PROCESSING','COMPLETED','FAILED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('generator_bulk_imports');
    }
};
