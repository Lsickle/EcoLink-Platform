<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 028, /code-review 3: `waste_quantity_events.user_id` pasa a ON DELETE
 * RESTRICT. Con SET NULL, borrar un usuario chocaba con el trigger de solo
 * inserción; el historial de cantidades es legal y conserva a su autor. Para
 * las bases que ya corrieron `2026_12_01_000001` con SET NULL (esa migración
 * ya crea la FK con RESTRICT).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE waste_quantity_events DROP CONSTRAINT IF EXISTS waste_quantity_events_user_id_foreign');
        DB::statement('ALTER TABLE waste_quantity_events ADD CONSTRAINT waste_quantity_events_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT');
    }

    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 028: este rollback no se corre en producción.');
        }

        DB::statement('ALTER TABLE waste_quantity_events DROP CONSTRAINT IF EXISTS waste_quantity_events_user_id_foreign');
        DB::statement('ALTER TABLE waste_quantity_events ADD CONSTRAINT waste_quantity_events_user_id_foreign FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL');
    }
};
