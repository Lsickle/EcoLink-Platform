<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (data-model §7, research R7 y R13, T003):
 *
 *   - `document_sequences` admite `CERTIFICATE` (FR-008, Clarification 11):
 *     serie global `CER-AAAA-NNNNNN` bajo la organización plataforma
 *     (`DocumentSequence::next`). Mismo DROP/ADD que la spec 019.
 *   - `weight_distributions_not_certified` (FR-022, ECO-441, Clarification
 *     13): defensa en profundidad de `WeightDistributionService::
 *     assertNotCertified()`. Una distribución no pasa a anulada si alguna de
 *     sus líneas está en `certificate_item_sources` de un certificado
 *     emitido no revocado. Con solo un borrador, la anulación sigue (el
 *     servicio lo descarta). Lee `annulled_at` por `to_jsonb` para no
 *     depender de la columna (el rollback de `2026_11_24_000001` la quita).
 *
 * Rollback: quita el trigger y restaura el CHECK de la 019 (NOT VALID si ya
 * hay filas CERTIFICATE).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD','CONCILIATION','CERTIFICATE'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION weight_distributions_not_certified() RETURNS trigger AS $$
            BEGIN
                -- Por to_jsonb y no OLD.annulled_at: el test de rollback de la 020 quita la columna con este trigger vivo.
                IF (to_jsonb(OLD) ->> 'annulled_at') IS NULL AND (to_jsonb(NEW) ->> 'annulled_at') IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM weight_distribution_lines l
                    JOIN certificate_item_sources s ON s.weight_distribution_line_id = l.id
                    JOIN certificate_items i ON i.id = s.certificate_item_id
                    JOIN certificates c ON c.id = i.certificate_id
                    WHERE l.weight_distribution_id = NEW.id
                      AND c.issued_at IS NOT NULL
                      AND c.revoked_at IS NULL
                ) THEN
                    RAISE EXCEPTION 'weight_distributions: la distribución respalda un certificado emitido vigente; primero se revoca (spec 021, FR-022, ECO-441)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER weight_distributions_not_certified
                BEFORE UPDATE ON weight_distributions
                FOR EACH ROW EXECUTE FUNCTION weight_distributions_not_certified();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS weight_distributions_not_certified ON weight_distributions;
            DROP FUNCTION IF EXISTS weight_distributions_not_certified();
        SQL);

        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD','CONCILIATION')) NOT VALID");
    }
};
