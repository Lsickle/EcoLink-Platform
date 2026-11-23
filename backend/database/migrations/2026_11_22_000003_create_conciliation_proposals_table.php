<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Spec 019 (data-model §2, research R1 y R5, T002): una fila por propuesta de
 * cantidad (FR-005 a FR-008), con su motivo en texto libre (D-RCP-03).
 *
 *   - A lo sumo una PENDING por conciliación (UNIQUE parcial): el turno.
 *   - Solo inserción, salvo responder una PENDING (ACCEPTED o REJECTED),
 *     cambiando únicamente `status`, `responded_*` y `updated_at` (FR-010).
 *     DELETE prohibido.
 *   - En SINGLE_PARTY la única propuesta nace ACCEPTED, con `responded_*` =
 *     quien la propone (el CHECK lo admite).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conciliation_proposals', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('conciliation_id')->constrained('conciliations')->restrictOnDelete();
            $table->smallInteger('sequence');
            $table->foreignId('proposed_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('proposed_by_organization_id')->constrained('organizations')->restrictOnDelete();
            $table->decimal('quantity_kg', 18, 3);
            $table->text('reason');
            $table->string('status', 10);
            $table->foreignId('responded_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('responded_by_organization_id')->nullable()->constrained('organizations')->restrictOnDelete();
            $table->timestampTz('responded_at')->nullable();
            $table->timestampsTz();

            $table->unique(['conciliation_id', 'sequence']);
        });

        DB::statement("ALTER TABLE conciliation_proposals ADD CONSTRAINT conciliation_proposals_status_check CHECK (status IN ('PENDING','ACCEPTED','REJECTED'))");
        DB::statement('ALTER TABLE conciliation_proposals ADD CONSTRAINT conciliation_proposals_response_check CHECK ('
            ."(status = 'PENDING' AND responded_by_user_id IS NULL AND responded_by_organization_id IS NULL AND responded_at IS NULL) OR "
            ."(status <> 'PENDING' AND responded_by_user_id IS NOT NULL AND responded_by_organization_id IS NOT NULL AND responded_at IS NOT NULL))");
        DB::statement('ALTER TABLE conciliation_proposals ADD CONSTRAINT conciliation_proposals_quantity_check CHECK (quantity_kg >= 0)');
        DB::statement('ALTER TABLE conciliation_proposals ADD CONSTRAINT conciliation_proposals_reason_check CHECK (char_length(btrim(reason)) > 0)');
        DB::statement("CREATE UNIQUE INDEX conciliation_proposals_one_pending_unique ON conciliation_proposals (conciliation_id) WHERE status = 'PENDING'");

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION conciliation_proposals_immutable() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    RAISE EXCEPTION 'conciliation_proposals: una propuesta no se borra (spec 019, FR-010)';
                END IF;

                IF OLD.status <> 'PENDING' OR NEW.status NOT IN ('ACCEPTED', 'REJECTED') THEN
                    RAISE EXCEPTION 'conciliation_proposals: solo una propuesta pendiente se responde, y solo con ACCEPTED o REJECTED (spec 019, FR-010)';
                END IF;

                IF (to_jsonb(NEW) - 'status' - 'responded_by_user_id' - 'responded_by_organization_id' - 'responded_at' - 'updated_at')
                    IS DISTINCT FROM (to_jsonb(OLD) - 'status' - 'responded_by_user_id' - 'responded_by_organization_id' - 'responded_at' - 'updated_at') THEN
                    RAISE EXCEPTION 'conciliation_proposals: al responder solo cambian el estado y la respuesta (spec 019, FR-010)';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER conciliation_proposals_respond_only
                BEFORE UPDATE ON conciliation_proposals
                FOR EACH ROW EXECUTE FUNCTION conciliation_proposals_immutable();

            CREATE TRIGGER conciliation_proposals_no_delete
                BEFORE DELETE ON conciliation_proposals
                FOR EACH ROW EXECUTE FUNCTION conciliation_proposals_immutable();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('conciliation_proposals');
        DB::unprepared('DROP FUNCTION IF EXISTS conciliation_proposals_immutable();');
    }
};
