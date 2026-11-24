<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 020 (data-model §2, research R1 y R4, T002): base congelada de cada
 * grupo tratamiento + gestor de la distribución (FR-001).
 *
 *   - Una por grupo de la spec 015: UNIQUE `unload_reception_group_id`.
 *   - `base_source`: AGREED (cantidad acordada de la conciliación, spec 019,
 *     con su `conciliation_id`) o SCALE (peso de báscula de la spec 015).
 *   - Se escribe una vez, al preparar la distribución (R4): la base de un
 *     grupo no cambia después de existir. Sin UPDATE ni DELETE.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weight_distribution_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('weight_distribution_id')->constrained('weight_distributions')->cascadeOnDelete();
            $table->foreignId('unload_reception_group_id')->unique()->constrained('unload_reception_groups')->restrictOnDelete();
            $table->decimal('base_kg', 18, 3);
            $table->string('base_source', 10);
            $table->foreignId('conciliation_id')->nullable()->constrained('conciliations')->restrictOnDelete();
            $table->timestampsTz();

            $table->index('weight_distribution_id');
        });

        DB::statement('ALTER TABLE weight_distribution_groups ADD CONSTRAINT weight_distribution_groups_base_kg_check CHECK (base_kg >= 0)');
        DB::statement("ALTER TABLE weight_distribution_groups ADD CONSTRAINT weight_distribution_groups_base_source_check CHECK (base_source IN ('AGREED','SCALE'))");
        DB::statement("ALTER TABLE weight_distribution_groups ADD CONSTRAINT weight_distribution_groups_agreed_conciliation_check CHECK (base_source <> 'AGREED' OR conciliation_id IS NOT NULL)");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION weight_distribution_groups_immutable() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'weight_distribution_groups: la base de un grupo queda congelada, no cambia ni se borra (spec 020, FR-001)';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER weight_distribution_groups_frozen
                BEFORE UPDATE OR DELETE ON weight_distribution_groups
                FOR EACH ROW EXECUTE FUNCTION weight_distribution_groups_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('weight_distribution_groups');
        DB::unprepared('DROP FUNCTION IF EXISTS weight_distribution_groups_immutable();');
    }
};
