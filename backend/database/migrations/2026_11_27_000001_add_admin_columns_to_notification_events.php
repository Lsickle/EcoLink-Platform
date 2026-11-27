<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 023 (data-model §1, research R1, R2, R4, R5): `notification_events`
 * pasa a tener partes administradas por el staff (`is_active`,
 * `criticality`) y partes del sistema que escribe el seeder
 * (`exposed_variables`, `recipient_mode`, textos por defecto).
 *
 *   - `exposed_variables` (forma canónica de esquema-bd punto 10):
 *     `[{name, description, example}]`.
 *   - `recipient_mode`: ORGANIZATION_PERMISSION (admite roles para la
 *     bandeja) o FIXED. Arranca FIXED; `NotificationEventSeeder` (que se
 *     corre al desplegar) escribe el de cada aviso.
 *   - CHECK: un aviso CRITICAL no puede estar inactivo (FR-003).
 *
 * Datos (FR-009, Clarification 6): todos activos y los críticos iniciales.
 */
return new class extends Migration
{
    /** Clarification 6: críticos iniciales; de recepción solo la cita programada (decisión del usuario, 2026-11-26). */
    public const INITIAL_CRITICAL = [
        'certificate.available', 'certificate.pending_enablement', 'conciliation.awaiting_response',
        'weight_distribution.pending', 'manifest_load.signed', 'reception.scheduled',
        // Revisión de seguridad M1 (decisión del usuario 2026-11-26): un vínculo nuevo debe verse siempre.
        'relationship.created',
    ];

    public function up(): void
    {
        Schema::table('notification_events', function (Blueprint $table) {
            $table->jsonb('exposed_variables')->default(DB::raw("'[]'::jsonb"));
            $table->string('recipient_mode', 30)->default('FIXED');
        });

        DB::statement("ALTER TABLE notification_events ADD CONSTRAINT notification_events_recipient_mode_check CHECK (recipient_mode IN ('ORGANIZATION_PERMISSION','FIXED'))");

        $this->backfill();

        DB::statement("ALTER TABLE notification_events ADD CONSTRAINT notification_events_critical_active_check CHECK (NOT (criticality = 'CRITICAL' AND is_active = false))");
    }

    /** Idempotente; también lo usa el test del esquema. */
    public function backfill(): void
    {
        DB::table('notification_events')->where('is_active', false)->update(['is_active' => true]);
        DB::table('notification_events')->whereIn('code', self::INITIAL_CRITICAL)->update(['criticality' => 'CRITICAL']);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE notification_events DROP CONSTRAINT IF EXISTS notification_events_critical_active_check');
        DB::statement('ALTER TABLE notification_events DROP CONSTRAINT IF EXISTS notification_events_recipient_mode_check');

        Schema::table('notification_events', function (Blueprint $table) {
            $table->dropColumn(['exposed_variables', 'recipient_mode']);
        });

        DB::table('notification_events')->where('criticality', 'CRITICAL')->update(['criticality' => 'NORMAL']);
    }
};
