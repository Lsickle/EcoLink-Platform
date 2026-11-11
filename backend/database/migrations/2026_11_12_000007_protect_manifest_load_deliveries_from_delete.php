<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 013, cuarta ronda (parte de B3, decisión del usuario 2026-11-10;
 * RN-180, RN-MAN-021): el registro de envíos es evidencia y no se borra.
 *   - `manifest_load_delivery_recipients.delivery_id` deja `ON DELETE
 *     CASCADE` y pasa a RESTRICT;
 *   - un trigger rechaza DELETE en las dos tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE manifest_load_delivery_recipients DROP CONSTRAINT manifest_load_delivery_recipients_delivery_id_foreign');
        DB::statement('ALTER TABLE manifest_load_delivery_recipients ADD CONSTRAINT manifest_load_delivery_recipients_delivery_id_foreign FOREIGN KEY (delivery_id) REFERENCES manifest_load_deliveries (id) ON DELETE RESTRICT');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION manifest_load_deliveries_no_delete() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION '%: el registro de envíos no se borra (RN-180)', TG_TABLE_NAME;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER manifest_load_deliveries_no_delete
                BEFORE DELETE ON manifest_load_deliveries
                FOR EACH ROW EXECUTE FUNCTION manifest_load_deliveries_no_delete();

            CREATE TRIGGER manifest_load_delivery_recipients_no_delete
                BEFORE DELETE ON manifest_load_delivery_recipients
                FOR EACH ROW EXECUTE FUNCTION manifest_load_deliveries_no_delete();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS manifest_load_delivery_recipients_no_delete ON manifest_load_delivery_recipients; DROP TRIGGER IF EXISTS manifest_load_deliveries_no_delete ON manifest_load_deliveries; DROP FUNCTION IF EXISTS manifest_load_deliveries_no_delete();');
        DB::statement('ALTER TABLE manifest_load_delivery_recipients DROP CONSTRAINT manifest_load_delivery_recipients_delivery_id_foreign');
        DB::statement('ALTER TABLE manifest_load_delivery_recipients ADD CONSTRAINT manifest_load_delivery_recipients_delivery_id_foreign FOREIGN KEY (delivery_id) REFERENCES manifest_load_deliveries (id) ON DELETE CASCADE');
    }
};
