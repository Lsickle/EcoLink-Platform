<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 013 (P5, research R8, data-model "document_sequences", T014):
 * consecutivo por organización, tipo de documento y año. Solo lo usa
 * `App\Services\DocumentSequence::next()` con un UPSERT dentro de la
 * transacción que crea el manifiesto. Sin backfill: los manifiestos
 * existentes conservan su número aleatorio `MAN-{org}-{8}`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('sequence_code', 30);
            $table->smallInteger('year');
            $table->integer('last_value')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->primary(['organization_id', 'sequence_code', 'year']);
        });

        DB::statement('ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_last_value_check CHECK (last_value >= 0)');
        DB::statement('ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_year_check CHECK (year BETWEEN 2000 AND 9999)');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
