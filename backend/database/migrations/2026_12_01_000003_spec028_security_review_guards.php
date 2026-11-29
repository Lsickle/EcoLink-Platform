<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Spec 028, revisión de seguridad (2026-11-28). Defensa en profundidad de
 * los servicios:
 *
 *   - M2 / Clarification 22: `waste_treatment_balance_closure_files`
 *     (evidencias de un cierre de saldo, mismo patrón que las de tratamiento
 *     de la 025) y el constraint trigger diferido
 *     `waste_treatment_balance_closures_evidence`: en un agrupado, un cierre
 *     que lleva lo cerrado del lote por encima del 5 % de su tope
 *     (`TreatmentExecutionService::GROUPED_CLOSURE_FREE_PERCENT`) exige al
 *     menos una evidencia al confirmar la transacción. Que lo cierre el
 *     ADMINISTRADOR lo valida el servicio.
 *   - B1: `reception_group_handlings_mode_locked`: el modo no cambia si
 *     algún lote del grupo tiene entradas, cierres o compromisos. Spec 027:
 *     sumar aquí las estancias de almacenamiento.
 *   - B2: `certificate_lot_commitments_guard` también por lote: lo
 *     comprometido vigente (incluidos los heredados) más el nuevo no supera
 *     lo tratado finalizado más lo cerrado del lote; Por residuo, tampoco lo
 *     distribuido a su residuo.
 *   - B3: sin TRUNCATE en compromisos, manejos y lotes.
 *   - B7: una entrada de auditoría (`CERTIFICATE_LEGACY_COMMITMENTS`) por
 *     certificado con compromiso heredado (Clarification 19), idempotente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('waste_treatment_balance_closure_files', function (Blueprint $table) {
            $table->foreignId('waste_treatment_balance_closure_id')->constrained('waste_treatment_balance_closures')->restrictOnDelete();
            $table->foreignId('file_id')->unique()->constrained('files')->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->primary(['waste_treatment_balance_closure_id', 'file_id'], 'wtbc_files_primary');
        });

        DB::unprepared(self::GUARDS);

        $this->auditLegacyCommitments();
    }

    public function down(): void
    {
        if (app()->isProduction()) {
            throw new RuntimeException('Spec 028: este rollback no se corre en producción (perdería las evidencias de los cierres y los controles de la base).');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS waste_treatment_balance_closures_evidence ON waste_treatment_balance_closures;
            DROP FUNCTION IF EXISTS waste_treatment_balance_closures_evidence();
            DROP TRIGGER IF EXISTS reception_group_handlings_mode_locked ON reception_group_handlings;
            DROP FUNCTION IF EXISTS reception_group_handlings_mode_locked();
            DROP TRIGGER IF EXISTS certificate_lot_commitments_lot_guard ON certificate_lot_commitments;
            DROP FUNCTION IF EXISTS certificate_lot_commitments_lot_guard();
            DROP TRIGGER IF EXISTS certificate_lot_commitments_no_truncate ON certificate_lot_commitments;
            DROP TRIGGER IF EXISTS reception_group_handlings_no_truncate ON reception_group_handlings;
            DROP TRIGGER IF EXISTS received_lots_no_truncate ON received_lots;
            DROP FUNCTION IF EXISTS spec028_no_truncate();
        SQL);

        Schema::dropIfExists('waste_treatment_balance_closure_files');
    }

    /** B7: una entrada de resumen por certificado con compromiso heredado. */
    private function auditLegacyCommitments(): void
    {
        $rows = DB::table('certificate_lot_commitments as k')
            ->join('certificates as c', 'c.id', '=', 'k.certificate_id')
            ->where('k.is_legacy', true)
            ->groupBy('c.id', 'c.certificate_code', 'c.gestor_organization_id')
            ->orderBy('c.id')
            ->get(['c.id', 'c.certificate_code', 'c.gestor_organization_id', DB::raw('SUM(k.quantity_kg) as kg'), DB::raw('COUNT(*) as commitments')]);

        foreach ($rows as $row) {
            $exists = DB::table('security_logs')->where('event_type', 'CERTIFICATE_LEGACY_COMMITMENTS')->whereRaw("(metadata->>'certificate_id')::bigint = ?", [$row->id])->exists();

            if ($exists) {
                continue;
            }

            DB::table('security_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'tenant_organization_id' => $row->gestor_organization_id,
                'event_type' => 'CERTIFICATE_LEGACY_COMMITMENTS',
                'result' => 'SUCCESS',
                'description' => "Certificado {$row->certificate_code} emitido antes de Tratamientos: kilos respaldados con origen heredado (spec 028, Clarification 19).",
                'metadata' => json_encode([
                    'certificate_id' => (int) $row->id,
                    'certificate_code' => $row->certificate_code,
                    'legacy_kg' => bcadd((string) $row->kg, '0', 3),
                    'commitments' => (int) $row->commitments,
                ]),
                'risk_level' => 'LOW',
                'occurred_at' => now(),
            ]);
        }
    }

    private const GUARDS = <<<'SQL'
        CREATE OR REPLACE FUNCTION waste_treatment_balance_closures_evidence() RETURNS trigger AS $$
        DECLARE
            v_kind varchar;
            v_group bigint;
            v_closed numeric;
        BEGIN
            SELECT l.kind, l.unload_reception_group_id INTO v_kind, v_group FROM received_lots l WHERE l.id = NEW.received_lot_id;

            IF v_kind <> 'GROUPED' THEN
                RETURN NULL;
            END IF;

            SELECT COALESCE(SUM(c.quantity_kg), 0) INTO v_closed
            FROM waste_treatment_balance_closures c
            WHERE c.received_lot_id = NEW.received_lot_id AND c.id <= NEW.id;

            -- Clarification 22: libre hasta el 5 % del tope del agrupado (TreatmentExecutionService::GROUPED_CLOSURE_FREE_PERCENT).
            IF v_closed > COALESCE(unload_reception_group_cap(v_group), 0) * 0.05 AND NOT EXISTS (
                SELECT 1 FROM waste_treatment_balance_closure_files f WHERE f.waste_treatment_balance_closure_id = NEW.id
            ) THEN
                RAISE EXCEPTION 'waste_treatment_balance_closures: un cierre del agrupado por encima del 5 %% del tope exige evidencia adjunta (spec 028, Clarification 22)';
            END IF;

            RETURN NULL;
        END;
        $$ LANGUAGE plpgsql;

        CREATE CONSTRAINT TRIGGER waste_treatment_balance_closures_evidence
            AFTER INSERT ON waste_treatment_balance_closures
            DEFERRABLE INITIALLY DEFERRED
            FOR EACH ROW EXECUTE FUNCTION waste_treatment_balance_closures_evidence();

        CREATE OR REPLACE FUNCTION reception_group_handlings_mode_locked() RETURNS trigger AS $$
        BEGIN
            -- Spec 027: sumar aquí las estancias de almacenamiento del lote.
            IF NEW.mode IS DISTINCT FROM OLD.mode AND EXISTS (
                SELECT 1 FROM received_lots l
                WHERE l.reception_group_handling_id = OLD.id
                  AND (
                      EXISTS (SELECT 1 FROM waste_treatment_execution_inputs i WHERE i.received_lot_id = l.id)
                      OR EXISTS (SELECT 1 FROM waste_treatment_balance_closures c WHERE c.received_lot_id = l.id)
                      OR EXISTS (SELECT 1 FROM certificate_lot_commitments k WHERE k.received_lot_id = l.id)
                  )
            ) THEN
                RAISE EXCEPTION 'reception_group_handlings: el grupo tiene movimiento (tratamientos, cierres o certificados); el modo no cambia (spec 028, FR-003)';
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER reception_group_handlings_mode_locked
            BEFORE UPDATE OF mode ON reception_group_handlings
            FOR EACH ROW EXECUTE FUNCTION reception_group_handlings_mode_locked();

        CREATE OR REPLACE FUNCTION certificate_lot_commitments_lot_guard() RETURNS trigger AS $$
        DECLARE
            v_lot received_lots%ROWTYPE;
            v_committed numeric;
            v_certifiable numeric;
            v_distributed numeric;
        BEGIN
            IF NEW.is_legacy THEN
                RETURN NEW;
            END IF;

            SELECT * INTO v_lot FROM received_lots WHERE id = NEW.received_lot_id;

            SELECT COALESCE(SUM(k.quantity_kg), 0) INTO v_committed
            FROM certificate_lot_commitments k WHERE k.received_lot_id = NEW.received_lot_id AND k.released_at IS NULL;

            v_certifiable := COALESCE((
                SELECT SUM(i.quantity_kg) FROM waste_treatment_execution_inputs i
                JOIN waste_treatment_executions e ON e.id = i.waste_treatment_execution_id
                WHERE i.received_lot_id = NEW.received_lot_id AND e.finalized_at IS NOT NULL
            ), 0) + COALESCE((SELECT SUM(c.quantity_kg) FROM waste_treatment_balance_closures c WHERE c.received_lot_id = NEW.received_lot_id), 0);

            IF v_committed + NEW.quantity_kg > v_certifiable THEN
                RAISE EXCEPTION 'certificate_lot_commitments: lo comprometido del lote supera lo tratado más lo cerrado (spec 028, FR-009, SC-002)';
            END IF;

            IF v_lot.kind = 'PER_WASTE' THEN
                SELECT SUM(COALESCE(wl.quantity_kg, 0)) INTO v_distributed
                FROM weight_distribution_lines wl
                JOIN weight_distributions d ON d.id = wl.weight_distribution_id
                WHERE wl.unload_reception_group_item_id = v_lot.unload_reception_group_item_id
                  AND d.confirmed_at IS NOT NULL AND (to_jsonb(d) ->> 'annulled_at') IS NULL;

                IF v_committed + NEW.quantity_kg > COALESCE(v_distributed, 0) THEN
                    RAISE EXCEPTION 'certificate_lot_commitments: lo comprometido del residuo supera lo distribuido (spec 028, FR-012a)';
                END IF;
            END IF;

            RETURN NEW;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER certificate_lot_commitments_lot_guard
            BEFORE INSERT ON certificate_lot_commitments
            FOR EACH ROW EXECUTE FUNCTION certificate_lot_commitments_lot_guard();

        CREATE OR REPLACE FUNCTION spec028_no_truncate() RETURNS trigger AS $$
        BEGIN
            RAISE EXCEPTION '%: no se trunca (spec 028)', TG_TABLE_NAME;
        END;
        $$ LANGUAGE plpgsql;

        CREATE TRIGGER certificate_lot_commitments_no_truncate BEFORE TRUNCATE ON certificate_lot_commitments
            FOR EACH STATEMENT EXECUTE FUNCTION spec028_no_truncate();
        CREATE TRIGGER reception_group_handlings_no_truncate BEFORE TRUNCATE ON reception_group_handlings
            FOR EACH STATEMENT EXECUTE FUNCTION spec028_no_truncate();
        CREATE TRIGGER received_lots_no_truncate BEFORE TRUNCATE ON received_lots
            FOR EACH STATEMENT EXECUTE FUNCTION spec028_no_truncate();
    SQL;
};
