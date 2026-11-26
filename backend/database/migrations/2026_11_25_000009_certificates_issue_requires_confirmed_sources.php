<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 021 (T042 H1, revisión de seguridad 2026-11-25; FR-022, ECO-441):
 * defensa en profundidad de `CertificateService::issue()`
 * (`SOURCES_NOT_CONFIRMED`). Cuando `issued_at` pasa de NULL a no nulo, el
 * UPDATE se rechaza si alguna fuente del certificado
 * (`certificate_item_sources` → `weight_distribution_lines`) pertenece a una
 * distribución anulada o no confirmada (sin `confirmed_at`, con
 * `annulled_at` o con un estado distinto de CONFIRMED). Lee `annulled_at`
 * por `to_jsonb` por la misma razón que `weight_distributions_not_certified`
 * (el rollback de `2026_11_24_000001` quita la columna).
 *
 * Rollback: quita el trigger y su función.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificates_issue_requires_confirmed_sources() RETURNS trigger AS $$
            BEGIN
                IF OLD.issued_at IS NULL AND NEW.issued_at IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM certificate_items i
                    JOIN certificate_item_sources s ON s.certificate_item_id = i.id
                    JOIN weight_distribution_lines l ON l.id = s.weight_distribution_line_id
                    JOIN weight_distributions d ON d.id = l.weight_distribution_id
                    JOIN weight_distribution_statuses st ON st.id = d.weight_distribution_status_id
                    WHERE i.certificate_id = NEW.id
                      AND (d.confirmed_at IS NULL
                           OR (to_jsonb(d) ->> 'annulled_at') IS NOT NULL
                           OR st.code <> 'CONFIRMED')
                ) THEN
                    RAISE EXCEPTION 'certificates: una fuente del certificado pertenece a una distribución anulada o sin confirmar (spec 021, FR-022, ECO-441)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificates_issue_requires_confirmed_sources
                BEFORE UPDATE ON certificates
                FOR EACH ROW EXECUTE FUNCTION certificates_issue_requires_confirmed_sources();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS certificates_issue_requires_confirmed_sources ON certificates;
            DROP FUNCTION IF EXISTS certificates_issue_requires_confirmed_sources();
        SQL);
    }
};
