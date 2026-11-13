<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 014 (data-model §3, research R10, T006; FR-030, FR-035): residuo
 * adicional incluido en el punto a solicitud del Generador, y su retiro
 * antes de Recogido. Gap de esquema declarado (no está en `esquema-bd`).
 *
 * FKs a `users` y a la parada con RESTRICT (data-model no fija la regla):
 * SET NULL dejaría la marca incompleta y violaría los CHECKs de todo o nada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('waste_service_request_items', function (Blueprint $table) {
            $table->timestampTz('added_on_site_at')->nullable();
            $table->foreignId('added_on_site_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('added_on_site_stop_id')->nullable()->constrained('transport_route_stops')->restrictOnDelete();
            $table->boolean('on_site_plant_warning')->default(false);
            $table->timestampTz('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('withdrawal_reason')->nullable();
        });

        DB::statement('ALTER TABLE waste_service_request_items ADD CONSTRAINT waste_service_request_items_added_on_site_check CHECK ((added_on_site_at IS NULL) = (added_on_site_by IS NULL) AND (added_on_site_at IS NULL) = (added_on_site_stop_id IS NULL))');
        DB::statement('ALTER TABLE waste_service_request_items ADD CONSTRAINT waste_service_request_items_withdrawn_check CHECK ((withdrawn_at IS NULL) = (withdrawn_by IS NULL) AND (withdrawn_at IS NULL) = (withdrawal_reason IS NULL) AND (withdrawn_at IS NULL OR added_on_site_at IS NOT NULL))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE waste_service_request_items DROP CONSTRAINT IF EXISTS waste_service_request_items_withdrawn_check');
        DB::statement('ALTER TABLE waste_service_request_items DROP CONSTRAINT IF EXISTS waste_service_request_items_added_on_site_check');

        Schema::table('waste_service_request_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('added_on_site_by');
            $table->dropConstrainedForeignId('added_on_site_stop_id');
            $table->dropConstrainedForeignId('withdrawn_by');
            $table->dropColumn(['added_on_site_at', 'on_site_plant_warning', 'withdrawn_at', 'withdrawal_reason']);
        });
    }
};
