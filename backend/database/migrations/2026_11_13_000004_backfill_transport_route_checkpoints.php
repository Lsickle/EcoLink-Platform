<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 014 (FR-026, aclaración 14, research R9): los recorridos que ya
 * estaban En ruta (EJEC) o Finalizados (FIN) al desplegar reciben las marcas
 * de paso que les faltan, con las horas que ya existen:
 *   - la salida del punto de inicio con `started_at`;
 *   - la llegada y la salida de cada parada COLLECTED, NOT_COLLECTED o
 *     UNLOADED con su `executed_at` (SKIPPED y CANCELLED no llevan marcas).
 * Quedan como "completada al desplegar": `source = 'BACKFILL'` y sin autor.
 * Idempotente: no inserta si ya hay una marca vigente del mismo punto y tipo.
 * Los manifiestos no se tocan (su contenido está congelado con huella).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(self::START_DEPARTURE_SQL);
        DB::statement(self::STOP_CHECKPOINTS_SQL);
    }

    public function down(): void
    {
        // El backfill no se revierte: las marcas son solo inserción (RN-187)
        // y la tabla la elimina la migración que la crea.
    }

    public const START_DEPARTURE_SQL = <<<'SQL'
        INSERT INTO transport_route_checkpoints
            (tenant_organization_id, transport_route_id, transport_route_stop_id, checkpoint_type, recorded_at, recorded_by, source, created_at)
        SELECT r.organization_id, r.id, NULL, 'DEPARTURE', r.started_at, NULL, 'BACKFILL', now()
        FROM transport_routes r
        JOIN transport_statuses s ON s.id = r.transport_status_id
        WHERE s.code IN ('EJEC', 'FIN')
          AND r.started_at IS NOT NULL
          AND NOT EXISTS (
                SELECT 1 FROM transport_route_checkpoints c
                WHERE c.transport_route_id = r.id
                  AND c.transport_route_stop_id IS NULL
                  AND c.checkpoint_type = 'DEPARTURE'
                  AND c.voided_at IS NULL
          )
        SQL;

    public const STOP_CHECKPOINTS_SQL = <<<'SQL'
        INSERT INTO transport_route_checkpoints
            (tenant_organization_id, transport_route_id, transport_route_stop_id, checkpoint_type, recorded_at, recorded_by, source, created_at)
        SELECT r.organization_id, r.id, st.id, t.checkpoint_type, st.executed_at, NULL, 'BACKFILL', now()
        FROM transport_route_stops st
        JOIN transport_routes r ON r.id = st.transport_route_id
        JOIN transport_statuses s ON s.id = r.transport_status_id
        CROSS JOIN (VALUES ('ARRIVAL'), ('DEPARTURE')) AS t(checkpoint_type)
        WHERE s.code IN ('EJEC', 'FIN')
          AND st.execution_status IN ('COLLECTED', 'NOT_COLLECTED', 'UNLOADED')
          AND st.executed_at IS NOT NULL
          AND NOT EXISTS (
                SELECT 1 FROM transport_route_checkpoints c
                WHERE c.transport_route_id = r.id
                  AND c.transport_route_stop_id = st.id
                  AND c.checkpoint_type = t.checkpoint_type
                  AND c.voided_at IS NULL
          )
        SQL;
};
