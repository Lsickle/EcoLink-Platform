<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Spec 015 (contracts §2 "signatures", research R6, T022): el manifiesto de
 * descargue del recorrido se genera al pesar, antes de saber quién firma.
 * `receiver_person_id` y `driver_signer_person_id` (NOT NULL en la Fase 5)
 * pasan a nullable y los llena el servicio de firmas con la persona de quien
 * firma como RECEIVER y como CARRIER.
 *
 * El flujo viejo de la Fase 5 (sin parada) sigue exigiendo las dos personas
 * desde la creación: CHECK `manifest_unloads_signer_people_check`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE manifest_unloads ALTER COLUMN receiver_person_id DROP NOT NULL');
        DB::statement('ALTER TABLE manifest_unloads ALTER COLUMN driver_signer_person_id DROP NOT NULL');
        DB::statement('ALTER TABLE manifest_unloads ADD CONSTRAINT manifest_unloads_signer_people_check CHECK (transport_route_stop_id IS NOT NULL OR (receiver_person_id IS NOT NULL AND driver_signer_person_id IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE manifest_unloads DROP CONSTRAINT IF EXISTS manifest_unloads_signer_people_check');
        DB::statement('ALTER TABLE manifest_unloads ALTER COLUMN receiver_person_id SET NOT NULL');
        DB::statement('ALTER TABLE manifest_unloads ALTER COLUMN driver_signer_person_id SET NOT NULL');
    }
};
