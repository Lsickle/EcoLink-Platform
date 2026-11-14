<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015 (data-model §5, research R6, aclaración 6, T003): firmas del
 * manifiesto de descargue, igual que `manifest_load_signatures` (013 + 014):
 * una fila por rol, solo inserción (trigger `BEFORE UPDATE OR DELETE`).
 *
 *   - RECEIVER: OPERACIONES de la receptora, a su nombre;
 *   - CARRIER: el conductor o el auxiliar asignado, con `signer_capacity`.
 *
 * Primero RECEIVER y luego CARRIER (el orden lo impone el servicio).
 * `tenant_organization_id` = el del manifiesto (organización receptora).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manifest_unload_signatures', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('manifest_unload_id')->constrained('manifest_unloads')->restrictOnDelete();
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
            $table->string('signer_capacity', 20)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['manifest_unload_id', 'signer_role']);
        });

        DB::statement("ALTER TABLE manifest_unload_signatures ADD CONSTRAINT manifest_unload_signatures_role_check CHECK (signer_role IN ('RECEIVER','CARRIER'))");
        DB::statement("ALTER TABLE manifest_unload_signatures ADD CONSTRAINT manifest_unload_signatures_carrier_person_check CHECK (signer_role <> 'CARRIER' OR (person_id IS NOT NULL AND is_registered_contact))");
        DB::statement('ALTER TABLE manifest_unload_signatures ADD CONSTRAINT manifest_unload_signatures_registered_check CHECK (is_registered_contact = (person_id IS NOT NULL))');
        DB::statement("ALTER TABLE manifest_unload_signatures ADD CONSTRAINT manifest_unload_signatures_capture_mode_check CHECK (capture_mode IN ('ON_SITE','REMOTE'))");
        DB::statement("ALTER TABLE manifest_unload_signatures ADD CONSTRAINT manifest_unload_signatures_capacity_check CHECK (signer_capacity IS NULL OR (signer_capacity IN ('CONDUCTOR','AUXILIAR') AND signer_role = 'CARRIER'))");
        DB::statement("ALTER TABLE manifest_unload_signatures ADD CONSTRAINT manifest_unload_signatures_carrier_capacity_check CHECK (signer_role <> 'CARRIER' OR signer_capacity IS NOT NULL)");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION manifest_unload_signatures_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'manifest_unload_signatures: las firmas son solo de inserción (aclaración 6, spec 015)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER manifest_unload_signatures_append_only
                BEFORE UPDATE OR DELETE ON manifest_unload_signatures
                FOR EACH ROW EXECUTE FUNCTION manifest_unload_signatures_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS manifest_unload_signatures_append_only ON manifest_unload_signatures; DROP FUNCTION IF EXISTS manifest_unload_signatures_append_only();');
        Schema::dropIfExists('manifest_unload_signatures');
    }
};
