<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 008 (research R1, data-model.md): aprobación técnica y registro
// comercial del Subgestor (intermediario) en la misma fila de la evaluación.
// Solo existen cuando la evaluación pasó por un intermediario
// (`forwarded_by_organization_id` o `delegated_by_organization_id`); las CHECK
// lo garantizan. Tipos de precio, moneda y unidad copiados de `unit_price`,
// `currency` y `billing_unit` (esquema-bd).
//
// Backfill (research R5, FR-015):
//   - delegadas: técnica intermediaria APPROVED (el registro ya contaba como
//     su aprobación, decisión 4);
//   - reenviadas con residuo APR: APPROVED, para no dejar inconsistente un
//     residuo que ya está Aprobado -- revisión T031 (M1): SOLO si esa misma
//     evaluación tiene la técnica del Gestor aprobada y está vigente; un
//     residuo APR por otra evaluación no aprueba esta;
//   - el resto de reenviadas: PENDING;
//   - comercial intermediaria: COM_DRAFT en todas las que tienen intermediario;
//   - toda fila completada lleva `metadata.backfilled_by = 'spec008'` (M1).
//
// CHECK (B4, revisión T031): además de los estados, términos, notas y
// aprobadores del intermediario son NULL si no hay intermediario.
return new class extends Migration
{
    private const HAS_INTERMEDIARY = '(forwarded_by_organization_id IS NOT NULL OR delegated_by_organization_id IS NOT NULL)';

    public function up(): void
    {
        Schema::table('waste_treatment_approvals', function (Blueprint $table) {
            $table->foreignId('intermediary_technical_status_id')->nullable()->constrained('respel_statuses')->restrictOnDelete();
            $table->timestampTz('intermediary_technical_approved_at')->nullable();
            $table->foreignId('intermediary_technical_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('intermediary_technical_notes')->nullable();
            $table->foreignId('intermediary_commercial_status_id')->nullable()->constrained('respel_statuses')->restrictOnDelete();
            $table->timestampTz('intermediary_commercial_approved_at')->nullable();
            $table->foreignId('intermediary_commercial_approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('intermediary_unit_price', 14, 2)->nullable();
            $table->string('intermediary_currency', 10)->nullable();
            $table->string('intermediary_billing_unit', 20)->nullable();
            $table->text('intermediary_commercial_notes')->nullable();
        });

        $this->backfill();

        $condition = self::HAS_INTERMEDIARY;
        DB::statement("ALTER TABLE waste_treatment_approvals ADD CONSTRAINT waste_treatment_approvals_intermediary_technical_check CHECK ((intermediary_technical_status_id IS NOT NULL) = {$condition})");
        DB::statement("ALTER TABLE waste_treatment_approvals ADD CONSTRAINT waste_treatment_approvals_intermediary_commercial_check CHECK ((intermediary_commercial_status_id IS NOT NULL) = {$condition})");
        DB::statement("ALTER TABLE waste_treatment_approvals ADD CONSTRAINT waste_treatment_approvals_intermediary_terms_check CHECK ({$condition} OR (
            intermediary_technical_approved_at IS NULL AND intermediary_technical_approved_by IS NULL AND intermediary_technical_notes IS NULL
            AND intermediary_commercial_approved_at IS NULL AND intermediary_commercial_approved_by IS NULL
            AND intermediary_unit_price IS NULL AND intermediary_currency IS NULL AND intermediary_billing_unit IS NULL
            AND intermediary_commercial_notes IS NULL))");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE waste_treatment_approvals DROP CONSTRAINT IF EXISTS waste_treatment_approvals_intermediary_technical_check');
        DB::statement('ALTER TABLE waste_treatment_approvals DROP CONSTRAINT IF EXISTS waste_treatment_approvals_intermediary_commercial_check');
        DB::statement('ALTER TABLE waste_treatment_approvals DROP CONSTRAINT IF EXISTS waste_treatment_approvals_intermediary_terms_check');

        Schema::table('waste_treatment_approvals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('intermediary_technical_status_id');
            $table->dropConstrainedForeignId('intermediary_technical_approved_by');
            $table->dropConstrainedForeignId('intermediary_commercial_status_id');
            $table->dropConstrainedForeignId('intermediary_commercial_approved_by');
            $table->dropColumn([
                'intermediary_technical_approved_at', 'intermediary_technical_notes',
                'intermediary_commercial_approved_at', 'intermediary_unit_price',
                'intermediary_currency', 'intermediary_billing_unit', 'intermediary_commercial_notes',
            ]);
        });
    }

    /**
     * Incluye las filas con soft delete: la CHECK aplica a todas.
     */
    private function backfill(): void
    {
        $condition = self::HAS_INTERMEDIARY;
        $pending = DB::table('waste_treatment_approvals')->whereRaw($condition)->count();

        if ($pending === 0) {
            return;
        }

        $statusId = fn (string $code) => DB::table('respel_statuses')->where('code', $code)->value('id');
        $approvedId = $statusId('TECH_APPROVED');
        $pendingId = $statusId('TECH_PENDING');
        $draftId = $statusId('COM_DRAFT');

        if ($approvedId === null || $pendingId === null || $draftId === null) {
            throw new RuntimeException('Spec 008: faltan TECH_APPROVED, TECH_PENDING o COM_DRAFT en respel_statuses; no se puede completar el backfill de las evaluaciones con intermediario.');
        }

        DB::update(
            "UPDATE waste_treatment_approvals
                SET intermediary_technical_status_id = ?,
                    intermediary_technical_approved_at = technical_approved_at,
                    intermediary_technical_approved_by = technical_approved_by
              WHERE delegated_by_organization_id IS NOT NULL",
            [$approvedId],
        );

        DB::update(
            "UPDATE waste_treatment_approvals AS a
                SET intermediary_technical_status_id = CASE
                        WHEN w.status = 'APR' AND a.technical_status_id = CAST(? AS BIGINT) AND a.is_active THEN CAST(? AS BIGINT)
                        ELSE CAST(? AS BIGINT)
                    END
               FROM wastes AS w
              WHERE w.id = a.waste_id
                AND a.delegated_by_organization_id IS NULL
                AND a.forwarded_by_organization_id IS NOT NULL",
            [$approvedId, $approvedId, $pendingId],
        );

        DB::update(
            "UPDATE waste_treatment_approvals
                SET intermediary_commercial_status_id = ?,
                    metadata = COALESCE(metadata, '{}'::jsonb) || '{\"backfilled_by\": \"spec008\"}'::jsonb
              WHERE {$condition}",
            [$draftId],
        );
    }
};
