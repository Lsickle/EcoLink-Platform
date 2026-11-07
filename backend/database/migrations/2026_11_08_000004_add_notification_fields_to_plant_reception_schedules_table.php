<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Spec 010 (research R1, data-model.md): la cita de recepción la programa solo
// la planta receptora (decisión 1) y se notifica por correo (decisiones 7 y 8).
// Aditiva sobre `plant_reception_schedules`:
//   - `has_unnotified_changes`: la cita Programada se movió y el Generador
//     todavía no lo sabe (FR-005);
//   - `last_notified_*`: cuándo, quién y QUÉ horario se notificó por última
//     vez -- es el "horario anterior" del correo de cambio (FR-015);
//   - `cancelled_*`: cancelación de una cita Programada (decisión 13, FR-018).
// `status` sigue siendo VARCHAR sin CHECK: los estados nuevos (DRAFT,
// SCHEDULED, CANCELLED) no requieren cambio de esquema.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plant_reception_schedules', function (Blueprint $table) {
            $table->boolean('has_unnotified_changes')->default(false)->after('status');
            $table->timestampTz('last_notified_at')->nullable()->after('has_unnotified_changes');
            $table->foreignId('last_notified_by')->nullable()->after('last_notified_at')->constrained('users')->nullOnDelete();
            $table->timestampTz('last_notified_start_at')->nullable()->after('last_notified_by');
            $table->timestampTz('last_notified_end_at')->nullable()->after('last_notified_start_at');
            $table->timestampTz('cancelled_at')->nullable()->after('last_notified_end_at');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plant_reception_schedules', function (Blueprint $table) {
            $table->dropConstrainedForeignId('last_notified_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropColumn(['has_unnotified_changes', 'last_notified_at', 'last_notified_start_at', 'last_notified_end_at', 'cancelled_at']);
        });
    }
};
