<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 013 (data-model "manifest_load_signatures", T011; FR-006, RN-MAN-016,
 * RN-MAN-017, P9, P10). Una fila por rol firmado, solo inserción: el trigger
 * `manifest_load_signatures_append_only` impide UPDATE y DELETE.
 *
 * `capture_mode` lo fija el servidor por la organización del actor (P9):
 * ON_SITE (transportador o personal de EcoLink) | REMOTE (usuario del
 * Generador, solo como encargado). IP y user agent (P10) solo los ve el
 * personal de EcoLink.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manifest_load_signatures', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('manifest_load_id')->constrained('manifest_loads')->restrictOnDelete();
            $table->string('signer_role', 30);
            $table->foreignId('person_id')->nullable()->constrained('people')->restrictOnDelete();
            $table->boolean('is_registered_contact');
            $table->string('signer_name', 200);
            $table->string('signer_document_type', 20);
            $table->string('signer_document_number', 50);
            $table->foreignId('signature_file_id')->constrained('files')->restrictOnDelete();
            $table->char('signature_sha256', 64);
            $table->char('signed_content_hash', 64);
            $table->timestampTz('signed_at')->useCurrent();
            $table->foreignId('recorded_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('recorded_by_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('capture_mode', 10);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['manifest_load_id', 'signer_role']);
        });

        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_role_check CHECK (signer_role IN ('GENERATOR_REPRESENTATIVE','DRIVER'))");
        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_driver_person_check CHECK (signer_role <> 'DRIVER' OR (person_id IS NOT NULL AND is_registered_contact))");
        DB::statement('ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_registered_check CHECK (is_registered_contact = (person_id IS NOT NULL))');
        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_capture_mode_check CHECK (capture_mode IN ('ON_SITE','REMOTE'))");
        DB::statement("ALTER TABLE manifest_load_signatures ADD CONSTRAINT manifest_load_signatures_remote_role_check CHECK (capture_mode <> 'REMOTE' OR signer_role = 'GENERATOR_REPRESENTATIVE')");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION manifest_load_signatures_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'manifest_load_signatures: las firmas son solo de inserción (RN-MAN-017)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER manifest_load_signatures_append_only
                BEFORE UPDATE OR DELETE ON manifest_load_signatures
                FOR EACH ROW EXECUTE FUNCTION manifest_load_signatures_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS manifest_load_signatures_append_only ON manifest_load_signatures; DROP FUNCTION IF EXISTS manifest_load_signatures_append_only();');
        Schema::dropIfExists('manifest_load_signatures');
    }
};
