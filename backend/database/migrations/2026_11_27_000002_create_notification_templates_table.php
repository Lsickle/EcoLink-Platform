<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 023 (data-model §2, research R1, R2, R6): texto vigente de la bandeja
 * de cada aviso (nombre canónico `notification_templates`). Una fila por
 * aviso y canal; el canal es solo IN_APP (Clarification 14: los correos se
 * quedan en código). `version` es la llave de concurrencia (FR-015).
 *
 * Datos (FR-009): una plantilla v1 por aviso con su texto por defecto
 * actual, sin autor; nada visible cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_templates', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('notification_event_id')->constrained('notification_events')->restrictOnDelete();
            $table->string('channel', 10)->default('IN_APP');
            $table->string('title', 200);
            $table->string('body', 500);
            $table->integer('version')->default(1);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['notification_event_id', 'channel']);
        });

        DB::statement("ALTER TABLE notification_templates ADD CONSTRAINT notification_templates_channel_check CHECK (channel = 'IN_APP')");
        DB::statement('ALTER TABLE notification_templates ADD CONSTRAINT notification_templates_version_check CHECK (version >= 1)');

        $this->backfill();
    }

    /** Idempotente; también lo usa el test del esquema. */
    public function backfill(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO notification_templates (notification_event_id, channel, title, body, version, created_at, updated_at)
            SELECT e.id, 'IN_APP', e.default_title, e.default_body, 1, now(), now()
            FROM notification_events e
            WHERE NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.notification_event_id = e.id AND t.channel = 'IN_APP')
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_templates');
    }
};
