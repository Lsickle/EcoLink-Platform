<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 024 (data-model §2, research R1 y R6; FR-002, FR-004, RN-NOT-152–155,
 * RN-180): línea de tiempo de la evidencia de cada entrada de
 * `notifications` (en cola, cada intento, aceptado por el servidor de correo
 * o fallido con el motivo). Solo inserción; se borra únicamente en cascada
 * desde la depuración (`ecolink.mail_prune = on`). Rebotes y aperturas
 * quedan fuera (Clarification 3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_id')->constrained('notifications')->cascadeOnDelete();
            $table->string('event_type', 10);
            $table->smallInteger('attempt')->default(0);
            $table->timestampTz('occurred_at')->useCurrent();
            $table->string('external_message_id', 255)->nullable();
            $table->string('error_message', 500)->nullable();

            $table->index(['notification_id', 'id']);
        });

        DB::statement("ALTER TABLE notification_deliveries ADD CONSTRAINT notification_deliveries_event_type_check CHECK (event_type IN ('QUEUED','ATTEMPT','ACCEPTED','FAILED'))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION notification_deliveries_append_only() RETURNS trigger AS $$
            BEGIN
                -- Solo en cascada de la depuración: la entrada ya no existe o venció (B5).
                IF TG_OP = 'DELETE' AND current_setting('ecolink.mail_prune', true) = 'on'
                    AND NOT EXISTS (
                        SELECT 1 FROM notifications n
                        WHERE n.id = OLD.notification_id AND n.created_at >= now() - interval '12 months'
                    ) THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'notification_deliveries: solo inserción (spec 024, FR-004)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER notification_deliveries_append_only
                BEFORE UPDATE OR DELETE ON notification_deliveries
                FOR EACH ROW EXECUTE FUNCTION notification_deliveries_append_only();

            CREATE TRIGGER notification_deliveries_no_truncate
                BEFORE TRUNCATE ON notification_deliveries
                FOR EACH STATEMENT EXECUTE FUNCTION notification_deliveries_append_only();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_deliveries');
        DB::unprepared('DROP FUNCTION IF EXISTS notification_deliveries_append_only();');
    }
};
