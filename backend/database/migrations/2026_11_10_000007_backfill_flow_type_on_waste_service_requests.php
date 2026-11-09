<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 012 (research R2): toda solicitud que ya no está en Borrador recibe
 * el `flow_type` con la regla vigente de la spec 011:
 *   - sin destinatario (filas viejas o basura de factories) o destinatario
 *     igual al Gestor: DIRECT;
 *   - TODOS sus ítems evaluados por delegación del destinatario: DELEGATED;
 *   - si no: CHAIN.
 * Las filas en Borrador quedan NULL (lo fija `submit()`).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(self::BACKFILL_SQL);
    }

    public function down(): void
    {
        // El backfill no se revierte: la columna la elimina la migración anterior.
    }

    public const BACKFILL_SQL = <<<'SQL'
        UPDATE waste_service_requests wsr
        SET flow_type = CASE
            WHEN wsr.counterparty_organization_id IS NULL
                 OR wsr.gestor_organization_id IS NULL
                 OR wsr.counterparty_organization_id = wsr.gestor_organization_id THEN 'DIRECT'
            WHEN EXISTS (
                    SELECT 1 FROM waste_service_request_items i
                    WHERE i.service_request_id = wsr.id AND i.deleted_at IS NULL
                 )
                 AND NOT EXISTS (
                    SELECT 1 FROM waste_service_request_items i
                    LEFT JOIN waste_treatment_approvals a ON a.id = i.waste_treatment_approval_id
                    WHERE i.service_request_id = wsr.id AND i.deleted_at IS NULL
                      AND (a.id IS NULL OR a.delegated_by_organization_id IS DISTINCT FROM wsr.counterparty_organization_id)
                 ) THEN 'DELEGATED'
            ELSE 'CHAIN'
        END
        FROM service_statuses s
        WHERE s.id = wsr.service_status_id
          AND s.code <> 'DRAFT'
          AND wsr.flow_type IS NULL
        SQL;
};
