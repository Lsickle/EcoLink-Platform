<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §4, research R6 y R11, T003; FR-014, FR-015):
 * eventos de la entrega por el Subgestor (habilitar, retener, pedir
 * corrección) y la respuesta del gestor. Nota obligatoria (1–2000) salvo en
 * ENABLED; puede tener datos personales, así que no va a la metadata de la
 * auditoría. Solo inserción.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_delivery_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->constrained('certificates')->restrictOnDelete();
            $table->string('event_type', 24);
            $table->text('note')->nullable();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('organization_id')->constrained('organizations')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->index('certificate_id');
        });

        DB::statement("ALTER TABLE certificate_delivery_events ADD CONSTRAINT certificate_delivery_events_event_type_check CHECK (
            event_type IN ('ENABLED','RETAINED','CORRECTION_REQUESTED','CORRECTION_ANSWERED'))");
        DB::statement("ALTER TABLE certificate_delivery_events ADD CONSTRAINT certificate_delivery_events_note_check CHECK (
            (note IS NULL AND event_type = 'ENABLED')
            OR (note IS NOT NULL AND char_length(btrim(note)) > 0 AND char_length(note) <= 2000))");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificate_delivery_events_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'certificate_delivery_events: solo inserción (spec 021, FR-029)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificate_delivery_events_append_only
                BEFORE UPDATE OR DELETE ON certificate_delivery_events
                FOR EACH ROW EXECUTE FUNCTION certificate_delivery_events_append_only();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_delivery_events');
        DB::unprepared('DROP FUNCTION IF EXISTS certificate_delivery_events_append_only();');
    }
};
