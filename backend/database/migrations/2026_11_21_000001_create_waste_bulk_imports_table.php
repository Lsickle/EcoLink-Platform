<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 018 (data-model, research R1, R3, R4, R6, T002): una fila por archivo
 * de carga masiva de Residuos aceptado. Copia el diseño de
 * `generator_bulk_imports` (spec 001); tablas propias de Residuos por
 * decisión del usuario (2026-11-21). El proceso en cola avanza por bloques
 * con el cursor `next_row_index` sobre las filas válidas de `parse()` (R1).
 *
 * Estados: QUEUED -> PROCESSING -> COMPLETED | FAILED (finales).
 * `uploader_organization_id` = tenant de quien subió (NULL para staff), para
 * la visibilidad (R4, aclaración 1) y la revalidación por bloque (R3);
 * `acting_organization_id` = dueña de los residuos.
 *
 * Gap de esquema declarado (research R9): no está en `esquema-bd`; se refleja
 * en T024.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_bulk_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('uploader_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignId('acting_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 20);
            $table->string('original_filename', 255);
            $table->char('file_sha256', 64);
            $table->bigInteger('file_size_bytes');
            $table->string('storage_disk', 50);
            $table->string('stored_path', 500)->nullable();
            $table->timestampTz('file_purged_at')->nullable();
            $table->integer('total_rows')->nullable();
            $table->integer('total_valid_rows')->nullable();
            $table->integer('next_row_index')->default(0);
            $table->integer('processed_rows')->default(0);
            $table->integer('created_count')->default(0);
            $table->integer('error_count')->default(0);
            $table->jsonb('parse_errors')->default(DB::raw("'[]'::jsonb"));
            $table->string('failure_reason', 255)->nullable();
            $table->integer('failed_at_row')->nullable();
            $table->string('request_ip', 45)->nullable();
            $table->string('request_user_agent', 500)->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            // Limpieza de archivos a los 30 días (R6).
            $table->index('created_at');
        });

        // Historial (FR-011) con la visibilidad compartida de R4 y el filtro de staff.
        DB::statement('CREATE INDEX waste_bulk_imports_created_by_created_at_index ON waste_bulk_imports (created_by, created_at DESC)');
        DB::statement('CREATE INDEX waste_bulk_imports_uploader_organization_id_created_at_index ON waste_bulk_imports (uploader_organization_id, created_at DESC)');
        DB::statement('CREATE INDEX waste_bulk_imports_acting_organization_id_created_at_index ON waste_bulk_imports (acting_organization_id, created_at DESC)');
        DB::statement("ALTER TABLE waste_bulk_imports ADD CONSTRAINT waste_bulk_imports_status_check CHECK (status IN ('QUEUED','PROCESSING','COMPLETED','FAILED'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('waste_bulk_imports');
    }
};
