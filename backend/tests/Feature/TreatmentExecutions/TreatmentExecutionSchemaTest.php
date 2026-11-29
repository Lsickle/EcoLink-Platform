<?php

use App\Models\Organization;
use App\Models\WeightDistributionLine;
use App\Models\WeightDistributionStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CertificateScenario;
use Tests\Support\TreatmentScenario;

// Spec 025 (T003; data-model §1–§6; research R2, R3, R4 y R6): tablas del
// registro de tratamientos con sus CHECK, UNIQUE y triggers: finalizado y
// anulado inmutables (FR-008, RN-TRT-026/037) y cierre de saldo de solo
// inserción (FR-010). Spec 028 (T003; data-model "Triggers que cambian"):
// entradas y cierres sobre lotes recibidos de recepciones PLATFORM cerradas
// del gestor y del mismo tratamiento, nunca más que el tope del grupo
// (FR-005, SC-002), varios cierres por lote (Clarification 16) y la
// distribución se anula aunque haya tratamientos (FR-014).

function trt25Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

function trt25StatusId(string $code): int
{
    return DB::table('treatment_execution_statuses')->where('code', $code)->value('id')
        ?? DB::table('treatment_execution_statuses')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'tenant_organization_id' => Organization::query()->where('is_platform_tenant', true)->value('id') ?? Organization::factory()->create()->id,
            'code' => $code,
            'name' => $code,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
}

/** @return array<string, mixed> */
function trt25ExecutionRow(CertificateScenario $s, array $overrides = []): array
{
    return array_replace([
        'uuid' => (string) Str::uuid(),
        'code' => 'TRT-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'organization_id' => $s->gestor->id,
        'branch_id' => $s->plant->id,
        // Spec 028: por defecto el tratamiento B, el del lote de W2 (la entrada exige el mismo tratamiento).
        'treatment_id' => $s->treatmentB->id,
        'branch_treatment_id' => $s->branchTreatments['B']->id,
        'treatment_execution_status_id' => trt25StatusId('IN_PROGRESS'),
        'started_on' => now()->subDay()->toDateString(),
        'responsible_user_id' => $s->gestorOperations->id,
        'created_by' => $s->gestorOperations->id,
        'version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides);
}

function trt25Execution(CertificateScenario $s, array $overrides = []): int
{
    return DB::table('waste_treatment_executions')->insertGetId(trt25ExecutionRow($s, $overrides));
}

function trt25Input(int $executionId, int $lotId, string $kg): int
{
    return DB::table('waste_treatment_execution_inputs')->insertGetId([
        'waste_treatment_execution_id' => $executionId,
        'received_lot_id' => $lotId,
        'quantity_kg' => $kg,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function trt25Finalize(int $executionId, CertificateScenario $s): void
{
    DB::table('waste_treatment_executions')->where('id', $executionId)->update([
        'treatment_execution_status_id' => trt25StatusId('FINALIZED'),
        'finished_on' => now()->toDateString(),
        'finalized_at' => now(),
        'finalized_by' => $s->gestorOperations->id,
    ]);
}

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    // W2 de `direct` (30 kg en la parada 2).
    $this->line = WeightDistributionLine::query()->where('weight_distribution_id', $this->s->direct['distributions'][0]->id)
        ->where('waste_id', $this->s->direct['wastes'][2]->id)->firstOrFail();
    // Spec 028: su lote recibido Por residuo (grupo B pesado en 30 kg).
    $this->lot = TreatmentScenario::lotOfLine($this->line);
});

test('spec 025 T003: tablas, columnas y treatments.requires_evidence en false por defecto', function () {
    expect(Schema::hasColumn('treatments', 'requires_evidence'))->toBeTrue()
        ->and(DB::table('treatments')->where('id', $this->s->treatmentA->id)->value('requires_evidence'))->toBeFalse()
        ->and(Schema::hasColumns('treatment_execution_statuses', ['id', 'uuid', 'tenant_organization_id', 'code', 'name', 'sort_order', 'is_initial', 'is_final']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_executions', [
            'id', 'uuid', 'code', 'organization_id', 'branch_id', 'treatment_id', 'branch_treatment_id', 'treatment_execution_status_id',
            'started_on', 'finished_on', 'method_applied', 'observations', 'responsible_user_id', 'cancellation_reason', 'version',
            'created_by', 'finalized_by', 'finalized_at', 'cancelled_by', 'cancelled_at', 'created_at', 'updated_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_execution_inputs', ['id', 'waste_treatment_execution_id', 'received_lot_id', 'quantity_kg']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_outputs', ['id', 'waste_treatment_execution_id', 'kind', 'description', 'quantity', 'measurement_unit_id', 'destination']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_execution_files', ['waste_treatment_execution_id', 'file_id', 'uploaded_by', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_balance_closures', ['id', 'uuid', 'received_lot_id', 'organization_id', 'quantity_kg', 'justification', 'closed_by', 'created_at']))->toBeTrue();
});

test('spec 025 FR-009: CHECK de fechas, finalizado con fecha de fin y anulado con motivo', function () {
    trt25Fails(fn () => trt25Execution($this->s, ['started_on' => '2026-11-20', 'finished_on' => '2026-11-19']), 'waste_treatment_executions_dates_check');
    trt25Fails(fn () => trt25Execution($this->s, ['finalized_at' => now(), 'finalized_by' => $this->s->gestorOperations->id]), 'waste_treatment_executions_finalized_check');
    trt25Fails(fn () => trt25Execution($this->s, ['cancelled_at' => now(), 'cancelled_by' => $this->s->gestorOperations->id]), 'waste_treatment_executions_cancelled_check');
    trt25Fails(fn () => trt25Execution($this->s, ['cancelled_at' => now(), 'cancelled_by' => $this->s->gestorOperations->id, 'cancellation_reason' => '   ']), 'waste_treatment_executions_cancelled_check');
});

test('spec 025 FR-008 RN-TRT-026: finalizado inmutable y sin DELETE, también sus entradas', function () {
    $execution = trt25Execution($this->s);
    $input = trt25Input($execution, $this->lot->id, '10.000');
    trt25Finalize($execution, $this->s);

    trt25Fails(fn () => DB::table('waste_treatment_executions')->where('id', $execution)->update(['observations' => 'cambio']), 'waste_treatment_executions: el tratamiento');
    trt25Fails(fn () => DB::table('waste_treatment_executions')->where('id', $execution)->delete(), 'waste_treatment_executions: no se borra');
    trt25Fails(fn () => DB::table('waste_treatment_execution_inputs')->where('id', $input)->update(['quantity_kg' => '5.000']), 'tratamiento finalizado o anulado');
    trt25Fails(fn () => trt25Input($execution, TreatmentScenario::lotOfLine($this->s->direct['distributions'][0]->lines()->where('id', '!=', $this->line->id)->firstOrFail())->id, '1.000'), 'tratamiento finalizado o anulado');
});

test('spec 025 FR-008: anulado también inmutable', function () {
    $execution = trt25Execution($this->s);
    DB::table('waste_treatment_executions')->where('id', $execution)->update([
        'treatment_execution_status_id' => trt25StatusId('CANCELLED'),
        'cancelled_at' => now(),
        'cancelled_by' => $this->s->gestorOperations->id,
        'cancellation_reason' => 'Registro duplicado.',
    ]);

    trt25Fails(fn () => DB::table('waste_treatment_executions')->where('id', $execution)->update(['observations' => 'x']), 'waste_treatment_executions: el tratamiento');
});

test('spec 025 R2: un lote una sola vez por tratamiento; cantidad >= 0', function () {
    $execution = trt25Execution($this->s, ['treatment_id' => $this->s->treatmentB->id, 'branch_treatment_id' => $this->s->branchTreatments['B']->id]);
    trt25Input($execution, $this->lot->id, '10.000');

    trt25Fails(fn () => trt25Input($execution, $this->lot->id, '1.000'), 'unique');
    trt25Fails(fn () => trt25Input(trt25Execution($this->s, ['treatment_id' => $this->s->treatmentB->id, 'branch_treatment_id' => $this->s->branchTreatments['B']->id]), $this->lot->id, '-1.000'), 'waste_treatment_execution_inputs_quantity_check');
});

test('spec 028 FR-004 M3: la entrada exige un lote del mismo gestor y tratamiento; ya no exige la distribución', function () {
    // Lote del tratamiento B en un tratamiento A.
    $treatmentA = ['treatment_id' => $this->s->treatmentA->id, 'branch_treatment_id' => $this->s->branchTreatments['A']->id];
    trt25Fails(fn () => trt25Input(trt25Execution($this->s, $treatmentA), $this->lot->id, '1.000'), 'mismo tratamiento');

    // Lote de otro gestor.
    $gestor2Lot = TreatmentScenario::lotOfLine($this->s->twoGestors['distributions'][1]->lines()->firstOrFail());
    trt25Fails(fn () => trt25Input(trt25Execution($this->s, $treatmentA), $gestor2Lot->id, '1.000'), 'mismo gestor');

    // Con la distribución en borrador, la entrada se acepta (FR-004).
    $draft = $this->s->directCase(confirm: false)['distributions'][0];
    $draftLot = TreatmentScenario::lotOfLine($draft->lines()->where('waste_id', '!=', $this->line->waste_id)->firstOrFail());
    $id = trt25Input(trt25Execution($this->s, ['treatment_id' => $draftLot->treatment_id, 'branch_treatment_id' => $this->s->branchTreatments[$draftLot->treatment_id === $this->s->treatmentA->id ? 'A' : 'B']->id]), $draftLot->id, '1.000');

    expect($id)->toBeGreaterThan(0);
});

test('spec 028 FR-005 SC-002: finalizar no supera el tope del grupo (defensa en la base)', function () {
    $treatmentB = ['treatment_id' => $this->s->treatmentB->id, 'branch_treatment_id' => $this->s->branchTreatments['B']->id];
    $first = trt25Execution($this->s, $treatmentB);
    trt25Input($first, $this->lot->id, '20.000');
    trt25Finalize($first, $this->s);

    $second = trt25Execution($this->s, $treatmentB);
    trt25Input($second, $this->lot->id, '15.000');

    trt25Fails(fn () => trt25Finalize($second, $this->s), 'tope del grupo');
});

test('spec 025 FR-010 spec 028 Clarification 16: cierres de saldo por lote, > 0, dentro del saldo del lote (Clarification 20) y de solo inserción', function () {
    $row = fn (string $kg) => [
        'uuid' => (string) Str::uuid(),
        'received_lot_id' => $this->lot->id,
        'organization_id' => $this->s->gestor->id,
        'quantity_kg' => $kg,
        'justification' => 'Merma por humedad.',
        'closed_by' => $this->s->gestorOperations->id,
        'created_at' => now(),
    ];

    // Decisión 3 (2026-11-27): sin un tratamiento finalizado con cantidad, no se cierra.
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('1.000')), 'tratamiento finalizado antes de cerrar');
    $treated = trt25Execution($this->s, ['treatment_id' => $this->s->treatmentB->id, 'branch_treatment_id' => $this->s->branchTreatments['B']->id]);
    trt25Input($treated, $this->lot->id, '10.000');
    trt25Finalize($treated, $this->s);

    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('0.000')), 'waste_treatment_balance_closures_quantity_check');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('20.001')), 'supera el saldo');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert([...$row('1.000'), 'justification' => ' ']), 'waste_treatment_balance_closures_justification_check');

    DB::table('waste_treatment_balance_closures')->insert($row('10.000'));
    // Clarification 16: un segundo cierre del mismo lote.
    DB::table('waste_treatment_balance_closures')->insert($row('5.000'));
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('5.001')), 'supera el saldo');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->update(['justification' => 'otra']), 'solo inserción');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->delete(), 'solo inserción');
});

test('spec 028 FR-014 (reemplaza el FR-013 de la 025): la distribución se anula aunque tenga tratamientos', function () {
    $distribution = $this->s->direct['distributions'][0];
    trt25Input(trt25Execution($this->s, ['treatment_id' => $this->s->treatmentB->id, 'branch_treatment_id' => $this->s->branchTreatments['B']->id]), $this->lot->id, '5.000');

    $annul = fn () => DB::table('weight_distributions')->where('id', $distribution->id)->update([
        'weight_distribution_status_id' => DB::table('weight_distribution_statuses')->where('code', WeightDistributionStatus::ANNULLED)->value('id'),
        'annulled_at' => now(),
        'annulled_by_user_id' => $this->s->gestorAdmin->id,
        'annulment_reason' => 'Prueba.',
        'version' => $distribution->version + 1,
    ]);

    $annul();

    expect(DB::table('weight_distributions')->where('id', $distribution->id)->value('annulled_at'))->not->toBeNull();
});

test('spec 025 R2: document_sequences admite TREATMENT_EXECUTION', function () {
    DB::table('document_sequences')->insert([
        'organization_id' => $this->s->gestor->id, 'sequence_code' => 'TREATMENT_EXECUTION', 'year' => 2026, 'last_value' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    expect(DB::table('document_sequences')->where('sequence_code', 'TREATMENT_EXECUTION')->count())->toBe(1);
});
