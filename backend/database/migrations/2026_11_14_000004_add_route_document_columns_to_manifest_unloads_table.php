<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 015 (data-model §4, research R6, aclaración 6, T003). Aditiva:
 *
 *   - columnas de la 013 para el manifiesto MDE generado desde la recepción:
 *     parada, instantánea, huellas, PDF, plantilla, firma y retención, más
 *     `version` (concurrencia de firmas, `expected_version` en contracts §2);
 *   - el índice único activo pasa de `(unload_request_id)` a
 *     `(unload_request_id, COALESCE(transport_route_stop_id, 0))`: con
 *     recorridos, dos descargues en la misma planta comparten UR
 *     (`unload_requests_route_branch_active_unique`). El flujo viejo de la
 *     Fase 5 (sin parada) sigue con uno activo por UR;
 *   - trigger `manifest_unloads_immutable_documents` (patrón
 *     `2026_11_12_000004`/`000006`): instantánea, huellas y PDF no cambian una
 *     vez fijados; con `signed_at` fijado, tampoco `signed_at` ni
 *     `retention_until`; un manifiesto con firmas no se borra. El flujo viejo
 *     no escribe esas columnas (firma por marca de tiempo y totales), así que
 *     no lo afecta.
 *
 * El CHECK `manifest_unloads_load_or_request_check` no se toca.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manifest_unloads', function (Blueprint $table) {
            $table->foreignId('transport_route_stop_id')->nullable()->constrained('transport_route_stops')->restrictOnDelete();
            $table->jsonb('content_snapshot')->nullable();
            $table->char('content_hash', 64)->nullable();
            $table->char('document_hash', 64)->nullable();
            $table->char('pdf_sha256', 64)->nullable();
            $table->string('template_version', 20)->nullable();
            $table->timestampTz('signed_at')->nullable();
            $table->date('retention_until')->nullable();
            $table->integer('version')->default(1);

            $table->index('transport_route_stop_id');
        });

        DB::statement('ALTER TABLE manifest_unloads ADD CONSTRAINT manifest_unloads_document_requires_pdf_check CHECK (document_hash IS NULL OR (pdf_file_id IS NOT NULL AND pdf_sha256 IS NOT NULL))');

        DB::statement('DROP INDEX IF EXISTS manifest_unloads_active_unique');
        DB::statement(
            'CREATE UNIQUE INDEX manifest_unloads_active_unique '.
            'ON manifest_unloads (unload_request_id, COALESCE(transport_route_stop_id, 0)) '.
            'WHERE is_active = true AND deleted_at IS NULL AND unload_request_id IS NOT NULL'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION manifest_unloads_immutable_documents() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF EXISTS (SELECT 1 FROM manifest_unload_signatures WHERE manifest_unload_id = OLD.id) THEN
                        RAISE EXCEPTION 'manifest_unloads: un manifiesto firmado no se borra (spec 015)';
                    END IF;

                    RETURN OLD;
                END IF;

                IF (OLD.pdf_file_id IS NOT NULL AND OLD.pdf_sha256 IS NOT NULL AND NEW.pdf_file_id IS DISTINCT FROM OLD.pdf_file_id)
                    OR (OLD.document_hash IS NOT NULL AND NEW.document_hash IS DISTINCT FROM OLD.document_hash)
                    OR (OLD.content_hash IS NOT NULL AND NEW.content_hash IS DISTINCT FROM OLD.content_hash)
                    OR (OLD.content_snapshot IS NOT NULL AND NEW.content_snapshot IS DISTINCT FROM OLD.content_snapshot)
                    OR (OLD.pdf_sha256 IS NOT NULL AND NEW.pdf_sha256 IS DISTINCT FROM OLD.pdf_sha256)
                    OR (OLD.signed_at IS NOT NULL AND NEW.signed_at IS DISTINCT FROM OLD.signed_at)
                    OR (OLD.signed_at IS NOT NULL AND NEW.retention_until IS DISTINCT FROM OLD.retention_until) THEN
                    RAISE EXCEPTION 'manifest_unloads: documento inmutable (aclaración 6, spec 015)';
                END IF;

                IF OLD.deleted_at IS NULL AND NEW.deleted_at IS NOT NULL
                    AND EXISTS (SELECT 1 FROM manifest_unload_signatures WHERE manifest_unload_id = OLD.id) THEN
                    RAISE EXCEPTION 'manifest_unloads: un manifiesto firmado no se borra (spec 015)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER manifest_unloads_immutable_documents
                BEFORE UPDATE OR DELETE ON manifest_unloads
                FOR EACH ROW EXECUTE FUNCTION manifest_unloads_immutable_documents();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS manifest_unloads_immutable_documents ON manifest_unloads; DROP FUNCTION IF EXISTS manifest_unloads_immutable_documents();');

        DB::statement('DROP INDEX IF EXISTS manifest_unloads_active_unique');
        DB::statement(
            'CREATE UNIQUE INDEX manifest_unloads_active_unique '.
            'ON manifest_unloads (unload_request_id) '.
            'WHERE is_active = true AND deleted_at IS NULL AND unload_request_id IS NOT NULL'
        );

        DB::statement('ALTER TABLE manifest_unloads DROP CONSTRAINT IF EXISTS manifest_unloads_document_requires_pdf_check');

        Schema::table('manifest_unloads', function (Blueprint $table) {
            $table->dropIndex(['transport_route_stop_id']);
            $table->dropConstrainedForeignId('transport_route_stop_id');
            $table->dropColumn(['content_snapshot', 'content_hash', 'document_hash', 'pdf_sha256', 'template_version', 'signed_at', 'retention_until', 'version']);
        });
    }
};
