<?php

use App\Models\File;
use App\Models\TreatmentExecutionStatus;
use App\Models\WasteTreatmentBalanceClosure;
use App\Models\WasteTreatmentExecution;
use App\Models\WasteTreatmentExecutionInput;
use App\Models\WasteTreatmentOutput;
use App\Models\WeightDistributionLine;
use Database\Factories\WasteTreatmentExecutionFactory;
use Illuminate\Support\Facades\DB;
use Tests\Support\CertificateScenario;
use Tests\Support\TreatmentScenario;

// Spec 025 (T004; data-model §1–§6): modelos, relaciones, casts y factories.

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    $this->line = WeightDistributionLine::query()->where('weight_distribution_id', $this->s->direct['distributions'][0]->id)
        ->where('waste_id', $this->s->direct['wastes'][2]->id)->firstOrFail();
    // Spec 028 (research R3): las entradas y los cierres son del lote recibido de la línea.
    $this->lot = TreatmentScenario::lotOfLine($this->line);
});

test('spec 025 T004: la factory crea un tratamiento en proceso del gestor con su habilitación', function () {
    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->s->branchTreatments['A'], $this->s->gestorOperations)->create();

    expect($execution->uuid)->not->toBeNull()
        ->and($execution->code)->toMatch('/^TRT-\d{4}-\d{6}$/')
        ->and($execution->statusCode())->toBe(TreatmentExecutionStatus::IN_PROGRESS)
        ->and($execution->organization_id)->toBe($this->s->gestor->id)
        ->and($execution->branch_id)->toBe($this->s->plant->id)
        ->and($execution->treatment_id)->toBe($this->s->treatmentA->id)
        ->and($execution->branchTreatment->is($this->s->branchTreatments['A']))->toBeTrue()
        ->and($execution->isEditable())->toBeTrue()
        ->and($execution->isFinalized())->toBeFalse()
        ->and($execution->started_on)->not->toBeNull();
});

test('spec 025 T004: entradas, subproductos, evidencias y estados finalizado/anulado', function () {
    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->s->branchTreatments['B'], $this->s->gestorOperations)->create();
    $input = WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $execution->id, 'received_lot_id' => $this->lot->id, 'quantity_kg' => '12.5']);
    WasteTreatmentOutput::factory()->create(['waste_treatment_execution_id' => $execution->id]);
    $file = File::factory()->create(['entity_type' => 'TREATMENT_EXECUTION', 'entity_id' => $execution->id]);
    $execution->evidences()->attach($file->id, ['uploaded_by' => $this->s->gestorOperations->id]);

    $execution = $execution->fresh();

    expect($execution->inputs)->toHaveCount(1)
        ->and($input->quantity_kg)->toBe('12.500')
        ->and($input->lot->is($this->lot))->toBeTrue()
        ->and($this->lot->inputs()->count())->toBe(1)
        ->and($execution->outputs)->toHaveCount(1)
        ->and($execution->evidences->pluck('id')->all())->toBe([$file->id])
        ->and($file->resolveEntity()?->is($execution))->toBeTrue();

    $finalized = WasteTreatmentExecution::factory()->forBranchTreatment($this->s->branchTreatments['A'], $this->s->gestorOperations)->finalized()->create();
    $cancelled = WasteTreatmentExecution::factory()->forBranchTreatment($this->s->branchTreatments['A'], $this->s->gestorOperations)->cancelled()->create();

    expect($finalized->statusCode())->toBe(TreatmentExecutionStatus::FINALIZED)
        ->and($finalized->isFinalized())->toBeTrue()
        ->and($finalized->isEditable())->toBeFalse()
        ->and($cancelled->statusCode())->toBe(TreatmentExecutionStatus::CANCELLED)
        ->and($cancelled->isCancelled())->toBeTrue()
        ->and($cancelled->isEditable())->toBeFalse();
});

test('spec 025 T004: cierre de saldo de un lote (spec 028)', function () {
    // Decisión 3 (2026-11-27): el cierre exige un tratamiento finalizado con cantidad.
    $execution = WasteTreatmentExecution::factory()->forBranchTreatment($this->s->branchTreatments['B'], $this->s->gestorOperations)->create();
    WasteTreatmentExecutionInput::factory()->create(['waste_treatment_execution_id' => $execution->id, 'received_lot_id' => $this->lot->id, 'quantity_kg' => '27']);
    DB::table('waste_treatment_executions')->where('id', $execution->id)->update([
        'treatment_execution_status_id' => WasteTreatmentExecutionFactory::statusId('FINALIZED'),
        'finished_on' => now()->toDateString(), 'finalized_at' => now(), 'finalized_by' => $this->s->gestorOperations->id,
    ]);

    $closure = WasteTreatmentBalanceClosure::factory()->create([
        'received_lot_id' => $this->lot->id,
        'organization_id' => $this->s->gestor->id,
        'quantity_kg' => '3',
        'closed_by' => $this->s->gestorOperations->id,
    ]);

    expect($closure->uuid)->not->toBeNull()
        ->and($closure->quantity_kg)->toBe('3.000')
        ->and($closure->lot->is($this->lot))->toBeTrue()
        ->and($this->lot->closures()->sole()->is($closure))->toBeTrue();
});
