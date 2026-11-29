<?php

use App\Models\ReceivedLot;
use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WeightDistributionLine;
use App\Services\Treatments\TreatmentBalance;
use Database\Factories\WasteTreatmentExecutionFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\CertificateScenario;
use Tests\Support\TreatmentScenario;

// Spec 025 (T007; FR-001, FR-005, research R1): saldo = distribuido − tratado
// (finalizados) − cerrado; lo en proceso es "en curso" y no descuenta;
// anulados no cuentan. Consultas agregadas, sin N+1. Spec 028 (research R3):
// por lote recibido; lo asignable (`available_kg`) se controla por grupo.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    $lines = WeightDistributionLine::query()->where('weight_distribution_id', $this->s->direct['distributions'][0]->id)->get()->keyBy('waste_id');
    $this->w1 = TreatmentScenario::lotOfLine($lines[$this->s->direct['wastes'][1]->id]); // 60 kg
    $this->w2 = TreatmentScenario::lotOfLine($lines[$this->s->direct['wastes'][2]->id]); // 30 kg
});

function trt25Exec(CertificateScenario $s, string $key): WasteTreatmentExecution
{
    return WasteTreatmentExecution::factory()->forBranchTreatment($s->branchTreatments[$key], $s->gestorOperations)->create();
}

function trt25AddInput(WasteTreatmentExecution $execution, ReceivedLot $lot, string $kg): void
{
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $execution->id, 'received_lot_id' => $lot->id, 'quantity_kg' => $kg]);
}

test('spec 025 FR-001: sin tratamientos el saldo es lo distribuido', function () {
    $balance = TreatmentBalance::forLots([$this->w1->id, $this->w2->id]);

    expect(array_intersect_key($balance[$this->w1->id], array_flip(['kind', 'cap_kg', 'distributed_kg', 'distribution', 'treated_kg', 'in_progress_kg', 'closed_kg', 'balance_kg', 'available_kg', 'difference_kg'])))->toBe([
        'kind' => 'PER_WASTE', 'cap_kg' => '60.000', 'distributed_kg' => '60.000', 'distribution' => 'CONFIRMED',
        'treated_kg' => '0.000', 'in_progress_kg' => '0.000', 'closed_kg' => '0.000', 'balance_kg' => '60.000', 'available_kg' => '60.000', 'difference_kg' => '0.000',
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
        'received_lot_id' => $this->w1->id, 'organization_id' => $this->s->gestor->id, 'quantity_kg' => '5.000', 'closed_by' => $this->s->gestorOperations->id,
    ]);

    $balance = TreatmentBalance::forLots([$this->w1->id])[$this->w1->id];

    // Spec 028 Clarification 20: lo asignable del grupo (tope 60) ya no resta lo cerrado: 60 − 20 − 15.
    expect([$balance['treated_kg'], $balance['in_progress_kg'], $balance['closed_kg'], $balance['balance_kg'], $balance['available_kg']])
        ->toBe(['20.000', '15.000', '5.000', '35.000', '25.000']);

    // Para validar el propio tratamiento en proceso, su cantidad no compromete.
    expect(TreatmentBalance::forLots([$this->w1->id], excludeExecutionId: $inProgress->id)[$this->w1->id]['available_kg'])->toBe('40.000');
});

test('spec 025 T007: consultas constantes con muchos lotes (sin N+1)', function () {
    $ids = ReceivedLot::query()->pluck('id')->all();

    DB::enableQueryLog();
    TreatmentBalance::forLots($ids);
    $queries = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queries)->toBeLessThanOrEqual(5);
});

test('spec 028 R3: lockForLots bloquea los manejos de los grupos y devuelve sus ids en orden', function () {
    $locked = DB::transaction(fn () => TreatmentBalance::lockForLots([$this->w2->id, $this->w1->id]));
    $expected = DB::table('reception_group_handlings')->whereIn('unload_reception_group_id', [$this->w1->unload_reception_group_id, $this->w2->unload_reception_group_id])
        ->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

    expect($locked)->toBe($expected);
});
