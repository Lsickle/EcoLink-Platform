<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §5, research R9 y R11, T003):
 *
 *   - `certificate_downloads` (FR-019, RN-136, RN-CER-016): cada descarga
 *     del PDF con usuario, organización y fecha.
 *   - `certificate_verifications` (FR-025, RN-CER-027/028, Clarification
 *     17): cada verificación pública con su resultado, **sin IP ni user
 *     agent**; `certificate_id` nulo en NOT_FOUND.
 *
 * Las dos son de solo inserción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_downloads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->constrained('certificates')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('certificate_id');
        });

        Schema::create('certificate_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->nullable()->constrained('certificates')->restrictOnDelete();
            $table->string('result', 12);
            $table->timestampTz('created_at')->useCurrent();

            $table->index('certificate_id');
        });

        DB::statement("ALTER TABLE certificate_verifications ADD CONSTRAINT certificate_verifications_result_check CHECK (
            result IN ('VALID','REVOKED','REPLACED','EXPIRED','NOT_FOUND'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificate_logs_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '%: solo inserción (spec 021, FR-019, FR-025)', TG_TABLE_NAME;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificate_downloads_append_only
                BEFORE UPDATE OR DELETE ON certificate_downloads
                FOR EACH ROW EXECUTE FUNCTION certificate_logs_append_only();

            CREATE TRIGGER certificate_verifications_append_only
                BEFORE UPDATE OR DELETE ON certificate_verifications
                FOR EACH ROW EXECUTE FUNCTION certificate_logs_append_only();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_verifications');
        Schema::dropIfExists('certificate_downloads');
        DB::unprepared('DROP FUNCTION IF EXISTS certificate_logs_append_only();');
    }
};
