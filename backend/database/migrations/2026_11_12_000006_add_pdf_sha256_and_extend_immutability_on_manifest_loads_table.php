<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 013, cuarta ronda (M2, decisión del usuario 2026-11-10). Aditiva:
 *   - `pdf_sha256`: huella de los bytes del PDF guardado, en la fila del
 *     manifiesto (la fila `files` no tiene trigger). La descarga y el correo
 *     verifican los bytes contra ella;
 *   - el trigger `manifest_loads_immutable_documents` protege también
 *     `pdf_sha256` y, una vez firmado (`signed_at` fijado), `signed_at` y
 *     `retention_until` (RN-MAN-019, RN-MAN-022).
 * Reemplaza la función del trigger de la migración 000004 sin editarla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifest_loads', function (Blueprint $table) {
            $table->char('pdf_sha256', 64)->nullable();
        });

        DB::statement('ALTER TABLE manifest_loads ADD CONSTRAINT manifest_loads_document_requires_pdf_hash_check CHECK (document_hash IS NULL OR pdf_sha256 IS NOT NULL) NOT VALID');

        DB::unprepared(self::function(withSignedFields: true));
    }

    public function down(): void
    {
        DB::unprepared(self::function(withSignedFields: false));
        DB::statement('ALTER TABLE manifest_loads DROP CONSTRAINT IF EXISTS manifest_loads_document_requires_pdf_hash_check');

        Schema::table('manifest_loads', function (Blueprint $table) {
            $table->dropColumn('pdf_sha256');
        });
    }

    private static function function(bool $withSignedFields): string
    {
        $extra = $withSignedFields ? <<<'SQL'
                    OR (OLD.pdf_sha256 IS NOT NULL AND NEW.pdf_sha256 IS DISTINCT FROM OLD.pdf_sha256)
                    OR (OLD.signed_at IS NOT NULL AND NEW.signed_at IS DISTINCT FROM OLD.signed_at)
                    OR (OLD.signed_at IS NOT NULL AND NEW.retention_until IS DISTINCT FROM OLD.retention_until)
        SQL : '';

        return <<<SQL
            CREATE OR REPLACE FUNCTION manifest_loads_immutable_documents() RETURNS trigger AS \$\$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF EXISTS (SELECT 1 FROM manifest_load_signatures WHERE manifest_load_id = OLD.id) THEN
                        RAISE EXCEPTION 'manifest_loads: un manifiesto firmado no se borra (RN-MAN-022)';
                    END IF;

                    RETURN OLD;
                END IF;

                IF (OLD.pdf_file_id IS NOT NULL AND NEW.pdf_file_id IS DISTINCT FROM OLD.pdf_file_id)
                    OR (OLD.document_hash IS NOT NULL AND NEW.document_hash IS DISTINCT FROM OLD.document_hash)
                    OR (OLD.content_hash IS NOT NULL AND NEW.content_hash IS DISTINCT FROM OLD.content_hash)
                    OR (OLD.content_snapshot IS NOT NULL AND NEW.content_snapshot IS DISTINCT FROM OLD.content_snapshot)
        {$extra} THEN
                    RAISE EXCEPTION 'manifest_loads: documento inmutable (RN-MAN-019)';
                END IF;

                IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM manifest_load_signatures WHERE manifest_load_id = OLD.id) THEN
                    RAISE EXCEPTION 'manifest_loads: un manifiesto firmado no se borra (RN-MAN-022)';
                END IF;

                RETURN NEW;
            END;
            \$\$ LANGUAGE plpgsql;
        SQL;
    }
};
