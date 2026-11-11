<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 013 (data-model, T013; RN-MAN-019, RN-MAN-022, SC-006). Defensa en
 * profundidad: aunque una ruta de código futura intente reescribir, la base
 * de datos rechaza
 *   - cambiar `pdf_file_id`, `document_hash`, `content_hash` o
 *     `content_snapshot` una vez fijados;
 *   - borrar (físico o lógico, `deleted_at`) un manifiesto con firmas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION manifest_loads_immutable_documents() RETURNS trigger AS $$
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
                    OR (OLD.content_snapshot IS NOT NULL AND NEW.content_snapshot IS DISTINCT FROM OLD.content_snapshot) THEN
                    RAISE EXCEPTION 'manifest_loads: documento inmutable (RN-MAN-019)';
                END IF;

                IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM manifest_load_signatures WHERE manifest_load_id = OLD.id) THEN
                    RAISE EXCEPTION 'manifest_loads: un manifiesto firmado no se borra (RN-MAN-022)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER manifest_loads_immutable_documents
                BEFORE UPDATE OR DELETE ON manifest_loads
                FOR EACH ROW EXECUTE FUNCTION manifest_loads_immutable_documents();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS manifest_loads_immutable_documents ON manifest_loads; DROP FUNCTION IF EXISTS manifest_loads_immutable_documents();');
    }
};
