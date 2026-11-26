<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §6, research R3, T003; FR-026, FR-027,
 * Clarification 4): certificado que entregó un gestor externo (recepción
 * EXTERNAL, spec 015), subido por la transportadora
 * (`tenant_organization_id`) por solicitud y gestor externo de referencia.
 *
 *   - UNIQUE parcial `third_party_certificates_current_unique`
 *     (service_request_id, external_gestor_organization_id) WHERE is_current.
 *   - Reemplazo: el nuevo lleva `replaces_id` y `replacement_reason`
 *     (obligatorio, 1–2000); sin `replaces_id`, sin motivo.
 *   - `third_party_certificates_guard`: sin DELETE; el único UPDATE
 *     permitido es dejar de ser vigente (`is_current` true -> false, con
 *     `updated_at`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('third_party_certificates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('service_request_id')->constrained('waste_service_requests')->restrictOnDelete();
            $table->foreignId('external_gestor_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('generator_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('generator_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('file_id')->constrained('files')->restrictOnDelete();
            $table->string('external_certificate_number', 100);
            $table->date('external_issued_on');
            $table->string('external_gestor_name', 255);
            $table->boolean('is_current')->default(true);
            $table->foreignId('replaces_id')->nullable()->constrained('third_party_certificates')->restrictOnDelete();
            $table->text('replacement_reason')->nullable();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index('tenant_organization_id');
            $table->index(['generator_organization_id', 'is_current']);
            $table->index('service_request_id');
        });

        DB::statement('CREATE UNIQUE INDEX third_party_certificates_current_unique ON third_party_certificates (service_request_id, external_gestor_organization_id) WHERE is_current');
        DB::statement('ALTER TABLE third_party_certificates ADD CONSTRAINT third_party_certificates_replacement_check CHECK (
            (replaces_id IS NULL AND replacement_reason IS NULL)
            OR (replaces_id IS NOT NULL AND replaces_id <> id AND replacement_reason IS NOT NULL
                AND char_length(btrim(replacement_reason)) > 0 AND char_length(replacement_reason) <= 2000))');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION third_party_certificates_guard() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'third_party_certificates: no se borra (spec 021, FR-027)';
                END IF;

                IF OLD.is_current AND NOT NEW.is_current
                    AND (to_jsonb(NEW) - ARRAY['is_current', 'updated_at']) = (to_jsonb(OLD) - ARRAY['is_current', 'updated_at']) THEN
                    RETURN NEW;
                END IF;

                RAISE EXCEPTION 'third_party_certificates: solo deja de ser vigente al reemplazarse (spec 021, FR-027)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER third_party_certificates_guard
                BEFORE UPDATE OR DELETE ON third_party_certificates
                FOR EACH ROW EXECUTE FUNCTION third_party_certificates_guard();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('third_party_certificates');
        DB::unprepared('DROP FUNCTION IF EXISTS third_party_certificates_guard();');
    }
};
