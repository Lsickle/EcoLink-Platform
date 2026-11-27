<?php

namespace Tests\Support;

use App\Models\BranchTreatment;
use App\Models\Certificate;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WeightDistributionLine;
use App\Services\Treatments\TreatmentBalance;
use Database\Factories\WasteTreatmentExecutionFactory;
use Database\Seeders\TreatmentExecutionStatusSeeder;
use Database\Seeders\TreatmentExecutionWorkflowSeeder;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Spec 025 (T008, T009, T014): escenario de los tests de tratamientos sobre
 * `CertificateScenario` (spec 021), que ya trae el gestor B con su planta y
 * los tratamientos A y B habilitados, las solicitudes, las recepciones
 * PLATFORM y las distribuciones confirmadas. Agrega el catálogo y el
 * workflow `TREATMENT_EXECUTION`.
 *
 * Líneas (`lines`), del gestor B en la planta `plant`:
 *   - `w1Partial`: W1 de `direct`, tratamiento A, 60 kg (recibido hace 3 días);
 *   - `w2`: W2 de `direct`, tratamiento B, 30 kg (hace 3 días);
 *   - `w1Remainder`: W1 de `direct`, tratamiento A, 40 kg (hace 2 días);
 *   - `chain`: residuo de G2 (`chain`), tratamiento A, 50 kg (hace 1 día);
 *   - `twoGestorsA`: W1 de `twoGestors`, tratamiento A, 25 kg (hace 1 día);
 *   - `gestor2`: W2 de `twoGestors`, del `gestor2` en `plant2`, 15 kg.
 *
 * `treat()` deja finalizado un tratamiento sobre líneas dadas, sin pasar por
 * la API (para los tests del certificado y de la consulta).
 */
final class TreatmentScenario
{
    public CertificateScenario $c;

    /** @var array<string, WeightDistributionLine> */
    public array $lines;

    private function __construct() {}

    public static function make(TestCase $test): self
    {
        $s = new self;
        $s->c = CertificateScenario::make($test);
        $test->seed(TreatmentExecutionStatusSeeder::class);
        $test->seed(TreatmentExecutionWorkflowSeeder::class);

        $direct = $s->c->direct;
        $byWaste = fn ($distribution, $waste) => WeightDistributionLine::query()
            ->where('weight_distribution_id', $distribution->id)->where('waste_id', $waste->id)->firstOrFail();

        $s->lines = [
            'w1Partial' => $byWaste($direct['distributions'][0], $direct['wastes'][1]),
            'w2' => $byWaste($direct['distributions'][0], $direct['wastes'][2]),
            'w1Remainder' => $byWaste($direct['distributions'][1], $direct['wastes'][1]),
            'chain' => $byWaste($s->c->chain['distribution'], $s->c->chain['wastes'][1]),
            'twoGestorsA' => $byWaste($s->c->twoGestors['distributions'][0], $s->c->twoGestors['wastes'][0]),
            'gestor2' => $byWaste($s->c->twoGestors['distributions'][1], $s->c->twoGestors['wastes'][1]),
        ];

        return $s;
    }

    /**
     * Tratamiento finalizado del gestor B (o del dueño de la habilitación)
     * con las cantidades dadas por línea.
     *
     * @param  array<int, string>  $quantities  id de línea => kg
     */
    public function treat(string $branchTreatmentKey, array $quantities, string $startedOn, string $finishedOn, string $method = 'Incineración controlada'): WasteTreatmentExecution
    {
        $branchTreatment = $this->c->branchTreatments[$branchTreatmentKey];
        $actor = $branchTreatment->organization_id === $this->c->gestor->id ? $this->c->gestorOperations : $this->c->gestor2Admin;

        $execution = WasteTreatmentExecution::factory()->forBranchTreatment($branchTreatment, $actor)->create([
            'started_on' => $startedOn,
            'method_applied' => $method,
        ]);

        foreach ($quantities as $lineId => $kg) {
            WasteTreatmentExecutionInput::factory()->create([
                'waste_treatment_execution_id' => $execution->id,
                'weight_distribution_line_id' => $lineId,
                'quantity_kg' => $kg,
            ]);
        }

        DB::table('waste_treatment_executions')->where('id', $execution->id)->update([
            'treatment_execution_status_id' => DB::table('treatment_execution_statuses')->where('code', 'FINALIZED')->value('id'),
            'finished_on' => $finishedOn,
            'finalized_at' => now(),
            'finalized_by' => $actor->id,
        ]);

        return $execution->fresh();
    }

    /**
     * Spec 025 (T014): trata por completo todas las fuentes de un certificado
     * (un tratamiento finalizado por residuo con el saldo que le quede a
     * cada línea), desde la primera recepción hasta hoy. Idempotente: una
     * nueva versión tras revocar reusa lo ya tratado. Reemplaza las fechas
     * manuales de los tests de la spec 021.
     */
    public static function treatCertificate(Certificate $certificate, ?string $method = null): Certificate
    {
        $today = Carbon::now('America/Bogota')->toDateString();

        foreach ($certificate->items()->get() as $item) {
            $lines = DB::table('certificate_item_sources as s')
                ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
                ->join('unload_reception_group_items as gi', 'gi.id', '=', 'l.unload_reception_group_item_id')
                ->join('unload_reception_groups as g', 'g.id', '=', 'gi.unload_reception_group_id')
                ->join('unload_receptions as r', 'r.id', '=', 'g.unload_reception_id')
                ->where('s.certificate_item_id', $item->id)
                ->get(['l.id', 'l.quantity_kg', 'r.receiving_branch_id', 'g.treatment_id', 'g.gestor_organization_id']);

            $balances = TreatmentBalance::forLines($lines->pluck('id')->map(fn ($id) => (int) $id)->all());

            if ($lines->every(fn ($line) => bccomp($balances[(int) $line->id]['balance_kg'], '0', 3) !== 1)) {
                continue;
            }

            $first = $lines->first();
            $branchTreatment = BranchTreatment::query()
                ->where('organization_id', $first->gestor_organization_id)
                ->where('branch_id', $first->receiving_branch_id)
                ->where('treatment_id', $first->treatment_id)
                ->firstOrFail();
            $actor = User::factory()->create(['tenant_organization_id' => $first->gestor_organization_id]);

            $execution = WasteTreatmentExecution::factory()->forBranchTreatment($branchTreatment, $actor)->create([
                'started_on' => $item->first_received_on?->toDateString() ?? $today,
                'method_applied' => $method ?? "Método {$item->waste_id}",
            ]);

            foreach ($lines as $line) {
                if (bccomp($balances[(int) $line->id]['balance_kg'], '0', 3) === 1) {
                    WasteTreatmentExecutionInput::factory()->create([
                        'waste_treatment_execution_id' => $execution->id,
                        'weight_distribution_line_id' => $line->id,
                        'quantity_kg' => $balances[(int) $line->id]['balance_kg'],
                    ]);
                }
            }

            DB::table('waste_treatment_executions')->where('id', $execution->id)->update([
                'treatment_execution_status_id' => DB::table('treatment_execution_statuses')->where('code', 'FINALIZED')->value('id')
                    ?? WasteTreatmentExecutionFactory::statusId('FINALIZED'),
                'finished_on' => $today,
                'finalized_at' => now(),
                'finalized_by' => $actor->id,
            ]);
        }

        return $certificate->fresh();
    }
}
