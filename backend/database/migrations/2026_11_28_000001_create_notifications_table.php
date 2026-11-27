<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 024 (data-model §1, research R1, R3, R6 y R8; FR-001–FR-006,
 * RN-NOT-128/130/155/156): historial de correos, una fila por destinatario.
 * Nombre canónico `notifications` (esquema-bd punto 10) con forma reducida:
 * canal solo EMAIL, sin plantilla y con columnas propias (`mail_key`,
 * `mail_type`, `category`, `html_body`, `attachments`, `organization_id`).
 * El canal `database` de Laravel no se usa en el proyecto.
 *
 * Inmutable (trigger `notifications_immutable`): el envío solo cambia
 * `status`, `attempts`, `sent_at`, `failed_at`, `last_error` y `updated_at`;
 * las FK `SET NULL` (usuario, organización, aviso, quien reenvió) pueden
 * quedar en NULL al borrarse su fila. Excepción: una entrada creada por un
 * fallo ANTES de armar el correo (`subject = ''`) recibe su contenido una
 * vez, en el reintento que sí lo arma.
 *
 * Depuración (`ecolink.mail_prune = on`, `notifications:prune-mail-history`;
 * revisión de seguridad M3 y B5): borra solo filas de más de 12 meses y anula
 * solo `html_body` en filas de más de 90 días. Un reenvío queda sin enlace
 * (`parent_notification_id` SET NULL) cuando su original vence.
 *
 * `notification_send_id` (code review 6): id de la notificación de Laravel
 * (prefijo de `mail_key`), indexado para ubicar las entradas de un envío al
 * fallar; NULL en reenvíos.
 *
 * `recipient_kind` (M1): cómo se resolvió el destinatario -- USER (usuario
 * con ese correo), ORGANIZATION_EMAIL (correo de una organización) o ADDRESS
 * (dirección sin usuario) -- para revalidarlo al reenviar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->string('mail_key', 80)->unique();
            $table->string('notification_send_id', 80)->nullable()->index();
            $table->string('channel', 10)->default('EMAIL');
            $table->string('mail_type', 80);
            $table->string('category', 10);
            $table->foreignId('notification_event_id')->nullable()->constrained('notification_events')->nullOnDelete();
            $table->foreignId('recipient_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('recipient_email', 255);
            $table->string('recipient_kind', 20)->default('ADDRESS');
            $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
            $table->string('subject', 255);
            $table->text('text_body');
            $table->text('html_body')->nullable();
            $table->jsonb('attachments')->default(DB::raw("'[]'::jsonb"));
            $table->string('status', 10);
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->foreignId('parent_notification_id')->nullable()->constrained('notifications')->nullOnDelete();
            $table->foreignId('triggered_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('status');
            $table->index('recipient_email');
            $table->index('mail_type');
            $table->index('parent_notification_id');
        });

        DB::statement('CREATE INDEX notifications_created_at_index ON notifications (created_at DESC)');
        DB::statement('CREATE INDEX notifications_status_created_at_index ON notifications (status, created_at)');
        DB::statement('CREATE INDEX notifications_organization_created_at_index ON notifications (organization_id, created_at)');

        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_channel_check CHECK (channel = 'EMAIL')");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_category_check CHECK (category IN ('BUSINESS','ACCOUNT'))");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_status_check CHECK (status IN ('QUEUED','SENT','FAILED'))");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_html_business_check CHECK (html_body IS NULL OR category = 'BUSINESS')");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_recipient_kind_check CHECK (recipient_kind IN ('USER','ORGANIZATION_EMAIL','ADDRESS'))");
        DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_attempts_check CHECK (attempts >= 0)');
        DB::statement('ALTER TABLE notifications ADD CONSTRAINT notifications_parent_check CHECK (parent_notification_id IS NULL OR parent_notification_id <> id)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION notifications_guard() RETURNS trigger AS $$
            DECLARE
                mutable text[] := ARRAY['status','attempts','sent_at','failed_at','last_error','updated_at'];
                nullable_fk text[] := ARRAY['notification_event_id','recipient_user_id','organization_id','triggered_by_user_id','parent_notification_id'];
                content text[] := ARRAY['subject','text_body','html_body','attachments','mail_type','category','notification_event_id','recipient_user_id','recipient_kind','organization_id'];
                pruning boolean := current_setting('ecolink.mail_prune', true) = 'on';
                old_row jsonb;
                new_row jsonb;
                column_name text;
            BEGIN
                IF TG_OP = 'TRUNCATE' THEN
                    RAISE EXCEPTION 'notifications: solo la depuración borra (spec 024, FR-004/FR-006)';
                END IF;

                -- B5: solo la depuración y solo lo que ya cumplió 12 meses.
                IF TG_OP = 'DELETE' THEN
                    IF pruning AND OLD.created_at < now() - interval '12 months' THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'notifications: solo la depuración borra (spec 024, FR-004/FR-006)';
                END IF;

                old_row := to_jsonb(OLD) - mutable;
                new_row := to_jsonb(NEW) - mutable;

                -- Contenido pendiente: la entrada nació de un fallo antes de armar el correo.
                IF OLD.subject = '' AND OLD.text_body = '' THEN
                    old_row := old_row - content;
                    new_row := new_row - content;
                END IF;

                -- Las FK SET NULL pueden quedar en NULL al borrarse su fila.
                FOREACH column_name IN ARRAY nullable_fk LOOP
                    IF (to_jsonb(NEW) -> column_name) = 'null'::jsonb THEN
                        old_row := old_row - column_name;
                        new_row := new_row - column_name;
                    END IF;
                END LOOP;

                -- M3: la depuración anula el HTML de más de 90 días (y solo eso).
                IF pruning AND NEW.html_body IS NULL AND OLD.created_at < now() - interval '90 days' THEN
                    old_row := old_row - 'html_body';
                    new_row := new_row - 'html_body';
                END IF;

                IF old_row IS DISTINCT FROM new_row THEN
                    RAISE EXCEPTION 'notifications: solo cambia el estado del envío (spec 024, FR-004)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER notifications_immutable
                BEFORE UPDATE OR DELETE ON notifications
                FOR EACH ROW EXECUTE FUNCTION notifications_guard();

            CREATE TRIGGER notifications_no_truncate
                BEFORE TRUNCATE ON notifications
                FOR EACH STATEMENT EXECUTE FUNCTION notifications_guard();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
        DB::unprepared('DROP FUNCTION IF EXISTS notifications_guard();');
    }
};
