<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 016 (T004, data-model §1, research R1): los recorridos que ya estaban
 * En ruta (EJEC) o Finalizados (FIN) al desplegar reciben su tramo START con
 * `started_at` y los recursos actuales del recorrido. Quedan como
 * "completado al desplegar": `source = 'BACKFILL'` y sin autor. Idempotente:
 * no inserta si el recorrido ya tiene algún tramo. Sin `started_at` no hay
 * desde cuándo contar y no se inserta.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(self::START_SEGMENT_SQL);
    }

    public function down(): void
    {
        // El backfill no se revierte: los tramos son solo inserción (FR-011)
        // y la tabla la elimina la migración que la crea.
    }

    public const START_SEGMENT_SQL = <<<'SQL'
        INSERT INTO transport_route_segments
            (tenant_organization_id, transport_route_id, sequence, kind, vehicle_id, transport_personnel_id,
             assistant_personnel_id, started_at, recorded_by, reason, source, created_at)
        SELECT r.organization_id, r.id, 1, 'START', r.vehicle_id, r.transport_personnel_id,
               r.assistant_personnel_id, r.started_at, NULL, NULL, 'BACKFILL', now()
        FROM transport_routes r
        JOIN transport_statuses s ON s.id = r.transport_status_id
        WHERE r.route_kind = 'TRIP'
          AND s.code IN ('EJEC', 'FIN')
          AND r.started_at IS NOT NULL
          AND r.vehicle_id IS NOT NULL
          AND r.transport_personnel_id IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM transport_route_segments g WHERE g.transport_route_id = r.id)
        SQL;
};
