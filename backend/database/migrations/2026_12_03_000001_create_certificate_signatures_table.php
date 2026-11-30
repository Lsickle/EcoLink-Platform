<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 029 (T002; FR-003, FR-004, FR-009, FR-010, FR-011): tres casillas de
 * firma por certificado (Operaciones, Dirección de planta, Logística).
 *
 *   - `certificate_signatures`: una firma por casilla (UNIQUE), con trazo
 *     (`files`), nombre, documento, usuario, IP, navegador, hora del servidor
 *     y la huella del contenido del borrador que se firmó. Mientras el
 *     certificado es borrador, las firmas parciales se borran si el contenido
 *     cambia y caen en cascada si se descarta el borrador; emitido, no se
 *     insertan, cambian ni se borran (trigger).
 *   - Las columnas de firma única de `certificates` se conservan para los
 *     emitidos antes (FR-010).
 *   - Sin vigencia (FR-009): `certificates_issued_check` ya no exige
 *     `expires_at`; la retención (`retain_until`) sí.
 *
 * Rollback (no en producción): restaura el CHECK anterior como `NOT VALID`
 * (los emitidos sin vigencia no lo cumplen) y quita la tabla y su trigger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_signatures', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('certificate_id')->constrained('certificates')->cascadeOnDelete();
            $table->string('slot', 20);
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('signer_name', 200);
            $table->string('signer_document_type', 20);
            $table->string('signer_document_number', 50);
            $table->foreignId('signature_file_id')->nullable()->constrained('files')->restrictOnDelete();
            $table->char('signature_sha256', 64);
            $table->char('signed_content_hash', 64);
            $table->string('signed_ip', 45)->nullable();
            $table->string('signed_user_agent', 500)->nullable();
            $table->timestampTz('signed_at');
            $table->timestampsTz();

            $table->unique(['certificate_id', 'slot'], 'certificate_signatures_certificate_slot_unique');
        });

        DB::statement("ALTER TABLE certificate_signatures ADD CONSTRAINT certificate_signatures_slot_check CHECK (slot IN ('OPERATIONS','PLANT_DIRECTION','LOGISTICS'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificate_signatures_guard() RETURNS trigger AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM certificates c WHERE c.id = COALESCE(NEW.certificate_id, OLD.certificate_id) AND c.issued_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'certificate_signatures: las firmas de un certificado emitido no cambian (spec 029, FR-003)';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificate_signatures_guard
                BEFORE INSERT OR UPDATE OR DELETE ON certificate_signatures
                FOR EACH ROW EXECUTE FUNCTION certificate_signatures_guard();
        SQL);

        DB::statement('ALTER TABLE certificates DROP CONSTRAINT certificates_issued_check');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_issued_check CHECK (
            (issued_at IS NULL AND certificate_code IS NULL AND expires_at IS NULL AND retain_until IS NULL
                AND pdf_file_id IS NULL AND verification_token_hash IS NULL)
            OR (issued_at IS NOT NULL AND certificate_code IS NOT NULL AND retain_until IS NOT NULL
                AND pdf_file_id IS NOT NULL AND verification_token_hash IS NOT NULL))');
    }

    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 029: este rollback no se corre en producción (perdería las firmas).');
        }

        // Code-review 8: NOT VALID, porque los emitidos sin vigencia de la 029
        // no la cumplen; rige para las filas nuevas o modificadas.
        DB::statement('ALTER TABLE certificates DROP CONSTRAINT certificates_issued_check');
        DB::statement('ALTER TABLE certificates ADD CONSTRAINT certificates_issued_check CHECK (
            (issued_at IS NULL AND certificate_code IS NULL AND expires_at IS NULL AND retain_until IS NULL
                AND pdf_file_id IS NULL AND verification_token_hash IS NULL)
            OR (issued_at IS NOT NULL AND certificate_code IS NOT NULL AND expires_at IS NOT NULL AND retain_until IS NOT NULL
                AND pdf_file_id IS NOT NULL AND verification_token_hash IS NOT NULL)) NOT VALID');

        Schema::dropIfExists('certificate_signatures');
        DB::unprepared('DROP FUNCTION IF EXISTS certificate_signatures_guard();');
    }
};
