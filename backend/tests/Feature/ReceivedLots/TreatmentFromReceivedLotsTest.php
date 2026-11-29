<?php

use App\Models\ReceptionGroupHandling;
use App\Models\WasteTreatmentExecution;
use App\Models\WeightDistributionStatus;
use App\Services\Treatments\TreatmentBalance;
use App\Services\WeightDistribution\WeightDistributionService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GroupedLotScenario as G;

// Spec 028 (T008; contracts §2 y §4; FR-004 a FR-006, FR-014; US2;
// Clarifications 2, 8, 9, 16 y 17): se trata desde que el descargue está
// cerrado, sin esperar la distribución; el saldo de un agrupado baja contra
// el tope del grupo (lo pesado, o lo acordado); Por residuo el control es por
// grupo; un agrupado es un solo residuo para la mezcla; varios cierres por
// lote; Por residuo, el cierre exige la distribución; la distribución se
// anula con tratamientos si no hay certificados.

function s28Pending($test, $actor, array $query = [])
{
    return $test->actingAs($actor)->getJson('/api/admin/treatment-executions/pending'.($query === [] ? '' : '?'.http_build_query($query)));
}

function s28Create($test, $actor, array $lotUuids, array $overrides = [])
{
    return $test->actingAs($actor)->postJson('/api/admin/treatment-executions', [
        'branch_id' => $test->g->c->plant->id,
        'treatment_id' => $test->g->c->treatmentA->id,
        'lot_uuids' => $lotUuids,
        'started_on' => G::daysAgo(2),
        ...$overrides,
    ]);
}

function s28SetQuantity($test, string $uuid, string $lotUuid, string $kg)
{
    return $test->actingAs($test->g->c->gestorOperations)->putJson("/api/admin/treatment-executions/{$uuid}", [
        'expected_version' => WasteTreatmentExecution::query()->where('uuid', $uuid)->value('version'),
        'inputs' => [['lot_uuid' => $lotUuid, 'quantity_kg' => $kg]],
    ]);
}

function s28Finalize($test, string $uuid, ?string $finishedOn = null)
{
    return $test->actingAs($test->g->c->gestorOperations)->postJson("/api/admin/treatment-executions/{$uuid}/finalize", [
        'expected_version' => WasteTreatmentExecution::query()->where('uuid', $uuid)->value('version'),
        'finished_on' => $finishedOn ?? G::daysAgo(1),
    ]);
}

function s28Close($test, string $lotUuid, ?string $kg = null, string $justification = 'Merma por humedad.')
{
    return $test->actingAs($test->g->c->gestorOperations)->postJson('/api/admin/treatment-executions/balance-closures', array_filter([
        'lot_uuid' => $lotUuid, 'quantity_kg' => $kg, 'justification' => $justification,
    ], fn ($value) => $value !== null));
}

describe('agrupado', function () {
    beforeEach(function () {
        $this->g = G::make($this);
    });

    test('spec 028 FR-004 FR-002 US1-2 US2-1: sin distribución, el agrupado es una sola fila pendiente con el total del grupo', function () {
        $rows = collect(s28Pending($this, $this->g->c->gestorOperations)->assertOk()->json('data'));
        $row = $rows->firstWhere('lot_uuid', $this->g->lot->uuid);

        expect($rows->where('kind', 'GROUPED')->count())->toBe(1)
            ->and($row['name'])->toBe($this->g->handling->grouped_name)
            ->and($row['generator'])->toBeNull()
            ->and($row['service_request'])->toBeNull()
            ->and($row['waste'])->toBeNull()
            ->and($row['generators_count'])->toBe(3)
            ->and($row['wastes_count'])->toBe(3)
            ->and($row['distribution'])->toBe('PENDING')
            ->and($row['cap_kg'])->toBe('1500.000')
            ->and($row['treated_kg'])->toBe('0.000')
            ->and($row['balance_kg'])->toBe('1500.000')
            ->and($row['available_kg'])->toBe('1500.000')
            ->and($row['treatment']['id'])->toBe($this->g->c->treatmentA->id)
            ->and($row['weighed_at'])->not->toBeNull();
    });

    test('spec 028 FR-004 FR-005 US2-1 US2-3: trata 100 kg sin distribución, baja el saldo; más que el saldo se rechaza', function () {
        $uuid = s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid])->assertCreated()
            ->assertJsonPath('data.inputs.0.lot_uuid', $this->g->lot->uuid)
            ->assertJsonPath('data.inputs.0.kind', 'GROUPED')
            ->assertJsonPath('data.inputs.0.quantity_kg', '1500.000')
            ->json('data.uuid');

        s28SetQuantity($this, $uuid, $this->g->lot->uuid, '100')->assertOk();
        s28Finalize($this, $uuid)->assertOk()->assertJsonPath('data.status.code', 'FINALIZED');

        $row = collect(s28Pending($this, $this->g->c->gestorOperations)->json('data'))->firstWhere('lot_uuid', $this->g->lot->uuid);

        expect($row['treated_kg'])->toBe('100.000')
            ->and($row['balance_kg'])->toBe('1400.000');

        // Saldo 200: tratar 300 se rechaza con el saldo.
        $this->g->treat('1200.000', G::daysAgo(2), G::daysAgo(1));
        $second = s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid])->assertCreated()->json('data.uuid');

        s28SetQuantity($this, $second, $this->g->lot->uuid, '300')->assertUnprocessable()
            ->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE')
            ->assertJsonPath('lot_uuid', $this->g->lot->uuid)
            ->assertJsonPath('available_kg', '200.000');
    });

    test('spec 028 FR-005 Clarification 8: al acordar la conciliación, el tope pasa a lo acordado', function () {
        $this->g->treat('500.000', G::daysAgo(2), G::daysAgo(1));
        $this->g->conciliate('1545.000');

        $row = collect(s28Pending($this, $this->g->c->gestorOperations)->json('data'))->firstWhere('lot_uuid', $this->g->lot->uuid);

        expect($row['cap_kg'])->toBe('1545.000')
            ->and($row['balance_kg'])->toBe('1045.000');
    });

    test('spec 028 SC-002 R3: dos tratamientos del mismo grupo no superan el tope (servicio y trigger)', function () {
        $first = s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid])->assertCreated()->json('data.uuid');

        // Todo el tope está en curso en el primero: el agrupado ya no se puede asignar.
        s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid])->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');

        s28SetQuantity($this, $first, $this->g->lot->uuid, '1000')->assertOk();
        $second = s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid])->assertCreated()
            ->assertJsonPath('data.inputs.0.quantity_kg', '500.000')->json('data.uuid');

        s28SetQuantity($this, $second, $this->g->lot->uuid, '500.001')->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE');

        // Defensa en profundidad: finalizar por fuera del servicio por encima del tope.
        s28Finalize($this, $first)->assertOk();
        DB::table('waste_treatment_execution_inputs')->where('waste_treatment_execution_id', WasteTreatmentExecution::query()->where('uuid', $second)->value('id'))
            ->update(['quantity_kg' => '600.000']);

        expect(fn () => DB::transaction(fn () => DB::table('waste_treatment_executions')->where('uuid', $second)->update([
            'treatment_execution_status_id' => DB::table('treatment_execution_statuses')->where('code', 'FINALIZED')->value('id'),
            'finished_on' => G::daysAgo(1), 'finalized_at' => now(), 'finalized_by' => $this->g->c->gestorOperations->id,
        ])))->toThrow(QueryException::class, 'tope del grupo');
    });

    test('spec 028 R3: tratar y finalizar bloquean el manejo del grupo (orden distribución → manejo → tratamiento)', function () {
        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            $statements[] = strtolower($query->sql);
        });

        $uuid = s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid])->assertCreated()->json('data.uuid');
        s28Finalize($this, $uuid)->assertOk();

        $handlingLocks = array_keys(array_filter($statements, fn (string $sql) => str_contains($sql, 'from "reception_group_handlings"') && str_contains($sql, 'for update')));
        $executionLocks = array_keys(array_filter($statements, fn (string $sql) => str_contains($sql, 'from "waste_treatment_executions"') && str_contains($sql, 'for update')));

        // El de finalizar: el manejo antes que el tratamiento.
        expect($handlingLocks)->toHaveCount(2)
            ->and($executionLocks)->not->toBeEmpty()
            ->and(min($executionLocks))->toBeGreaterThan(max($handlingLocks));
    });

    test('spec 028 FR-006: un agrupado cuenta como un solo residuo para la mezcla', function () {
        $other = $this->g->t->lots['w1Partial'];

        s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid, $other->uuid])
            ->assertUnprocessable()->assertJsonPath('code', 'MIXING_NOT_ALLOWED');

        $this->g->c->branchTreatments['A']->forceFill(['allows_mixed_waste' => true])->save();

        s28Create($this, $this->g->c->gestorOperations, [$this->g->lot->uuid, $other->uuid])->assertCreated();
    });

    test('spec 028 Clarification 16 US5-1: varios cierres de saldo del agrupado, cada uno con su cantidad', function () {
        s28Close($this, $this->g->lot->uuid)->assertUnprocessable()->assertJsonPath('code', 'NO_TREATMENT_YET');

        $this->g->treat('1450.000', G::daysAgo(2), G::daysAgo(1));

        s28Close($this, $this->g->lot->uuid, '30')->assertOk()
            ->assertJsonPath('data.lot_uuid', $this->g->lot->uuid)
            ->assertJsonPath('data.closed_kg', '30.000')
            ->assertJsonPath('data.balance_kg', '20.000');
        s28Close($this, $this->g->lot->uuid, '20.001')->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE');
        s28Close($this, $this->g->lot->uuid)->assertOk()->assertJsonPath('data.closed_kg', '50.000')->assertJsonPath('data.balance_kg', '0.000');
        s28Close($this, $this->g->lot->uuid)->assertUnprocessable()->assertJsonPath('code', 'NO_BALANCE');

        expect(DB::table('waste_treatment_balance_closures')->where('received_lot_id', $this->g->lot->id)->count())->toBe(2)
            ->and(collect(s28Pending($this, $this->g->c->gestorOperations)->json('data'))->firstWhere('lot_uuid', $this->g->lot->uuid))->toBeNull();
    });

    test('spec 028 FR-004: un lote ajeno o inexistente → 404 al cerrar y LINE_NOT_PENDING al tratar', function () {
        $this->actingAs($this->g->c->gestor2Admin)->postJson('/api/admin/treatment-executions/balance-closures', [
            'lot_uuid' => $this->g->lot->uuid, 'justification' => 'x',
        ])->assertNotFound();
        s28Close($this, (string) Str::uuid())->assertNotFound();
        s28Close($this, 'no-es-uuid')->assertNotFound();
        s28Create($this, $this->g->c->gestorOperations, [(string) Str::uuid()])->assertUnprocessable()->assertJsonPath('code', 'LINE_NOT_PENDING');
    });

    test('spec 028 FR-014: la distribución se anula aunque haya tratamientos, si no hay certificados emitidos', function () {
        $this->g->treat('500.000', G::daysAgo(2), G::daysAgo(1));
        $distribution = $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);

        $annulled = WeightDistributionService::annul($distribution, $this->g->c->subgestorAdmin, $distribution->version, 'Se pesó mal un residuo.');

        expect($annulled->status->code)->toBe(WeightDistributionStatus::ANNULLED)
            ->and(collect(s28Pending($this, $this->g->c->gestorOperations)->json('data'))->firstWhere('lot_uuid', $this->g->lot->uuid)['treated_kg'])->toBe('500.000');
    });
});

describe('por residuo', function () {
    beforeEach(function () {
        $this->g = G::make($this, mode: ReceptionGroupHandling::MODE_PER_WASTE);
        $this->lots = $this->g->handling->lots()->orderBy('id')->get()->values();
    });

    test('spec 028 FR-004 FR-005 US2-2: sin distribución se trata lo que se digite; el grupo no supera su tope', function () {
        $rows = collect(s28Pending($this, $this->g->c->gestorOperations)->json('data'))->keyBy('lot_uuid');

        expect($rows[$this->lots[0]->uuid]['kind'])->toBe('PER_WASTE')
            ->and($rows[$this->lots[0]->uuid]['distribution'])->toBe('PENDING')
            ->and($rows[$this->lots[0]->uuid]['generator']['id'])->toBe($this->g->c->generator->id)
            ->and($rows[$this->lots[0]->uuid]['balance_kg'])->toBe('1500.000');

        $uuid = s28Create($this, $this->g->c->gestorOperations, [$this->lots[0]->uuid])->assertCreated()->json('data.uuid');
        s28SetQuantity($this, $uuid, $this->lots[0]->uuid, '1400')->assertOk();
        s28Finalize($this, $uuid)->assertOk();

        $other = s28Create($this, $this->g->c->gestorOperations, [$this->lots[1]->uuid])->assertCreated()
            ->assertJsonPath('data.inputs.0.quantity_kg', '100.000')->json('data.uuid');
        s28SetQuantity($this, $other, $this->lots[1]->uuid, '100.001')->assertUnprocessable()->assertJsonPath('code', 'QUANTITY_EXCEEDS_BALANCE');
    });

    test('spec 028 Clarification 9 FR-012a: con la distribución, lo tratado de más queda como diferencia', function () {
        $this->g->treat('750.000', G::daysAgo(2), G::daysAgo(1), lot: $this->lots[0]);
        $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);

        $row = collect(s28Pending($this, $this->g->c->gestorOperations)->json('data'))->firstWhere('lot_uuid', $this->lots[1]->uuid);
        $a = $this->actingAs($this->g->c->gestorOperations)->getJson('/api/admin/treatment-executions/pending')->json('data');

        expect($row['distribution'])->toBe('CONFIRMED')
            ->and($row['distributed_kg'])->toBe('300.000')
            ->and($row['balance_kg'])->toBe('300.000')
            ->and(collect($a)->firstWhere('lot_uuid', $this->lots[0]->uuid))->toBeNull();

        $balance = TreatmentBalance::forLots([$this->lots[0]->id])[$this->lots[0]->id];

        expect($balance['difference_kg'])->toBe('50.000')
            ->and($balance['balance_kg'])->toBe('-50.000');
    });

    test('spec 028 Clarification 17: Por residuo, cerrar saldo exige la distribución confirmada', function () {
        $this->g->treat('600.000', G::daysAgo(2), G::daysAgo(1), lot: $this->lots[0]);

        s28Close($this, $this->lots[0]->uuid)->assertUnprocessable()->assertJsonPath('code', 'DISTRIBUTION_REQUIRED');

        $this->g->distribute(['A' => '700.000', 'B' => '300.000', 'C' => '500.000']);

        s28Close($this, $this->lots[0]->uuid)->assertOk()->assertJsonPath('data.closed_kg', '100.000')->assertJsonPath('data.balance_kg', '0.000');
    });
});
