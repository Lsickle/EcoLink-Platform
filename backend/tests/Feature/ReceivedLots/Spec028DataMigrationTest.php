<?php

use App\Models\Certificate;
use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use App\Models\SecurityLog;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadReceptionGroupItem;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use App\Services\Certificates\CertificateLotAvailability;
use App\Services\Certificates\CertificateReadiness;
use Database\Factories\CertificateFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\TreatmentScenario;

// Spec 028 (T003; data-model "Migración de datos"; research R3 y R4; FR-018):
// con datos en la forma de las specs 025 y 021 (entradas y cierres por línea
// de distribución, certificados emitidos), la migración crea manejos Por
// residuo y un lote por ítem, remapea entradas y cierres al lote de su línea,
// y registra como comprometidos los kilos ya certificados en orden
// cronológico. Falla con un mensaje claro si algo no mapea.

function s28Migration(): object
{
    return require database_path('migrations/2026_12_01_000002_move_treatments_to_received_lots.php');
}

function s28Guards(): object
{
    return require database_path('migrations/2026_12_01_000003_spec028_security_review_guards.php');
}

/** Tratamiento finalizado en la forma de la spec 025 (entradas por línea). */
function s28LegacyExecution(TreatmentScenario $t, string $branchTreatmentKey, array $quantitiesByLine, string $finishedOn, string $method): int
{
    $c = $t->c;
    $branchTreatment = $c->branchTreatments[$branchTreatmentKey];
    $statusId = fn (string $code) => DB::table('treatment_execution_statuses')->where('code', $code)->value('id');

    $id = DB::table('waste_treatment_executions')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'code' => 'TRT-2026-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'organization_id' => $branchTreatment->organization_id,
        'branch_id' => $branchTreatment->branch_id,
        'treatment_id' => $branchTreatment->treatment_id,
        'branch_treatment_id' => $branchTreatment->id,
        'treatment_execution_status_id' => $statusId('IN_PROGRESS'),
        'started_on' => $finishedOn,
        'method_applied' => $method,
        'responsible_user_id' => $c->gestorOperations->id,
        'created_by' => $c->gestorOperations->id,
        'version' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ($quantitiesByLine as $lineId => $kg) {
        DB::table('waste_treatment_execution_inputs')->insert([
            'waste_treatment_execution_id' => $id, 'weight_distribution_line_id' => $lineId, 'quantity_kg' => $kg,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    DB::table('waste_treatment_executions')->where('id', $id)->update([
        'treatment_execution_status_id' => $statusId('FINALIZED'),
        'finished_on' => $finishedOn,
        'finalized_at' => now(),
        'finalized_by' => $c->gestorOperations->id,
    ]);

    return $id;
}

/** Borrador por Readiness (spec 021) emitido como lo deja la factory. */
function s28IssuedCertificate(TreatmentScenario $t, array $case): Certificate
{
    app(CertificateReadiness::class)->evaluate($case['request']->id, $t->c->gestor->id);
    $certificate = Certificate::query()->where('service_request_id', $case['request']->id)->where('gestor_organization_id', $t->c->gestor->id)->firstOrFail();

    Closure::bind(fn (Certificate $certificate) => CertificateFactory::issue($certificate), null, CertificateFactory::class)($certificate);

    return $certificate->fresh();
}

beforeEach(function () {
    $this->t = TreatmentScenario::make($this);
    $this->c = $this->t->c;
    s28Guards()->down();
    s28Migration()->down();
});

test('spec 028 FR-018 R3 R4: remapea entradas y cierres al lote y compromete lo ya certificado en orden cronológico', function () {
    $lines = $this->t->lines;
    $d = fn (int $days) => now('America/Bogota')->subDays($days)->toDateString();

    $first = s28LegacyExecution($this->t, 'A', [$lines['w1Partial']->id => '40.000'], $d(2), 'Incineración lunes');
    $second = s28LegacyExecution($this->t, 'A', [$lines['w1Partial']->id => '15.000', $lines['w1Remainder']->id => '40.000'], $d(1), 'Incineración martes');
    $closureId = DB::table('waste_treatment_balance_closures')->insertGetId([
        'uuid' => (string) Str::uuid(), 'weight_distribution_line_id' => $lines['w1Partial']->id, 'organization_id' => $this->c->gestor->id,
        'quantity_kg' => '5.000', 'justification' => 'Merma por humedad.', 'closed_by' => $this->c->gestorOperations->id, 'created_at' => now(),
    ]);
    $w2 = s28LegacyExecution($this->t, 'B', [$lines['w2']->id => '30.000'], $d(1), 'Celda');

    $certificate = s28IssuedCertificate($this->t, $this->c->direct);

    s28Migration()->up();

    $lotOf = fn (WeightDistributionLine $line) => ReceivedLot::query()->where('unload_reception_group_item_id', $line->unload_reception_group_item_id)->firstOrFail();

    // 1. Manejos Por residuo en toda recepción PLATFORM cerrada, con el modo que se habría sugerido.
    $chainGroup = UnloadReceptionGroup::query()->where('unload_reception_id', $this->c->chain['reception']->id)->firstOrFail();
    $directGroup = UnloadReceptionGroup::query()->where('unload_reception_id', $this->c->direct['partial']->id)->firstOrFail();

    expect(ReceptionGroupHandling::query()->where('mode', '!=', 'PER_WASTE')->count())->toBe(0)
        ->and(ReceivedLot::query()->where('kind', '!=', 'PER_WASTE')->count())->toBe(0)
        ->and(ReceptionGroupHandling::query()->where('unload_reception_group_id', $chainGroup->id)->value('suggested_mode'))->toBe('GROUPED')
        ->and(ReceptionGroupHandling::query()->where('unload_reception_group_id', $directGroup->id)->value('suggested_mode'))->toBe('PER_WASTE')
        ->and(ReceivedLot::query()->count())->toBe(UnloadReceptionGroupItem::query()
        ->whereHas('group.reception', fn ($reception) => $reception->where('mode', 'PLATFORM')->where('status', 'CLOSED'))->count());

    // 2. Entradas y cierres en el lote de su línea.
    expect(DB::table('waste_treatment_execution_inputs')->where('waste_treatment_execution_id', $first)->value('received_lot_id'))->toBe($lotOf($lines['w1Partial'])->id)
        ->and(DB::table('waste_treatment_execution_inputs')->where('waste_treatment_execution_id', $second)->orderBy('received_lot_id')->pluck('received_lot_id')->all())
        ->toBe(collect([$lotOf($lines['w1Partial'])->id, $lotOf($lines['w1Remainder'])->id])->sort()->values()->all())
        ->and(DB::table('waste_treatment_balance_closures')->where('id', $closureId)->value('received_lot_id'))->toBe($lotOf($lines['w1Partial'])->id);

    // 3. Compromisos: W1 parcial (60) toma lunes 40, martes 15 y el cierre 5; el remanente (40) del martes; W2 (30) de su tratamiento.
    $commitments = DB::table('certificate_lot_commitments')->where('certificate_id', $certificate->id)->orderBy('id')
        ->get(['received_lot_id', 'waste_treatment_execution_id', 'waste_treatment_balance_closure_id', 'quantity_kg', 'released_at'])
        ->map(fn ($row) => [(int) $row->received_lot_id, $row->waste_treatment_execution_id, $row->waste_treatment_balance_closure_id, $row->quantity_kg])
        ->all();

    expect($commitments)->toEqualCanonicalizing([
        [$lotOf($lines['w1Partial'])->id, $first, null, '40.000'],
        [$lotOf($lines['w1Partial'])->id, $second, null, '15.000'],
        [$lotOf($lines['w1Partial'])->id, null, $closureId, '5.000'],
        [$lotOf($lines['w1Remainder'])->id, $second, null, '40.000'],
        [$lotOf($lines['w2'])->id, $w2, null, '30.000'],
    ]);
});

// Clarification 19 (decisión del usuario 2026-11-28): un certificado emitido
// antes de Tratamientos (CER-2026-000003: 61,2 kg sin tratar) se respalda con
// compromisos de origen LEGACY; el certificado no cambia y el disponible del
// lote no queda negativo.
test('spec 028 Clarification 19 FR-018: lo certificado sin tratar queda comprometido con origen heredado (LEGACY)', function () {
    $lines = $this->t->lines;
    $certificate = s28IssuedCertificate($this->t, $this->c->direct);
    // W2 (30 kg) se trató 10 antes de migrar; W1 (60 + 40) nada.
    $partial = s28LegacyExecution($this->t, 'B', [$lines['w2']->id => '10.000'], now('America/Bogota')->subDay()->toDateString(), 'Celda');
    $before = DB::table('certificates')->where('id', $certificate->id)->first();

    s28Migration()->up();
    s28Guards()->up();

    $lotOf = fn (WeightDistributionLine $line) => ReceivedLot::query()->where('unload_reception_group_item_id', $line->unload_reception_group_item_id)->firstOrFail();
    $rows = DB::table('certificate_lot_commitments')->where('certificate_id', $certificate->id)->orderBy('id')
        ->get(['received_lot_id', 'waste_treatment_execution_id', 'is_legacy', 'quantity_kg'])
        ->map(fn ($row) => [(int) $row->received_lot_id, $row->waste_treatment_execution_id, (bool) $row->is_legacy, $row->quantity_kg])->all();

    expect($rows)->toEqualCanonicalizing([
        [$lotOf($lines['w1Partial'])->id, null, true, '60.000'],
        [$lotOf($lines['w1Remainder'])->id, null, true, '40.000'],
        [$lotOf($lines['w2'])->id, $partial, false, '10.000'],
        [$lotOf($lines['w2'])->id, null, true, '20.000'],
    ])
        ->and((array) DB::table('certificates')->where('id', $certificate->id)->first())->toBe((array) $before)
        ->and(CertificateLotAvailability::lotsInfo([$lotOf($lines['w1Partial'])->id])[$lotOf($lines['w1Partial'])->id]['available_kg'])->toBe('0.000');

    // B7: una entrada de auditoría por certificado con compromiso heredado (idempotente).
    $logs = fn () => SecurityLog::query()->where('event_type', 'CERTIFICATE_LEGACY_COMMITMENTS')->get();

    expect($logs())->toHaveCount(1)
        ->and($logs()->first()->metadata)->toMatchArray(['certificate_id' => $certificate->id, 'legacy_kg' => '120.000', 'commitments' => 3]);

    s28Guards()->down();
    s28Guards()->up();

    expect($logs())->toHaveCount(1);
});

test('spec 028 R3: una entrada cuya línea no corresponde a ningún lote hace fallar la migración', function () {
    // Recepción PLATFORM sin cerrar con una distribución confirmada (la spec 025 no exigía el cierre).
    $source = $this->c->direct['partial'];
    $reception = UnloadReception::factory()->create([
        'transport_route_id' => $source->transport_route_id,
        'tenant_organization_id' => $source->tenant_organization_id,
        'receiving_branch_id' => $source->receiving_branch_id,
        'receiving_organization_id' => $source->receiving_organization_id,
        'unload_request_id' => $source->unload_request_id,
        'mode' => UnloadReception::MODE_PLATFORM,
        'status' => UnloadReception::STATUS_DECLARED,
    ]);
    $group = UnloadReceptionGroup::factory()->create([
        'unload_reception_id' => $reception->id, 'treatment_id' => $this->c->treatmentA->id, 'gestor_organization_id' => $this->c->gestor->id,
        'waste_count' => 1, 'generator_count' => 1, 'loaded_weight_kg' => '10.000',
    ]);
    $item = UnloadReceptionGroupItem::factory()->create([
        'unload_reception_group_id' => $group->id,
        'transport_schedule_item_id' => $this->t->lines['w1Partial']->groupItem->transport_schedule_item_id,
        'loaded_weight_kg' => '10.000',
    ]);
    $distribution = WeightDistribution::factory()->automatic()->confirmed()->create(['unload_reception_id' => $reception->id]);
    $distributionGroup = WeightDistributionGroup::factory()->create([
        'weight_distribution_id' => $distribution->id, 'unload_reception_group_id' => $group->id, 'base_kg' => '10.000', 'base_source' => 'SCALE',
    ]);
    $line = WeightDistributionLine::factory()->create([
        'weight_distribution_id' => $distribution->id, 'weight_distribution_group_id' => $distributionGroup->id,
        'unload_reception_group_item_id' => $item->id, 'generator_organization_id' => $this->c->generator->id,
        'generator_branch_id' => $this->c->branch->id, 'waste_id' => $this->c->direct['wastes'][1]->id,
        'suggested_kg' => '10.000', 'quantity_kg' => '10.000',
    ]);
    s28LegacyExecution($this->t, 'A', [$line->id => '5.000'], now('America/Bogota')->toDateString(), 'Incineración');

    expect(fn () => s28Migration()->up())->toThrow(RuntimeException::class, 'waste_treatment_execution_inputs');
});
