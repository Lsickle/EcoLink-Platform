<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 010 (research R3, data-model.md, FR-017): registro de cada envío de
// "Notificar agendamiento" y del resultado por destinatario. Antes no había
// ningún mecanismo para saber si un correo falló; `failed_jobs` no se puede
// consultar desde la interfaz ni asociar a la cita.
//
// - `plant_reception_schedule_notifications`: un envío (`kind` SCHEDULED /
//   CHANGED / CANCELLED), con el horario notificado y, si es un cambio, el
//   anterior. FK a la cita RESTRICT: el historial de envíos no se pierde.
// - `plant_reception_schedule_notification_recipients`: un destinatario por
//   correo (único sin distinguir mayúsculas), con `source` (de dónde salió) y
//   `status` QUEUED / SENT / FAILED. CASCADE desde la notificación.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plant_reception_schedule_notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique()->default(DB::raw('gen_random_uuid()'));
            // T033h (S3): RESTRICT, no CASCADE -- borrar la organización no debe
            // borrar en silencio el historial de envíos a terceros.
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('plant_reception_schedule_id')->constrained('plant_reception_schedules')->restrictOnDelete();
            $table->string('kind', 20);
            $table->timestampTz('slot_start_at');
            $table->timestampTz('slot_end_at');
            $table->timestampTz('previous_start_at')->nullable();
            $table->timestampTz('previous_end_at')->nullable();
            $table->foreignId('notified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('notified_at')->useCurrent();
            // Decisión 17 (T033g): entrada creada al migrar una cita Confirmada
            // del flujo anterior (sin destinatarios ni autor, `notified_by` NULL).
            $table->boolean('is_migrated')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();

            $table->index(['plant_reception_schedule_id', 'notified_at']);
        });

        Schema::create('plant_reception_schedule_notification_recipients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('notification_id')->constrained('plant_reception_schedule_notifications')->cascadeOnDelete();
            $table->string('email', 255);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20);
            $table->string('status', 20)->default('QUEUED');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('failed_at')->nullable();
            $table->string('error', 500)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        // Sin direcciones repetidas en un mismo envío (FR-014, SC-002).
        DB::statement(
            'CREATE UNIQUE INDEX prs_notification_recipients_email_unique '.
            'ON plant_reception_schedule_notification_recipients (notification_id, lower(email))'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('plant_reception_schedule_notification_recipients');
        Schema::dropIfExists('plant_reception_schedule_notifications');
    }
};
