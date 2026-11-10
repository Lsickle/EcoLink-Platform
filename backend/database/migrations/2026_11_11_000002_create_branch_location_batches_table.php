<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012b (FR-005, US6, research R3/R6.5, data-model.md): progreso del lote
 * de sugerencias de ubicación. Un solo lote activo por alcance
 * (`organization_id`, NULL = todas, solo staff) por índice único parcial. El
 * lote NUNCA confirma: solo escribe `suggested_*` (SC-006).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('branch_location_batches', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->default(DB::raw('gen_random_uuid()'))->unique();
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->cascadeOnDelete();
            $table->string('status', 30)->default('QUEUED');
            $table->boolean('include_not_found')->default(false);
            $table->integer('total')->default(0);
            $table->integer('processed')->default(0);
            $table->integer('found')->default(0);
            $table->integer('not_found')->default(0);
            $table->integer('failed')->default(0);
            $table->integer('cache_hits')->default(0);
            $table->unsignedBigInteger('last_branch_id')->nullable();
            $table->text('message')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();
        });

        DB::statement(
            'ALTER TABLE branch_location_batches ADD CONSTRAINT branch_location_batches_status_check CHECK ('
            ."status IN ('QUEUED', 'RUNNING', 'PAUSED_RATE_LIMITED', 'DONE', 'FAILED', 'CANCELLED'))"
        );
        DB::statement(
            'CREATE UNIQUE INDEX branch_location_batches_active_unique ON branch_location_batches ((COALESCE(organization_id, 0))) '
            ."WHERE status IN ('QUEUED', 'RUNNING', 'PAUSED_RATE_LIMITED')"
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_location_batches');
    }
};
