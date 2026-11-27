<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 023 (data-model §3 y §4, research R5 y R6):
 *
 *   - `notification_template_recipients` (nombre canónico): roles que ven el
 *     aviso en la bandeja (FR-010). Vacía = todos los del permiso.
 *   - `notification_template_versions`: instantánea completa de cada cambio
 *     (texto, activación, criticidad, roles), solo inserción (FR-013).
 *
 * Datos: versión 1 `MIGRATION` de cada plantilla, sin autor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_template_recipients', function (Blueprint $table) {
            $table->foreignId('notification_template_id')->constrained('notification_templates')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();

            $table->primary(['notification_template_id', 'role_id']);
        });

        Schema::create('notification_template_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_template_id')->constrained('notification_templates')->restrictOnDelete();
            $table->integer('version');
            $table->string('title', 200);
            $table->string('body', 500);
            $table->boolean('is_active');
            $table->string('criticality', 10);
            $table->jsonb('role_ids')->default(DB::raw("'[]'::jsonb"));
            $table->string('reason', 10);
            $table->integer('restored_from_version')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['notification_template_id', 'version']);
        });

        DB::statement("ALTER TABLE notification_template_versions ADD CONSTRAINT notification_template_versions_reason_check CHECK (reason IN ('MIGRATION','EDIT','RESTORE'))");
        DB::statement("ALTER TABLE notification_template_versions ADD CONSTRAINT notification_template_versions_criticality_check CHECK (criticality IN ('LOW','NORMAL','HIGH','CRITICAL'))");
        DB::statement("ALTER TABLE notification_template_versions ADD CONSTRAINT notification_template_versions_restore_check CHECK ((reason = 'RESTORE') = (restored_from_version IS NOT NULL))");

        // `created_by` es nullOnDelete: borrar un usuario dispararía un UPDATE.
        // Se permite solo ese caso (poner created_by en NULL); lo demás falla.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION notification_template_versions_append_only() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'UPDATE'
                    AND NEW.created_by IS NULL AND OLD.created_by IS NOT NULL
                    AND (to_jsonb(NEW) - 'created_by') = (to_jsonb(OLD) - 'created_by') THEN
                    RETURN NEW;
                END IF;
                RAISE EXCEPTION 'notification_template_versions: solo inserción (spec 023, FR-013)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER notification_template_versions_append_only
                BEFORE UPDATE OR DELETE ON notification_template_versions
                FOR EACH ROW EXECUTE FUNCTION notification_template_versions_append_only();

            -- Revisión de seguridad B3: TRUNCATE no dispara los triggers por fila.
            CREATE TRIGGER notification_template_versions_no_truncate
                BEFORE TRUNCATE ON notification_template_versions
                FOR EACH STATEMENT EXECUTE FUNCTION notification_template_versions_append_only();
        SQL);

        $this->backfill();
    }

    /** Idempotente; también lo usa el test del esquema. */
    public function backfill(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO notification_template_versions (notification_template_id, version, title, body, is_active, criticality, role_ids, reason, created_at)
            SELECT t.id, t.version, t.title, t.body, e.is_active, e.criticality, '[]'::jsonb, 'MIGRATION', now()
            FROM notification_templates t
            JOIN notification_events e ON e.id = t.notification_event_id
            WHERE NOT EXISTS (SELECT 1 FROM notification_template_versions v WHERE v.notification_template_id = t.id)
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_template_versions');
        DB::unprepared('DROP FUNCTION IF EXISTS notification_template_versions_append_only();');
        Schema::dropIfExists('notification_template_recipients');
    }
};
