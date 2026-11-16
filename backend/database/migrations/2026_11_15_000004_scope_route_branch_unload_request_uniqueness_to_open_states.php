<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 016 (aclaración 22): un traspaso hacia un recorrido cuya Solicitud de
 * Descargue de esa planta ya está Rechazada, Recibida o Cerrada (externa)
 * abre una UR nueva para la planta en ese recorrido; la cerrada no se toca.
 *
 * El UNIQUE parcial `unload_requests_route_branch_active_unique` (spec 012,
 * SC-006: una UR activa por planta y recorrido) lo impedía: esas UR siguen
 * `is_active = true`. La regla pasa a ser "una UR ABIERTA por planta y
 * recorrido": se excluyen los estados finales REJECTED, EXTERNAL_CLOSED,
 * RECEIVED y CANCELLED (este último ya tenía `is_active = false`).
 *
 * El estado vive en `unload_request_status_id` (catálogo por organización),
 * y el predicado de un índice parcial no puede consultar otra tabla. Por eso
 * la unicidad la garantiza un trigger con candado transaccional por
 * (recorrido, planta) -- dos transacciones no pueden abrir a la vez -- que
 * responde con SQLSTATE 23505 (`unique_violation`), como el índice que
 * reemplaza (Laravel lo sigue viendo como `UniqueConstraintViolationException`).
 * Ninguno de esos estados tiene transición de salida en el workflow
 * `UNLOAD_REQUEST`, así que una UR cerrada no vuelve a abrirse.
 *
 * El índice queda como no único, con el mismo predicado, para las búsquedas
 * por planta y recorrido.
 *
 * La lista de estados cerrados del trigger es la de
 * `App\Models\UnloadRequest::CLOSED_STATUSES` (única fuente en PHP); si
 * cambia allí, hace falta una migración nueva que reemplace esta función.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('DROP INDEX IF EXISTS unload_requests_route_branch_active_unique');
        DB::statement(
            'CREATE INDEX unload_requests_route_branch_active_index '
            .'ON unload_requests (transport_route_id, receiving_branch_id) '
            .'WHERE deleted_at IS NULL AND is_active = true AND transport_route_id IS NOT NULL'
        );

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION unload_requests_route_branch_open_unique() RETURNS trigger AS $$
            BEGIN
                -- Estados cerrados: App\Models\UnloadRequest::CLOSED_STATUSES (mantener en sincronía).
                IF NEW.transport_route_id IS NULL OR NEW.deleted_at IS NOT NULL OR NEW.is_active IS NOT TRUE
                   OR EXISTS (SELECT 1 FROM unload_request_statuses s
                              WHERE s.id = NEW.unload_request_status_id
                                AND s.code IN ('REJECTED', 'EXTERNAL_CLOSED', 'RECEIVED', 'CANCELLED')) THEN
                    RETURN NEW;
                END IF;

                PERFORM pg_advisory_xact_lock(hashtextextended('unload_requests_route_branch_open:' || NEW.transport_route_id || ':' || NEW.receiving_branch_id, 0));

                IF EXISTS (
                    SELECT 1 FROM unload_requests u
                    JOIN unload_request_statuses s ON s.id = u.unload_request_status_id
                    WHERE u.transport_route_id = NEW.transport_route_id
                      AND u.receiving_branch_id = NEW.receiving_branch_id
                      AND u.id IS DISTINCT FROM NEW.id
                      AND u.deleted_at IS NULL
                      AND u.is_active = true
                      AND s.code NOT IN ('REJECTED', 'EXTERNAL_CLOSED', 'RECEIVED', 'CANCELLED')
                ) THEN
                    RAISE EXCEPTION 'unload_requests: ya hay una Solicitud de Descargue abierta para la planta % en el recorrido % (spec 016, aclaración 22)', NEW.receiving_branch_id, NEW.transport_route_id
                        USING ERRCODE = 'unique_violation', CONSTRAINT = 'unload_requests_route_branch_open_unique';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
            SQL);

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER unload_requests_route_branch_open_unique
            BEFORE INSERT OR UPDATE OF transport_route_id, receiving_branch_id, unload_request_status_id, is_active, deleted_at
            ON unload_requests
            FOR EACH ROW EXECUTE FUNCTION unload_requests_route_branch_open_unique();
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS unload_requests_route_branch_open_unique ON unload_requests');
        DB::unprepared('DROP FUNCTION IF EXISTS unload_requests_route_branch_open_unique()');
        DB::statement('DROP INDEX IF EXISTS unload_requests_route_branch_active_index');
        // Falla si ya conviven una UR cerrada y una abierta de la misma planta y
        // recorrido: el esquema anterior no las admite.
        DB::statement(
            'CREATE UNIQUE INDEX unload_requests_route_branch_active_unique '
            .'ON unload_requests (transport_route_id, receiving_branch_id) '
            .'WHERE deleted_at IS NULL AND is_active = true AND transport_route_id IS NOT NULL'
        );
    }
};
