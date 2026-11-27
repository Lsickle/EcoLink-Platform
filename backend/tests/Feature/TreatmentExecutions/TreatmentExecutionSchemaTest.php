<?php

use App\Models\Organization;
use App\Models\WeightDistributionLine;
use App\Models\WeightDistributionStatus;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CertificateScenario;

// Spec 025 (T003; data-model §1–§6; research R2, R3, R4 y R6): tablas del
// registro de tratamientos con sus CHECK, UNIQUE y triggers: finalizado y
// anulado inmutables (FR-008, RN-TRT-026/037), entradas solo sobre líneas
// confirmadas, nunca más de lo distribuido (FR-005, RN-067, SC-002), cierre
// de saldo de solo inserción (FR-010) y distribución con tratamientos no
// anulable (FR-013).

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
        'treatment_id' => $s->treatmentA->id,
        'branch_treatment_id' => $s->branchTreatments['A']->id,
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

function trt25Input(int $executionId, int $lineId, string $kg): int
{
    return DB::table('waste_treatment_execution_inputs')->insertGetId([
        'waste_treatment_execution_id' => $executionId,
        'weight_distribution_line_id' => $lineId,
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
        ->and(Schema::hasColumns('waste_treatment_execution_inputs', ['id', 'waste_treatment_execution_id', 'weight_distribution_line_id', 'quantity_kg']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_outputs', ['id', 'waste_treatment_execution_id', 'kind', 'description', 'quantity', 'measurement_unit_id', 'destination']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_execution_files', ['waste_treatment_execution_id', 'file_id', 'uploaded_by', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumns('waste_treatment_balance_closures', ['id', 'uuid', 'weight_distribution_line_id', 'organization_id', 'quantity_kg', 'justification', 'closed_by', 'created_at']))->toBeTrue();
});

test('spec 025 FR-009: CHECK de fechas, finalizado con fecha de fin y anulado con motivo', function () {
    trt25Fails(fn () => trt25Execution($this->s, ['started_on' => '2026-11-20', 'finished_on' => '2026-11-19']), 'waste_treatment_executions_dates_check');
    trt25Fails(fn () => trt25Execution($this->s, ['finalized_at' => now(), 'finalized_by' => $this->s->gestorOperations->id]), 'waste_treatment_executions_finalized_check');
    trt25Fails(fn () => trt25Execution($this->s, ['cancelled_at' => now(), 'cancelled_by' => $this->s->gestorOperations->id]), 'waste_treatment_executions_cancelled_check');
    trt25Fails(fn () => trt25Execution($this->s, ['cancelled_at' => now(), 'cancelled_by' => $this->s->gestorOperations->id, 'cancellation_reason' => '   ']), 'waste_treatment_executions_cancelled_check');
});

test('spec 025 FR-008 RN-TRT-026: finalizado inmutable y sin DELETE, también sus entradas', function () {
    $execution = trt25Execution($this->s);
    $input = trt25Input($execution, $this->line->id, '10.000');
    trt25Finalize($execution, $this->s);

    trt25Fails(fn () => DB::table('waste_treatment_executions')->where('id', $execution)->update(['observations' => 'cambio']), 'waste_treatment_executions: el tratamiento');
    trt25Fails(fn () => DB::table('waste_treatment_executions')->where('id', $execution)->delete(), 'waste_treatment_executions: no se borra');
    trt25Fails(fn () => DB::table('waste_treatment_execution_inputs')->where('id', $input)->update(['quantity_kg' => '5.000']), 'tratamiento finalizado o anulado');
    trt25Fails(fn () => trt25Input($execution, $this->s->direct['distributions'][0]->lines()->where('id', '!=', $this->line->id)->value('id'), '1.000'), 'tratamiento finalizado o anulado');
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

test('spec 025 R2: una línea una sola vez por tratamiento; cantidad >= 0', function () {
    $execution = trt25Execution($this->s);
    trt25Input($execution, $this->line->id, '10.000');

    trt25Fails(fn () => trt25Input($execution, $this->line->id, '1.000'), 'unique');
    trt25Fails(fn () => trt25Input(trt25Execution($this->s), $this->line->id, '-1.000'), 'waste_treatment_execution_inputs_quantity_check');
});

test('spec 025 R1: la entrada exige una línea de distribución confirmada y no anulada', function () {
    $draft = $this->s->directCase(confirm: false)['distributions'][0];
    $draftLine = $draft->lines()->value('id');

    trt25Fails(fn () => trt25Input(trt25Execution($this->s), $draftLine, '1.000'), 'distribución confirmada');
});

test('spec 025 FR-005 SC-002: finalizar no supera lo distribuido (defensa en la base)', function () {
    $first = trt25Execution($this->s);
    trt25Input($first, $this->line->id, '20.000');
    trt25Finalize($first, $this->s);

    $second = trt25Execution($this->s);
    trt25Input($second, $this->line->id, '15.000');

    trt25Fails(fn () => trt25Finalize($second, $this->s), 'supera lo distribuido');
});

test('spec 025 FR-010: cierre de saldo único por línea, > 0, dentro del saldo y de solo inserción', function () {
    $row = fn (string $kg) => [
        'uuid' => (string) Str::uuid(),
        'weight_distribution_line_id' => $this->line->id,
        'organization_id' => $this->s->gestor->id,
        'quantity_kg' => $kg,
        'justification' => 'Merma por humedad.',
        'closed_by' => $this->s->gestorOperations->id,
        'created_at' => now(),
    ];

    // Decisión 3 (2026-11-27): sin un tratamiento finalizado con cantidad, no se cierra.
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('1.000')), 'tratamiento finalizado antes de cerrar');
    $treated = trt25Execution($this->s);
    trt25Input($treated, $this->line->id, '10.000');
    trt25Finalize($treated, $this->s);

    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('0.000')), 'waste_treatment_balance_closures_quantity_check');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('21.000')), 'supera lo distribuido');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert([...$row('1.000'), 'justification' => ' ']), 'waste_treatment_balance_closures_justification_check');

    DB::table('waste_treatment_balance_closures')->insert($row('10.000'));

    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->insert($row('1.000')), 'unique');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->update(['justification' => 'otra']), 'solo inserción');
    trt25Fails(fn () => DB::table('waste_treatment_balance_closures')->delete(), 'solo inserción');
});

test('spec 025 FR-013: no se anula una distribución con tratamientos en proceso o finalizados', function () {
    $distribution = $this->s->direct['distributions'][0];
    trt25Input(trt25Execution($this->s), $this->line->id, '5.000');

    $annul = fn () => DB::table('weight_distributions')->where('id', $distribution->id)->update([
        'weight_distribution_status_id' => DB::table('weight_distribution_statuses')->where('code', WeightDistributionStatus::ANNULLED)->value('id'),
        'annulled_at' => now(),
        'annulled_by_user_id' => $this->s->gestorAdmin->id,
        'annulment_reason' => 'Prueba.',
        'version' => $distribution->version + 1,
    ]);

    trt25Fails($annul, 'tiene tratamientos');

    DB::table('waste_treatment_executions')->update([
        'treatment_execution_status_id' => trt25StatusId('CANCELLED'),
        'cancelled_at' => now(),
        'cancelled_by' => $this->s->gestorOperations->id,
        'cancellation_reason' => 'Error.',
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
