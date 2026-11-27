<?php

use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WeightDistributionLine;
use App\Services\Treatments\TreatmentBalance;
use Database\Factories\WasteTreatmentExecutionFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\CertificateScenario;

// Spec 025 (T007; FR-001, FR-005, research R1): saldo por línea = distribuido
// − tratado (finalizados) − cerrado; lo en proceso es "comprometido" y no
// descuenta; anulados no cuentan. Consultas agregadas, sin N+1.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    $lines = WeightDistributionLine::query()->where('weight_distribution_id', $this->s->direct['distributions'][0]->id)->get()->keyBy('waste_id');
    $this->w1 = $lines[$this->s->direct['wastes'][1]->id]; // 60 kg
    $this->w2 = $lines[$this->s->direct['wastes'][2]->id]; // 30 kg
});

function trt25Exec(CertificateScenario $s, string $key): WasteTreatmentExecution
{
    return WasteTreatmentExecution::factory()->forBranchTreatment($s->branchTreatments[$key], $s->gestorOperations)->create();
}

function trt25AddInput(WasteTreatmentExecution $execution, WeightDistributionLine $line, string $kg): void
{
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $execution->id, 'weight_distribution_line_id' => $line->id, 'quantity_kg' => $kg]);
}

test('spec 025 FR-001: sin tratamientos el saldo es lo distribuido', function () {
    $balance = TreatmentBalance::forLines([$this->w1->id, $this->w2->id]);

    expect($balance[$this->w1->id])->toBe([
        'distributed_kg' => '60.000', 'treated_kg' => '0.000', 'committed_kg' => '0.000', 'closed_kg' => '0.000', 'balance_kg' => '60.000', 'available_kg' => '60.000',
    ])->and($balance[$this->w2->id]['balance_kg'])->toBe('30.000');
});

test('spec 025 FR-005 R1: finalizado descuenta, en proceso compromete, anulado no cuenta, cierre descuenta', function () {
    $finalized = trt25Exec($this->s, 'A');
    trt25AddInput($finalized, $this->w1, '20.000');
    DB::table('waste_treatment_executions')->where('id', $finalized->id)->update([
        'treatment_execution_status_id' => WasteTreatmentExecutionFactory::statusId('FINALIZED'),
        'finished_on' => now()->toDateString(), 'finalized_at' => now(), 'finalized_by' => $this->s->gestorOperations->id,
    ]);

    $inProgress = trt25Exec($this->s, 'A');
    trt25AddInput($inProgress, $this->w1, '15.000');

    $cancelled = trt25Exec($this->s, 'A');
    trt25AddInput($cancelled, $this->w1, '25.000');
    DB::table('waste_treatment_executions')->where('id', $cancelled->id)->update([
        'treatment_execution_status_id' => WasteTreatmentExecutionFactory::statusId('CANCELLED'),
        'cancelled_at' => now(), 'cancelled_by' => $this->s->gestorOperations->id, 'cancellation_reason' => 'Error.',
    ]);

    WasteTreatmentBalanceClosure::factory()->create([
        'weight_distribution_line_id' => $this->w1->id, 'organization_id' => $this->s->gestor->id, 'quantity_kg' => '5.000', 'closed_by' => $this->s->gestorOperations->id,
    ]);

    $balance = TreatmentBalance::forLines([$this->w1->id]);

    expect($balance[$this->w1->id])->toBe([
        'distributed_kg' => '60.000', 'treated_kg' => '20.000', 'committed_kg' => '15.000', 'closed_kg' => '5.000', 'balance_kg' => '35.000', 'available_kg' => '20.000',
    ]);

    // Para validar el propio tratamiento en proceso, su cantidad no compromete.
    expect(TreatmentBalance::forLines([$this->w1->id], excludeExecutionId: $inProgress->id)[$this->w1->id]['available_kg'])->toBe('35.000');
});

test('spec 025 T007: consultas constantes con muchas líneas (sin N+1)', function () {
    $ids = WeightDistributionLine::query()->pluck('id')->all();

    DB::enableQueryLog();
    TreatmentBalance::forLines($ids);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(3);
});

test('spec 025 R6: lockLines bloquea las líneas y devuelve sus ids en orden', function () {
    $locked = DB::transaction(fn () => TreatmentBalance::lockLines([$this->w2->id, $this->w1->id]));

    expect($locked)->toBe(collect([$this->w1->id, $this->w2->id])->sort()->values()->all());
});
