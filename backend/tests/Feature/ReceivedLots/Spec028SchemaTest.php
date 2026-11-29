<?php

use App\Models\ReceivedLot;
use App\Models\ReceptionGroupHandling;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CertificateScenario;
use Tests\Support\TreatmentScenario;

// Spec 028 (T002; data-model "Tablas nuevas" y "Columnas nuevas"; research R1,
// R4 y R5): `reception_group_handlings`, `received_lots`,
// `certificate_lot_commitments`, `waste_quantity_events` y el resumen de
// cantidades de `waste_service_request_items`, con sus CHECK, UNIQUE parciales
// y triggers de solo inserción.

function s28Fails(callable $statement, ?string $message = null): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

beforeEach(function () {
    $this->s = CertificateScenario::make($this);
    // El grupo del tratamiento A de la recepción parcial del caso `direct`.
    $this->group = $this->s->direct['partial']->groups()->where('treatment_id', $this->s->treatmentA->id)->firstOrFail();
    $this->handling = ReceptionGroupHandling::query()->where('unload_reception_group_id', $this->group->id)->firstOrFail();
});

test('spec 028 FR-001 FR-019 FR-023: existen las tablas y columnas nuevas', function () {
    expect(Schema::hasColumns('reception_group_handlings', ['id', 'unload_reception_group_id', 'gestor_organization_id', 'mode', 'grouped_name', 'suggested_mode', 'chosen_by', 'chosen_at', 'version']))->toBeTrue()
        ->and(Schema::hasColumns('received_lots', ['id', 'uuid', 'reception_group_handling_id', 'unload_reception_group_id', 'unload_reception_group_item_id', 'kind', 'gestor_organization_id', 'receiving_branch_id', 'treatment_id', 'unloaded_kg', 'conciliated_kg', 'treated_kg', 'certified_kg', 'delivered_kg']))->toBeTrue()
        ->and(Schema::hasColumns('certificate_lot_commitments', ['id', 'certificate_id', 'certificate_item_id', 'waste_service_request_item_id', 'received_lot_id', 'waste_treatment_execution_id', 'waste_treatment_balance_closure_id', 'quantity_kg', 'released_at', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumns('waste_quantity_events', ['id', 'subject_type', 'subject_id', 'stage', 'old_kg', 'new_kg', 'source', 'source_ref', 'reason', 'user_id', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumns('waste_service_request_items', ['initial_kg', 'loaded_kg', 'unloaded_kg', 'conciliated_kg', 'distributed_kg', 'treated_kg', 'certified_kg']))->toBeTrue()
        ->and(Schema::hasColumn('waste_treatment_execution_inputs', 'received_lot_id'))->toBeTrue()
        ->and(Schema::hasColumn('waste_treatment_execution_inputs', 'weight_distribution_line_id'))->toBeFalse()
        ->and(Schema::hasColumn('waste_treatment_balance_closures', 'received_lot_id'))->toBeTrue()
        ->and(Schema::hasColumn('waste_treatment_balance_closures', 'weight_distribution_line_id'))->toBeFalse();
});

test('spec 028 FR-001 FR-002: modo en su lista, nombre obligatorio en Agrupado y un manejo por grupo', function () {
    s28Fails(fn () => DB::table('reception_group_handlings')->where('id', $this->handling->id)->update(['mode' => 'OTHER']), 'reception_group_handlings_mode_check');
    s28Fails(fn () => DB::table('reception_group_handlings')->where('id', $this->handling->id)->update(['mode' => 'GROUPED', 'grouped_name' => '  ']), 'reception_group_handlings_grouped_name_check');
    s28Fails(fn () => DB::table('reception_group_handlings')->insert([
        'unload_reception_group_id' => $this->group->id, 'gestor_organization_id' => $this->s->gestor->id,
        'mode' => 'PER_WASTE', 'suggested_mode' => 'PER_WASTE', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
    ]), 'unique');
});

test('spec 028 R1: el manejo es del gestor del grupo y su grupo no cambia', function () {
    s28Fails(fn () => DB::table('reception_group_handlings')->where('id', $this->handling->id)->update(['gestor_organization_id' => $this->s->gestor2->id]), 'reception_group_handlings');
});

test('spec 028 R1: lote Agrupado sin ítem y Por residuo con ítem, uno por grupo o ítem', function () {
    $lot = ReceivedLot::query()->where('reception_group_handling_id', $this->handling->id)->firstOrFail();

    expect($lot->kind)->toBe(ReceivedLot::KIND_PER_WASTE)
        ->and($lot->unload_reception_group_item_id)->not->toBeNull()
        ->and($lot->gestor_organization_id)->toBe($this->s->gestor->id)
        ->and($lot->receiving_branch_id)->toBe($this->s->plant->id)
        ->and($lot->treatment_id)->toBe($this->s->treatmentA->id);

    $row = fn (array $overrides) => array_replace([
        'uuid' => (string) Str::uuid(),
        'reception_group_handling_id' => $this->handling->id,
        'unload_reception_group_id' => $this->group->id,
        'unload_reception_group_item_id' => $lot->unload_reception_group_item_id,
        'kind' => 'PER_WASTE',
        'gestor_organization_id' => $this->s->gestor->id,
        'receiving_branch_id' => $this->s->plant->id,
        'treatment_id' => $this->s->treatmentA->id,
        'created_at' => now(), 'updated_at' => now(),
    ], $overrides);

    s28Fails(fn () => DB::table('received_lots')->insert($row([])), 'received_lots_per_waste_item_unique');
    // El trigger (antes que el CHECK) rechaza el tipo distinto del modo del manejo.
    s28Fails(fn () => DB::table('received_lots')->insert($row(['kind' => 'GROUPED'])), 'received_lots');
    s28Fails(fn () => DB::table('received_lots')->insert($row(['kind' => 'PER_WASTE', 'unload_reception_group_item_id' => null])), 'received_lots_kind_item_check');
    s28Fails(fn () => DB::table('received_lots')->where('id', $lot->id)->update(['treatment_id' => $this->s->treatmentB->id]), 'received_lots');
    s28Fails(fn () => DB::table('received_lots')->where('id', $lot->id)->update(['treated_kg' => '-1']), 'received_lots_treated_kg_check');
});

test('spec 028 FR-023: el historial de cantidades es de solo inserción y lo manual exige motivo', function () {
    $item = $this->s->direct['items'][1];
    $event = fn (array $overrides) => array_replace([
        'subject_type' => 'REQUEST_ITEM', 'subject_id' => $item->id, 'stage' => 'LOADED',
        'old_kg' => null, 'new_kg' => '10.000', 'source' => 'COLLECTION', 'created_at' => now(),
    ], $overrides);

    $id = DB::table('waste_quantity_events')->insertGetId($event([]));

    s28Fails(fn () => DB::table('waste_quantity_events')->where('id', $id)->update(['new_kg' => '11.000']), 'waste_quantity_events');
    s28Fails(fn () => DB::table('waste_quantity_events')->where('id', $id)->delete(), 'waste_quantity_events');
    s28Fails(fn () => DB::table('waste_quantity_events')->insert($event(['source' => 'MANUAL'])), 'waste_quantity_events_reason_check');
    s28Fails(fn () => DB::table('waste_quantity_events')->insert($event(['stage' => 'OTHER'])), 'waste_quantity_events_stage_check');
    s28Fails(fn () => DB::table('waste_quantity_events')->insert($event(['source' => 'OTHER'])), 'waste_quantity_events_source_check');
    s28Fails(fn () => DB::table('waste_quantity_events')->insert($event(['subject_type' => 'OTHER'])), 'waste_quantity_events_subject_type_check');

    DB::table('waste_quantity_events')->insert($event(['source' => 'MANUAL', 'reason' => 'Corrección del cargue.']));
});

test('spec 028 FR-019: las cantidades del residuo no son negativas', function () {
    s28Fails(fn () => DB::table('waste_service_request_items')->where('id', $this->s->direct['items'][1]->id)->update(['loaded_kg' => '-0.001']), 'waste_service_request_items_loaded_kg_check');
});

test('spec 028 FR-009 FR-011: compromiso con un solo origen, cantidad positiva y sin borrar', function () {
    $lot = ReceivedLot::query()->where('reception_group_handling_id', $this->handling->id)->firstOrFail();
    $certificate = $this->s->certificate($this->s->direct);
    $certificateItem = $certificate->items()->create([
        'waste_id' => $this->s->direct['wastes'][1]->id, 'quantity_kg' => '60.000', 'treatment_id' => $this->s->treatmentA->id,
        'treatment_name_snapshot' => 'A', 'disposal_method' => 'Incineración',
    ]);

    $row = [
        'certificate_id' => $certificate->id, 'certificate_item_id' => $certificateItem->id,
        'waste_service_request_item_id' => $this->s->direct['items'][1]->id, 'received_lot_id' => $lot->id,
        'waste_treatment_execution_id' => null, 'waste_treatment_balance_closure_id' => null,
        'quantity_kg' => '10.000', 'created_at' => now(),
    ];

    s28Fails(fn () => DB::table('certificate_lot_commitments')->insert($row), 'certificate_lot_commitments');
    s28Fails(fn () => DB::table('certificate_lot_commitments')->insert([...$row, 'quantity_kg' => '0']), 'certificate_lot_commitments');

    // Un compromiso sobre un tratamiento que no tiene kilos en el lote se rechaza (SC-002).
    $execution = TreatmentScenario::finalizedExecutionFor($this->s, $lot, '5.000');
    s28Fails(fn () => DB::table('certificate_lot_commitments')->insert([...$row, 'waste_treatment_execution_id' => $execution->id, 'quantity_kg' => '5.001']), 'supera lo tratado');

    $id = DB::table('certificate_lot_commitments')->insertGetId([...$row, 'waste_treatment_execution_id' => $execution->id, 'quantity_kg' => '5.000']);

    s28Fails(fn () => DB::table('certificate_lot_commitments')->where('id', $id)->delete(), 'no se borra');
    // Clarification 19: el origen heredado (LEGACY) solo lo crea la migración, nunca la emisión.
    s28Fails(fn () => DB::table('certificate_lot_commitments')->insert([...$row, 'is_legacy' => true]), 'heredado');
    s28Fails(fn () => DB::table('certificate_lot_commitments')->insert([...$row, 'is_legacy' => true, 'waste_treatment_execution_id' => $execution->id]), 'certificate_lot_commitments');
    s28Fails(fn () => DB::table('certificate_lot_commitments')->where('id', $id)->update(['released_at' => now()]), 'revocado');
});
