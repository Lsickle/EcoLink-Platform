<?php

namespace Tests\Support;

use App\Models\BranchTreatment;
use App\Models\Certificate;
use App\Models\ReceivedLot;
use App\Models\User;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WeightDistributionLine;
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
 * Spec 028 (research R3): cada línea tiene su lote recibido Por residuo
 * (`lots`, mismas llaves), como los datos migrados (FR-018). `treat()` deja
 * finalizado un tratamiento sobre lotes dados, sin pasar por la API (para
 * los tests del certificado y de la consulta).
 */
final class TreatmentScenario
{
    public CertificateScenario $c;

    /** @var array<string, WeightDistributionLine> */
    public array $lines;

    /** @var array<string, ReceivedLot> */
    public array $lots;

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
        $s->lots = array_map(fn (WeightDistributionLine $line) => self::lotOfLine($line), $s->lines);

        return $s;
    }

    /** Spec 028: el lote Por residuo del ítem de la línea. */
    public static function lotOfLine(WeightDistributionLine $line): ReceivedLot
    {
        return ReceivedLot::query()->where('kind', ReceivedLot::KIND_PER_WASTE)
            ->where('unload_reception_group_item_id', $line->unload_reception_group_item_id)->firstOrFail();
    }

    /** Spec 028: tratamiento finalizado del gestor del lote con `$kg` en él (habilitación de su sede y tratamiento). */
    public static function finalizedExecutionFor(CertificateScenario $c, ReceivedLot $lot, string $kg, ?string $startedOn = null, ?string $finishedOn = null, string $method = 'Incineración controlada'): WasteTreatmentExecution
    {
        $branchTreatment = BranchTreatment::query()->where('organization_id', $lot->gestor_organization_id)
            ->where('branch_id', $lot->receiving_branch_id)->where('treatment_id', $lot->treatment_id)->firstOrFail();
        $actor = $lot->gestor_organization_id === $c->gestor->id ? $c->gestorOperations : $c->gestor2Admin;

        return self::finalize($branchTreatment, $actor, [$lot->id => $kg], $startedOn ?? now()->subDay()->toDateString(), $finishedOn ?? now()->toDateString(), $method);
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

        return self::finalize($branchTreatment, $actor, $quantities, $startedOn, $finishedOn, $method);
    }

    /**
     * @param  array<int, string>  $quantities  id de lote => kg
     */
    public static function finalize(BranchTreatment $branchTreatment, User $actor, array $quantities, string $startedOn, string $finishedOn, string $method = 'Incineración controlada'): WasteTreatmentExecution
    {
        $execution = WasteTreatmentExecution::factory()->forBranchTreatment($branchTreatment, $actor)->create([
            'started_on' => $startedOn,
            'method_applied' => $method,
        ]);

        foreach ($quantities as $lotId => $kg) {
            WasteTreatmentExecutionInput::factory()->create([
                'waste_treatment_execution_id' => $execution->id,
                'received_lot_id' => $lotId,
                'quantity_kg' => $kg,
            ]);
        }

        DB::table('waste_treatment_executions')->where('id', $execution->id)->update([
            'treatment_execution_status_id' => DB::table('treatment_execution_statuses')->where('code', 'FINALIZED')->value('id')
                ?? WasteTreatmentExecutionFactory::statusId('FINALIZED'),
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
            // Spec 028: lo que le falta a cada lote de sus fuentes (Por residuo:
            // lo distribuido menos lo tratado y cerrado).
            $needs = DB::table('certificate_item_sources as s')
                ->join('weight_distribution_lines as l', 'l.id', '=', 's.weight_distribution_line_id')
                ->join('received_lots as lot', fn ($join) => $join->on('lot.unload_reception_group_item_id', '=', 'l.unload_reception_group_item_id')->where('lot.kind', ReceivedLot::KIND_PER_WASTE))
                ->where('s.certificate_item_id', $item->id)
                ->get(['lot.id as lot_id', 's.quantity_kg']);

            $quantities = [];

            foreach ($needs as $need) {
                $done = bcadd((string) DB::table('waste_treatment_execution_inputs as i')
                    ->join('waste_treatment_executions as e', 'e.id', '=', 'i.waste_treatment_execution_id')
                    ->where('i.received_lot_id', $need->lot_id)->whereNotNull('e.finalized_at')->sum('i.quantity_kg'),
                    (string) DB::table('waste_treatment_balance_closures')->where('received_lot_id', $need->lot_id)->sum('quantity_kg'), 3);
                $committed = (string) DB::table('certificate_lot_commitments')->where('received_lot_id', $need->lot_id)->whereNull('released_at')->sum('quantity_kg');
                $missing = bcsub((string) $need->quantity_kg, bcsub($done, $committed, 3), 3);

                if (bccomp($missing, '0', 3) === 1) {
                    $quantities[(int) $need->lot_id] = bcadd($quantities[(int) $need->lot_id] ?? '0', $missing, 3);
                }
            }

            if ($quantities === []) {
                continue;
            }

            $lot = ReceivedLot::query()->findOrFail(array_key_first($quantities));
            $branchTreatment = BranchTreatment::query()
                ->where('organization_id', $lot->gestor_organization_id)
                ->where('branch_id', $lot->receiving_branch_id)
                ->where('treatment_id', $lot->treatment_id)
                ->firstOrFail();
            $actor = User::factory()->create(['tenant_organization_id' => $lot->gestor_organization_id]);

            self::finalize($branchTreatment, $actor, $quantities, $item->first_received_on?->toDateString() ?? $today, $today, $method ?? "Método {$item->waste_id}");
        }

        return $certificate->fresh();
    }
}
