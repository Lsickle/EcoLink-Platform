<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 020 (data-model §4, research R7, T002): registro de cada plantilla
 * .xlsx cargada (FR-014, FR-015). El archivo no se guarda: solo su SHA-256,
 * el resultado y los primeros 200 errores (`{row, column, header, code,
 * message}`). Solo inserción: sin UPDATE ni DELETE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weight_distribution_imports', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('weight_distribution_id')->constrained('weight_distributions')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->string('original_filename', 255);
            $table->char('file_sha256', 64);
            $table->string('status', 10);
            $table->integer('error_count')->default(0);
            $table->jsonb('errors')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('weight_distribution_id');
        });

        DB::statement("ALTER TABLE weight_distribution_imports ADD CONSTRAINT weight_distribution_imports_status_check CHECK (status IN ('ACCEPTED','REJECTED'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION weight_distribution_imports_immutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'weight_distribution_imports: el registro de una carga no cambia ni se borra (spec 020, R7)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER weight_distribution_imports_append_only
                BEFORE UPDATE OR DELETE ON weight_distribution_imports
                FOR EACH ROW EXECUTE FUNCTION weight_distribution_imports_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('weight_distribution_imports');
        DB::unprepared('DROP FUNCTION IF EXISTS weight_distribution_imports_immutable();');
    }
};
