<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 020 (data-model §1, research R2, R3, R4 y R6, T002): distribución de
 * los pesos de un descargue cerrado entre los generadores (CU-073.8).
 *
 *   - Una por descargue (FR-004): UNIQUE `unload_reception_id`.
 *   - `carrier_organization_id` = `unload_receptions.tenant_organization_id`
 *     (R3); `tenant_organization_id` = la transportadora.
 *   - `mode` (R3): SUBGESTOR (la reparte una persona) o AUTOMATIC (el sistema
 *     la confirma solo, sin `confirmed_by_user_id`).
 *   - El estado lo gobierna el motor (R2, D-WF-06):
 *     `weight_distribution_status_id`. Que `confirmed_at` vaya con CONFIRMED
 *     lo verifica el servicio (un CHECK no lee el código del catálogo).
 *   - Inmutabilidad (FR-010): con `confirmed_at` fijado la fila queda
 *     congelada (`weight_distributions_frozen`) y ninguna se borra
 *     (`weight_distributions_no_delete`). La AUTOMATIC se inserta DRAFT y se
 *     confirma en la misma transacción: el UPDATE pasa porque en ese momento
 *     `OLD.confirmed_at` es NULL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weight_distributions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('unload_reception_id')->unique()->constrained('unload_receptions')->restrictOnDelete();
            $table->foreignId('carrier_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('receiving_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('mode', 12);
            $table->foreignId('weight_distribution_status_id')->constrained('weight_distribution_statuses')->restrictOnDelete();
            $table->char('structure_hash', 64);
            $table->integer('version')->default(1);
            $table->timestampTz('draft_saved_at')->nullable();
            $table->foreignId('draft_saved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->foreignId('confirmed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('created_by_trigger_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['carrier_organization_id', 'weight_distribution_status_id']);
            $table->index('receiving_organization_id');
        });

        DB::statement("ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_mode_check CHECK (mode IN ('SUBGESTOR','AUTOMATIC'))");
        DB::statement("ALTER TABLE weight_distributions ADD CONSTRAINT weight_distributions_confirmed_by_check CHECK (confirmed_by_user_id IS NULL OR mode = 'SUBGESTOR')");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION weight_distributions_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'weight_distributions: una distribución de pesos no se borra (spec 020, FR-010)';
                END IF;

                IF OLD.confirmed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'weight_distributions: una distribución confirmada no cambia (spec 020, FR-010)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER weight_distributions_frozen
                BEFORE UPDATE ON weight_distributions
                FOR EACH ROW EXECUTE FUNCTION weight_distributions_immutable();

            CREATE TRIGGER weight_distributions_no_delete
                BEFORE DELETE ON weight_distributions
                FOR EACH ROW EXECUTE FUNCTION weight_distributions_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('weight_distributions');
        DB::unprepared('DROP FUNCTION IF EXISTS weight_distributions_immutable();');
    }
};
