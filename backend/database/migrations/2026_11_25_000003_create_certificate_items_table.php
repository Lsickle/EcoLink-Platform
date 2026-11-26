<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §2, research R2 y R5, T003): un residuo por fila del
 * certificado (UNIQUE certificate_id + waste_id).
 *
 *   - `quantity_kg` > 0 (Clarification 25: los residuos en 0 kg no entran);
 *     es la suma de las líneas de distribución confirmadas (FR-002).
 *   - `disposal_method` precargado del tratamiento, editable en borrador
 *     (Clarification 10, FR-005).
 *   - `first_received_on` (R5): fecha (America/Bogota) del primer pesaje;
 *     `treated_from` ≥ esa fecha y ≤ hoy los valida el servicio (FR-006);
 *     aquí solo `treated_from` ≤ `treated_until`.
 *   - `certificate_items_frozen` (FR-009): con el certificado emitido, no se
 *     agregan, cambian ni borran ítems. El borrador sí (y se borran en
 *     cascada al descartarlo, R6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('certificate_id')->constrained('certificates')->cascadeOnDelete();
            $table->foreignId('waste_id')->constrained('wastes')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3);
            $table->foreignId('treatment_id')->constrained('treatments')->restrictOnDelete();
            $table->string('treatment_name_snapshot', 255);
            $table->string('disposal_method', 500);
            $table->date('first_received_on')->nullable();
            $table->date('treated_from')->nullable();
            $table->date('treated_until')->nullable();
            $table->timestampsTz();

            $table->unique(['certificate_id', 'waste_id']);
        });

        DB::statement('ALTER TABLE certificate_items ADD CONSTRAINT certificate_items_quantity_kg_check CHECK (quantity_kg > 0)');
        DB::statement('ALTER TABLE certificate_items ADD CONSTRAINT certificate_items_treated_range_check CHECK (
            treated_from IS NULL OR treated_until IS NULL OR treated_from <= treated_until)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificate_items_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE')
                    AND EXISTS (SELECT 1 FROM certificates WHERE id = OLD.certificate_id AND issued_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'certificate_items: el certificado está emitido; sus residuos no cambian (spec 021, FR-009)';
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE')
                    AND EXISTS (SELECT 1 FROM certificates WHERE id = NEW.certificate_id AND issued_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'certificate_items: el certificado está emitido; sus residuos no cambian (spec 021, FR-009)';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificate_items_frozen
                BEFORE INSERT OR UPDATE OR DELETE ON certificate_items
                FOR EACH ROW EXECUTE FUNCTION certificate_items_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_items');
        DB::unprepared('DROP FUNCTION IF EXISTS certificate_items_immutable();');
    }
};
