<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 022 (data-model §2, research R1, R3, R4, R5, R7): la bandeja, una
 * fila por usuario y evento (FR-001, FR-003). No es la tabla `notifications`
 * canónica (registro de envíos de correo, spec 024) ni la del canal
 * `database` de Laravel.
 *
 * - UNIQUE (`event_key`, `user_id`): idempotencia (FR-003).
 * - `href` relativo (R5): empieza por `/` y no por `//`.
 * - archivada => leída (FR-011).
 * - Sin `updated_at`: solo cambian `read_at` y `archived_at`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inbox_notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('notification_event_id')->constrained('notification_events')->restrictOnDelete();
            $table->string('permission_code', 100)->nullable();
            $table->string('event_key', 200);
            $table->string('title', 200);
            $table->string('body', 500);
            $table->string('entity_type', 60)->nullable();
            $table->uuid('entity_uuid')->nullable();
            $table->string('href', 300)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('archived_at')->nullable();

            $table->unique(['event_key', 'user_id']);
            $table->index('read_at');
            $table->index('archived_at');
        });

        DB::statement("ALTER TABLE inbox_notifications ADD CONSTRAINT inbox_notifications_href_check CHECK (href IS NULL OR (href LIKE '/%' AND href NOT LIKE '//%'))");
        DB::statement('ALTER TABLE inbox_notifications ADD CONSTRAINT inbox_notifications_archived_read_check CHECK (archived_at IS NULL OR read_at IS NOT NULL)');
        DB::statement('CREATE INDEX inbox_notifications_user_created_index ON inbox_notifications (user_id, created_at DESC)');
        DB::statement('CREATE INDEX inbox_notifications_unread_index ON inbox_notifications (user_id) WHERE read_at IS NULL AND archived_at IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('inbox_notifications');
    }
};
