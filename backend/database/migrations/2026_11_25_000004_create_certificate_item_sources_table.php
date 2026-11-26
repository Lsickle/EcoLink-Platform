<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 021 (data-model §3, research R1 y R13, T003): las líneas de
 * distribución confirmadas (spec 020) que suma cada residuo del
 * certificado, con el ítem de la solicitud para la trazabilidad. Base de
 * ECO-441: `weight_distributions_not_certified` (migración 000008) las
 * consulta por `weight_distribution_line_id`.
 *
 *   - PK (certificate_item_id, weight_distribution_line_id).
 *   - `certificate_item_sources_frozen` (FR-009): con el certificado
 *     emitido no se agregan, cambian ni borran.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificate_item_sources', function (Blueprint $table) {
            $table->foreignId('certificate_item_id')->constrained('certificate_items')->cascadeOnDelete();
            $table->foreignId('weight_distribution_line_id')->constrained('weight_distribution_lines')->restrictOnDelete();
            $table->foreignId('waste_service_request_item_id')->constrained('waste_service_request_items')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3);

            $table->primary(['certificate_item_id', 'weight_distribution_line_id']);
            $table->index('weight_distribution_line_id');
            $table->index('waste_service_request_item_id');
        });

        DB::statement('ALTER TABLE certificate_item_sources ADD CONSTRAINT certificate_item_sources_quantity_kg_check CHECK (quantity_kg >= 0)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION certificate_item_sources_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP IN ('UPDATE', 'DELETE') AND EXISTS (
                    SELECT 1 FROM certificate_items i JOIN certificates c ON c.id = i.certificate_id
                    WHERE i.id = OLD.certificate_item_id AND c.issued_at IS NOT NULL
                ) THEN
                    RAISE EXCEPTION 'certificate_item_sources: el certificado está emitido; sus fuentes no cambian (spec 021, FR-009)';
                END IF;

                IF TG_OP IN ('INSERT', 'UPDATE') AND EXISTS (
                    SELECT 1 FROM certificate_items i JOIN certificates c ON c.id = i.certificate_id
                    WHERE i.id = NEW.certificate_item_id AND c.issued_at IS NOT NULL
                ) THEN
                    RAISE EXCEPTION 'certificate_item_sources: el certificado está emitido; sus fuentes no cambian (spec 021, FR-009)';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER certificate_item_sources_frozen
                BEFORE INSERT OR UPDATE OR DELETE ON certificate_item_sources
                FOR EACH ROW EXECUTE FUNCTION certificate_item_sources_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('certificate_item_sources');
        DB::unprepared('DROP FUNCTION IF EXISTS certificate_item_sources_immutable();');
    }
};
