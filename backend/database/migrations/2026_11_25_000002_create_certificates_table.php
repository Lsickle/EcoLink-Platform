<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §1; research R1, R4, R6, R7, R8 y R9; T003):
 * certificado de tratamiento y disposición, uno por solicitud de servicio y
 * gestor emisor (Clarifications 1 y 5).
 *
 *   - Desvío aprobado (R1): sin `waste_treatment_execution_id` (el módulo
 *     Tratamientos no existe); ancla `service_request_id` +
 *     `gestor_organization_id`. `tenant_organization_id` = gestor emisor.
 *   - Estado por el motor (D-WF-06): `certificate_status_id`. La entrega
 *     (`delivery_status`) no es estado del motor (Clarification 7).
 *   - FR-003: UNIQUE parcial `certificates_current_unique`
 *     (service_request_id, gestor_organization_id) WHERE is_current; al
 *     revocar, `is_current` pasa a false (R6).
 *   - CHECK: emitido ⇔ número, fechas, PDF y token (`issued_at` manda);
 *     `revoked_*` todos o ninguno, motivo 1–2000 (RN-133), solo sobre un
 *     emitido; `is_current` false solo revocado; `delivery_status` nulo ⇔
 *     no emitido, con valores cerrados.
 *   - `certificates_immutable` (FR-009, D-CER-05): emitido, solo cambian la
 *     entrega (`delivery_status`, `made_available_*`), la revocación (una
 *     vez: `revoked_*`, `is_current` a false, estado a REVOKED), `version` y
 *     `updated_at`.
 *   - `certificates_no_delete_issued` (R6): solo se borra un borrador (sin
 *     número ni PDF), al anular su distribución.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('gestor_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('service_request_id')->constrained('waste_service_requests')->restrictOnDelete();
            $table->foreignId('generator_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('generator_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('subgestor_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignId('certificate_status_id')->constrained('certificate_statuses')->restrictOnDelete();
            $table->boolean('is_current')->default(true);
            $table->integer('version_number')->default(1);
            $table->foreignId('replaces_certificate_id')->nullable()->constrained('certificates')->restrictOnDelete();
            $table->string('certificate_code', 20)->nullable()->unique();
            $table->timestampTz('issued_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('retain_until')->nullable();
            $table->foreignId('signed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('signer_name', 200)->nullable();
            $table->string('signer_document_type', 20)->nullable();
            $table->string('signer_document_number', 50)->nullable();
            $table->foreignId('signature_file_id')->nullable()->constrained('files')->restrictOnDelete();
            $table->char('signature_sha256', 64)->nullable();
            $table->char('signed_content_hash', 64)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->foreignId('pdf_file_id')->nullable()->constrained('files')->restrictOnDelete();
            $table->string('signed_ip', 45)->nullable();
            $table->string('signed_user_agent', 500)->nullable();
            $table->char('verification_token_hash', 64)->nullable()->unique();
            $table->text('verification_token_encrypted')->nullable();
            $table->string('delivery_status', 24)->nullable();
            $table->timestampTz('made_available_at')->nullable();
            $table->foreignId('made_available_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->index(['gestor_organization_id', 'certificate_status_id']);
            $table->index(['subgestor_organization_id', 'delivery_status']);
            $table->index(['generator_organization_id', 'delivery_status']);
            $table->index('service_request_id');
            $table->index('replaces_certificate_id');
        });

        DB::statement('CREATE UNIQUE INDEX certificates_current_unique ON certificates (service_request_id, gestor_organization_id) WHERE is_current');

        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_issued_check CHECK (
            (issued_at IS NULL AND certificate_code IS NULL AND expires_at IS NULL AND retain_until IS NULL
                AND pdf_file_id IS NULL AND verification_token_hash IS NULL)
            OR (issued_at IS NOT NULL AND certificate_code IS NOT NULL AND expires_at IS NOT NULL AND retain_until IS NOT NULL
                AND pdf_file_id IS NOT NULL AND verification_token_hash IS NOT NULL))');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_delivery_issued_check CHECK ((delivery_status IS NULL) = (issued_at IS NULL))');
        DB::statement("ALTER TABLE certificates ADD CONSTRAINT certificates_delivery_status_check CHECK (
            delivery_status IS NULL OR delivery_status IN ('AVAILABLE','PENDING_ENABLEMENT','RETAINED','CORRECTION_REQUESTED'))");
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_made_available_check CHECK (
            (made_available_at IS NULL) = (made_available_by IS NULL) AND (made_available_at IS NULL OR issued_at IS NOT NULL))');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_revocation_check CHECK (
            (revoked_at IS NULL AND revoked_by_user_id IS NULL AND revocation_reason IS NULL)
            OR (revoked_at IS NOT NULL AND revoked_by_user_id IS NOT NULL AND revocation_reason IS NOT NULL))');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_revocation_reason_check CHECK (
            revocation_reason IS NULL OR (char_length(btrim(revocation_reason)) > 0 AND char_length(revocation_reason) <= 2000))');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_revoked_issued_check CHECK (revoked_at IS NULL OR issued_at IS NOT NULL)');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_current_check CHECK (is_current OR revoked_at IS NOT NULL)');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_version_number_check CHECK (version_number >= 1 AND version >= 1)');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_replaces_check CHECK (replaces_certificate_id IS NULL OR replaces_certificate_id <> id)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificates_guard_update() RETURNS trigger AS $$
            DECLARE
                mutable_columns text[] := ARRAY[
                    'delivery_status', 'made_available_at', 'made_available_by', 'is_current',
                    'revoked_at', 'revoked_by_user_id', 'revocation_reason', 'certificate_status_id',
                    'version', 'updated_at'
                ];
            BEGIN
                IF OLD.issued_at IS NULL THEN
                    RETURN NEW;
                END IF;

                IF (to_jsonb(NEW) - mutable_columns) <> (to_jsonb(OLD) - mutable_columns) THEN
                    RAISE EXCEPTION 'certificates: un certificado emitido no cambia (spec 021, FR-009, D-CER-05)';
                END IF;

                -- La revocación ocurre una sola vez: revoked_*, is_current y el estado no vuelven atrás ni se reescriben.
                IF OLD.revoked_at IS NOT NULL AND (
                    NEW.revoked_at IS DISTINCT FROM OLD.revoked_at
                    OR NEW.revoked_by_user_id IS DISTINCT FROM OLD.revoked_by_user_id
                    OR NEW.revocation_reason IS DISTINCT FROM OLD.revocation_reason
                    OR NEW.is_current IS DISTINCT FROM OLD.is_current
                    OR NEW.certificate_status_id IS DISTINCT FROM OLD.certificate_status_id
                ) THEN
                    RAISE EXCEPTION 'certificates: un certificado emitido no cambia; ya está revocado (spec 021, FR-020)';
                END IF;

                IF NEW.is_current AND NOT OLD.is_current THEN
                    RAISE EXCEPTION 'certificates: un certificado emitido no cambia; no vuelve a ser vigente (spec 021, R6)';
                END IF;

                IF NEW.certificate_status_id IS DISTINCT FROM OLD.certificate_status_id
                    AND (SELECT code FROM certificate_statuses WHERE id = NEW.certificate_status_id) IS DISTINCT FROM 'REVOKED' THEN
                    RAISE EXCEPTION 'certificates: un certificado emitido no cambia; solo pasa a REVOKED (spec 021, R6)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE OR REPLACE FUNCTION certificates_guard_delete() RETURNS trigger AS $$
            BEGIN
                IF OLD.issued_at IS NOT NULL THEN
                    RAISE EXCEPTION 'certificates: un certificado emitido no se borra (spec 021, FR-009, RN-130)';
                END IF;

                RETURN OLD;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificates_immutable
                BEFORE UPDATE ON certificates
                FOR EACH ROW EXECUTE FUNCTION certificates_guard_update();

            CREATE TRIGGER certificates_no_delete_issued
                BEFORE DELETE ON certificates
                FOR EACH ROW EXECUTE FUNCTION certificates_guard_delete();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('certificates');
        DB::unprepared('DROP FUNCTION IF EXISTS certificates_guard_update(); DROP FUNCTION IF EXISTS certificates_guard_delete();');
    }
};
