<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 029 (B5, revisión de seguridad; FR-003, FR-005, SC-001): defensa en
 * profundidad de `CertificateService::sign()`. Cuando `issued_at` pasa de
 * NULL a no nulo, el UPDATE se rechaza si no están las tres casillas
 * (OPERATIONS, PLANT_DIRECTION, LOGISTICS) en `certificate_signatures`,
 * aunque la fila traiga un firmante único (N4: desde la 029 nada se emite
 * con una sola firma). Los ya emitidos no pasan por aquí (FR-010).
 *
 * Rollback: quita el trigger y su función.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificates_issue_requires_three_signatures() RETURNS trigger AS $$
            BEGIN
                IF OLD.issued_at IS NULL AND NEW.issued_at IS NOT NULL AND (
                    SELECT count(DISTINCT s.slot)
                    FROM certificate_signatures s
                    WHERE s.certificate_id = NEW.id
                      AND s.slot IN ('OPERATIONS', 'PLANT_DIRECTION', 'LOGISTICS')
                ) < 3 THEN
                    RAISE EXCEPTION 'certificates: un certificado se emite con las tres firmas (spec 029, B5)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificates_issue_requires_three_signatures
                BEFORE UPDATE ON certificates
                FOR EACH ROW EXECUTE FUNCTION certificates_issue_requires_three_signatures();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS certificates_issue_requires_three_signatures ON certificates;
            DROP FUNCTION IF EXISTS certificates_issue_requires_three_signatures();
        SQL);
    }
};
