<?php

namespace App\Console\Commands;

use App\Models\SecurityLog;
use App\Models\Waste;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Spec 008 (FR-015, FR-016, T030; confirmado por el usuario el 2026-11-06):
 * al retirarse "Aprobar Residuo", los residuos Clasificados que lo esperaban
 * pasan a Aprobado, con un evento `WASTE_APPROVED` por residuo en su
 * historial. Aplica a los que tienen una evaluación vigente técnicamente
 * completa DIRECTA o DELEGADA (decisión del usuario del 2026-11-06, decisión
 * 4: el registro delegado cuenta como las dos aprobaciones técnicas).
 *
 * No toca:
 * - los de una cadena con Subgestor: siguen Clasificados esperando su
 *   aprobación técnica;
 * - los ya Aprobados (FR-015) ni otros estados;
 * - los residuos preaprobados de REFERENCIA (`waste_types.code=PREAPPROVED`):
 *   nacen Clasificados por diseño (`PreapprovedWasteController`) y no
 *   esperaban el paso final.
 *
 * Idempotente (solo mira CLS) y con `--dry-run`.
 */
class ApprovePendingClassifiedWastesCommand extends Command
{
    public const REASON = 'Residuo aprobado: paso final retirado (spec 008).';

    protected $signature = 'wastes:approve-pending-classified {--dry-run : Lista los residuos que pasaría a Aprobado sin cambiar nada}';

    protected $description = 'Spec 008: pasa a Aprobado los residuos Clasificados con una evaluación directa o delegada técnicamente completa.';

    public function handle(): int
    {
        // Vigente y técnicamente completa (R3), directa o DELEGADA. Las
        // reenviadas quedan fuera: esperan la técnica del Subgestor.
        $eligible = fn ($query) => $query
            ->technicallyComplete()
            ->whereNull('forwarded_by_organization_id');

        $wastes = Waste::query()
            ->where('status', Waste::STATUS_CLASSIFIED)
            ->where(fn (Builder $query) => $query->whereNull('waste_type_id')
                ->orWhereNotIn('waste_type_id', DB::table('waste_types')->where('code', 'PREAPPROVED')->select('id')))
            ->whereHas('treatmentApprovals', $eligible)
            ->with(['treatmentApprovals' => fn ($query) => $eligible($query)->orderBy('id')])
            ->orderBy('id')
            ->get();

        $dryRun = (bool) $this->option('dry-run');

        foreach ($wastes as $waste) {
            $approval = $waste->treatmentApprovals->first();
            $this->line(sprintf(
                '%s residuo #%d (organización #%d), evaluación %s #%d',
                $dryRun ? '[dry-run] Pasaría a Aprobado:' : 'Aprobado:',
                $waste->id, $waste->organization_id,
                $approval->delegated_by_organization_id !== null ? 'delegada' : 'directa', $approval->id,
            ));

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use ($waste, $approval) {
                $locked = Waste::query()->lockForUpdate()->find($waste->id);

                if ($locked?->status !== Waste::STATUS_CLASSIFIED) {
                    return;
                }

                $locked->forceFill(['status' => Waste::STATUS_APPROVED])->save();

                // Mismo evento y forma que la regla del residuo
                // (`WasteEvaluationStatusService::transitionWaste()`), sin
                // actor: lo ejecuta el sistema. `waste_id` en la metadata para
                // la pestaña Actividad.
                SecurityLog::query()->create([
                    'tenant_organization_id' => $locked->organization_id,
                    'event_type' => 'WASTE_APPROVED',
                    'result' => 'SUCCESS',
                    'description' => self::REASON,
                    'risk_level' => 'LOW',
                    'metadata' => [
                        'waste_id' => $locked->id,
                        'waste_treatment_approval_id' => $approval->id,
                        'organization_id' => $approval->organization_id,
                        'source' => 'wastes:approve-pending-classified',
                    ],
                ]);
            });
        }

        $this->info(sprintf(
            '%s %d residuo(s).',
            $dryRun ? 'Dry-run: pasaría a Aprobado' : 'Pasados a Aprobado',
            $wastes->count(),
        ));

        return self::SUCCESS;
    }
}
