<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 020 (data-model §3, research R1, R5 y R6, T002): una fila por línea de
 * un grupo de la spec 015 (`unload_reception_group_items`): la base
 * certificable de cada servicio solicitado (Clarification 15).
 *
 *   - UNIQUE `unload_reception_group_item_id`.
 *   - Generador, sede y residuo se denormalizan al crear, por la cadena
 *     group_item -> transport_schedule_items -> waste_service_request_items
 *     -> waste_service_requests (data-model, "Derivación de las líneas").
 *   - `suggested_kg` (R5) NOT NULL y no negativa. `quantity_kg` (borrador;
 *     la final al confirmar) no negativa y NULL-able: el borrador puede
 *     guardar celdas vacías (FR-008); confirmar exige que ninguna lo esté
 *     (FR-009, en el servicio).
 *   - `weight_distribution_lines_frozen` (FR-010): con la distribución
 *     confirmada, una línea no cambia ni se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weight_distribution_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('weight_distribution_id')->constrained('weight_distributions')->cascadeOnDelete();
            $table->foreignId('weight_distribution_group_id')->constrained('weight_distribution_groups')->restrictOnDelete();
            $table->foreignId('unload_reception_group_item_id')->unique()->constrained('unload_reception_group_items')->restrictOnDelete();
            $table->foreignId('generator_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('generator_branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('waste_id')->constrained('wastes')->restrictOnDelete();
            $table->decimal('suggested_kg', 18, 3);
            $table->decimal('quantity_kg', 18, 3)->nullable();
            $table->timestampsTz();

            $table->index('weight_distribution_id');
            $table->index('weight_distribution_group_id');
        });

        DB::statement('ALTER TABLE weight_distribution_lines ADD CONSTRAINT weight_distribution_lines_suggested_kg_check CHECK (suggested_kg >= 0)');
        DB::statement('ALTER TABLE weight_distribution_lines ADD CONSTRAINT weight_distribution_lines_quantity_kg_check CHECK (quantity_kg IS NULL OR quantity_kg >= 0)');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION weight_distribution_lines_immutable() RETURNS trigger AS $$
            BEGIN
                IF EXISTS (SELECT 1 FROM weight_distributions WHERE id = OLD.weight_distribution_id AND confirmed_at IS NOT NULL) THEN
                    RAISE EXCEPTION 'weight_distribution_lines: la distribución está confirmada, sus líneas no cambian ni se borran (spec 020, FR-010)';
                END IF;

                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER weight_distribution_lines_frozen
                BEFORE UPDATE OR DELETE ON weight_distribution_lines
                FOR EACH ROW EXECUTE FUNCTION weight_distribution_lines_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('weight_distribution_lines');
        DB::unprepared('DROP FUNCTION IF EXISTS weight_distribution_lines_immutable();');
    }
};
