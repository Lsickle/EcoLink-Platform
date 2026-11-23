<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 019 (data-model §1, research R1, R2, R3, R5 y R6, T002): conciliación
 * de pesos de un grupo tratamiento + gestor fuera de tolerancia (CU-073).
 *
 *   - Una por grupo (FR-001): UNIQUE `unload_reception_group_id`.
 *   - El estado lo gobierna el motor (R2, D-WF-06): `conciliation_status_id`.
 *     Un CHECK no puede leer el código del catálogo, así que el par
 *     turno/acuerdo funciona como invariante: sin acordar hay turno, acordada
 *     no lo hay, y los `agreed_*` van todos o ninguno.
 *   - Los pesos del grupo se copian al abrir (FR-013).
 *   - Inmutabilidad (FR-009, FR-010): con `agreed_at` fijado la fila queda
 *     congelada (`conciliations_frozen_when_agreed`) y nunca se borra. La de
 *     una sola parte se inserta OPEN y se acuerda en la misma transacción
 *     (R2): el UPDATE pasa porque en ese momento `OLD.agreed_at` es NULL.
 *   - `document_sequences` admite `CONCILIATION` (R6, `CNC-{año}-{000001}`
 *     por organización transportadora).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conciliations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('reference_number', 30);
            $table->foreignId('unload_reception_group_id')->unique()->constrained('unload_reception_groups')->restrictOnDelete();
            $table->foreignId('unload_reception_id')->constrained('unload_receptions')->restrictOnDelete();
            $table->foreignId('transport_route_id')->constrained('transport_routes')->restrictOnDelete();
            $table->foreignId('manifest_unload_id')->nullable()->constrained('manifest_unloads')->restrictOnDelete();
            $table->foreignId('carrier_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->foreignId('receiving_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->string('mode', 15);
            $table->foreignId('conciliation_status_id')->constrained('conciliation_statuses')->restrictOnDelete();
            $table->foreignId('awaiting_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->foreignId('opened_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('opened_by_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->decimal('loaded_weight_kg', 18, 3);
            $table->decimal('declared_unload_kg', 18, 3)->nullable();
            $table->decimal('received_weight_kg', 18, 3)->nullable();
            $table->decimal('discrepancy_kg', 18, 3)->nullable();
            $table->decimal('discrepancy_percentage', 8, 2)->nullable();
            $table->decimal('tolerance_percent', 5, 2)->nullable();
            $table->decimal('agreed_quantity_kg', 18, 3)->nullable();
            $table->timestampTz('agreed_at')->nullable();
            $table->foreignId('agreed_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('agreed_by_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->integer('version')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_organization_id', 'reference_number'], 'conciliations_tenant_reference_unique');
            $table->index(['carrier_organization_id', 'conciliation_status_id']);
            $table->index(['receiving_organization_id', 'conciliation_status_id']);
            $table->index('unload_reception_id');
        });

        DB::statement("ALTER TABLE conciliations ADD CONSTRAINT conciliations_mode_check CHECK (mode IN ('BILATERAL','SINGLE_PARTY'))");
        DB::statement('ALTER TABLE conciliations ADD CONSTRAINT conciliations_turn_check CHECK ((agreed_at IS NULL) = (awaiting_organization_id IS NOT NULL))');
        DB::statement('ALTER TABLE conciliations ADD CONSTRAINT conciliations_agreed_check CHECK ('
            .'(agreed_quantity_kg IS NULL AND agreed_at IS NULL AND agreed_by_user_id IS NULL AND agreed_by_organization_id IS NULL) OR '
            .'(agreed_quantity_kg IS NOT NULL AND agreed_at IS NOT NULL AND agreed_by_user_id IS NOT NULL AND agreed_by_organization_id IS NOT NULL))');
        DB::statement('ALTER TABLE conciliations ADD CONSTRAINT conciliations_awaiting_party_check CHECK (awaiting_organization_id IS NULL OR awaiting_organization_id IN (carrier_organization_id, receiving_organization_id))');
        DB::statement('ALTER TABLE conciliations ADD CONSTRAINT conciliations_agreed_quantity_check CHECK (agreed_quantity_kg IS NULL OR agreed_quantity_kg >= 0)');
        DB::statement('CREATE INDEX conciliations_awaiting_open_index ON conciliations (awaiting_organization_id) WHERE agreed_at IS NULL');

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION conciliations_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'conciliations: una conciliación no se borra (spec 019, FR-009)';
                END IF;

                IF OLD.agreed_at IS NOT NULL THEN
                    RAISE EXCEPTION 'conciliations: una conciliación acordada no cambia (spec 019, FR-010)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER conciliations_frozen_when_agreed
                BEFORE UPDATE ON conciliations
                FOR EACH ROW EXECUTE FUNCTION conciliations_immutable();

            CREATE TRIGGER conciliations_no_delete
                BEFORE DELETE ON conciliations
                FOR EACH ROW EXECUTE FUNCTION conciliations_immutable();
        SQL);

        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD','CONCILIATION'))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE document_sequences DROP CONSTRAINT document_sequences_code_check');
        DB::statement("ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_code_check CHECK (sequence_code IN ('MANIFEST_LOAD','MANIFEST_UNLOAD')) NOT VALID");

        Schema::dropIfExists('conciliations');
        DB::unprepared('DROP FUNCTION IF EXISTS conciliations_immutable();');
    }
};
