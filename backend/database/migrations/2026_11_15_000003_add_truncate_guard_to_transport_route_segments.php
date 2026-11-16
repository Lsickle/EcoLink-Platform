<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 016 (T020, revisión de seguridad B3; FR-011): el trigger de
 * `2026_11_15_000001` rechaza UPDATE y DELETE por fila, pero TRUNCATE no
 * dispara triggers de fila. Se agrega uno de sentencia que reutiliza la misma
 * función, para que los tramos del recorrido sigan siendo solo inserción.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TRIGGER transport_route_segments_no_truncate
                BEFORE TRUNCATE ON transport_route_segments
                FOR EACH STATEMENT EXECUTE FUNCTION transport_route_segments_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS transport_route_segments_no_truncate ON transport_route_segments;');
    }
};
