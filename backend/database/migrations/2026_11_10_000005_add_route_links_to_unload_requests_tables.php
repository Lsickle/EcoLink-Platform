<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 012 (R5, R16, decisión del usuario D4):
 *   - una Solicitud de Descargue activa por planta y recorrido (SC-006);
 *   - cada línea apunta al residuo programado y denormaliza la sede y el
 *     Generador dueño (inmutables), para que cada Generador vea solo lo suyo;
 *   - cada destinatario del correo de la cita guarda para qué Generador se
 *     armó el correo. La deduplicación pasa a ser por organización: un mismo
 *     correo en dos Generadores recibe dos correos, cada uno con lo suyo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('unload_requests', function (Blueprint $table) {
            $table->foreignId('transport_route_id')->nullable()->constrained('transport_routes')->nullOnDelete();
        });

        DB::statement(
            'CREATE UNIQUE INDEX unload_requests_route_branch_active_unique '
            .'ON unload_requests (transport_route_id, receiving_branch_id) '
            .'WHERE deleted_at IS NULL AND is_active = true AND transport_route_id IS NOT NULL'
        );

        Schema::table('unload_request_items', function (Blueprint $table) {
            $table->foreignId('transport_schedule_item_id')->nullable()->constrained('transport_schedule_items')->nullOnDelete();
            $table->foreignId('origin_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('generator_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();

            $table->index(['unload_request_id', 'generator_organization_id']);
            $table->index('generator_organization_id');
        });

        Schema::table('plant_reception_schedule_notification_recipients', function (Blueprint $table) {
            $table->foreignId('recipient_organization_id')->nullable()->constrained('organizations')->nullOnDelete();
        });

        DB::statement('DROP INDEX IF EXISTS prs_notification_recipients_email_unique');
        DB::statement(
            'CREATE UNIQUE INDEX prs_notification_recipients_email_unique '
            .'ON plant_reception_schedule_notification_recipients (notification_id, lower(email), COALESCE(recipient_organization_id, 0))'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS prs_notification_recipients_email_unique');
        DB::statement(
            'CREATE UNIQUE INDEX prs_notification_recipients_email_unique '
            .'ON plant_reception_schedule_notification_recipients (notification_id, lower(email))'
        );

        Schema::table('plant_reception_schedule_notification_recipients', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recipient_organization_id');
        });

        Schema::table('unload_request_items', function (Blueprint $table) {
            $table->dropIndex(['unload_request_id', 'generator_organization_id']);
            $table->dropIndex(['generator_organization_id']);
            $table->dropConstrainedForeignId('transport_schedule_item_id');
            $table->dropConstrainedForeignId('origin_branch_id');
            $table->dropConstrainedForeignId('generator_organization_id');
        });

        DB::statement('DROP INDEX IF EXISTS unload_requests_route_branch_active_unique');

        Schema::table('unload_requests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('transport_route_id');
        });
    }
};
