<?php

use App\Models\BranchLocation;
use App\Models\StorageFloor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T002; data-model; research R1, R4 y R6; FR-002, FR-005, FR-008,
// FR-013, FR-014, FR-020): `storage_placements` (saldo por residuo recibido y
// espacio) y `storage_movements` (libro de solo inserción), con sus CHECK y
// triggers; nivel de aviso de cada espacio; el almacenamiento bloquea el
// cambio de modo del grupo (028).

function s27Fails(callable $statement, string $message): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class, $message);
}

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->placement = fn (array $overrides = []) => array_replace([
        'uuid' => (string) Str::uuid(), 'received_lot_id' => $this->s->lot->id, 'branch_location_id' => $this->s->spaceA->id,
        'storage_area_id' => $this->s->spaceA->storage_area_id, 'organization_id' => $this->s->c->gestor->id,
        'quantity_kg' => '100.000', 'quantity_l' => null, 'first_placed_at' => now(), 'last_moved_at' => now(),
        'first_placed_by' => $this->s->c->gestorOperations->id, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides);
    $this->movement = fn (array $overrides = []) => array_replace([
        'uuid' => (string) Str::uuid(), 'organization_id' => $this->s->c->gestor->id, 'received_lot_id' => $this->s->lot->id,
        'type' => 'PLACE', 'from_location_id' => null, 'to_location_id' => $this->s->spaceA->id, 'quantity_kg' => '100.000',
        'balances' => json_encode([]), 'user_id' => $this->s->c->gestorOperations->id, 'created_at' => now(),
    ], $overrides);
});

test('spec 027 FR-008 FR-019: existen las tablas y la columna del nivel avisado', function () {
    expect(Schema::hasColumns('storage_placements', ['id', 'uuid', 'received_lot_id', 'branch_location_id', 'storage_area_id', 'organization_id', 'quantity_kg', 'quantity_l', 'first_placed_at', 'last_moved_at', 'first_placed_by']))->toBeTrue()
        ->and(Schema::hasColumns('storage_movements', ['id', 'uuid', 'organization_id', 'received_lot_id', 'type', 'from_location_id', 'to_location_id', 'quantity_kg', 'quantity_l_out', 'quantity_l_in', 'waste_treatment_execution_id', 'destination', 'reference', 'reason', 'balances', 'user_id', 'created_at']))->toBeTrue()
        ->and(Schema::hasColumn('branch_locations', 'storage_alert_level'))->toBeTrue();
});

test('spec 027 FR-002 FR-008: la estancia es de un espacio STORAGE de la sede del lote, con litros solo en espacios en litros', function () {
    $id = DB::table('storage_placements')->insertGetId(($this->placement)());

    s27Fails(fn () => DB::table('storage_placements')->insert(($this->placement)()), 'storage_placements_lot_location_unique');
    s27Fails(fn () => DB::table('storage_placements')->where('id', $id)->update(['quantity_kg' => '-1']), 'storage_placements_quantity_kg_check');
    // Espacio en kg: sin litros. Espacio en litros: con litros.
    s27Fails(fn () => DB::table('storage_placements')->insert(($this->placement)(['branch_location_id' => $this->s->spaceB->id, 'storage_area_id' => $this->s->spaceB->storage_area_id, 'quantity_l' => '1.000'])), 'litros');
    s27Fails(fn () => DB::table('storage_placements')->insert(($this->placement)(['branch_location_id' => $this->s->spaceL->id, 'storage_area_id' => $this->s->spaceL->storage_area_id])), 'litros');

    // Espacio de otra sede o un muelle.
    $otherFloor = StorageFloor::factory()->create(['branch_id' => $this->s->c->plant2->id]);
    $foreign = StorageInventoryScenario::space($otherFloor, 'Otra', 'X', '100', BranchLocation::UNIT_KG);
    $dock = BranchLocation::factory()->create(['branch_id' => $this->s->c->plant->id]);
    s27Fails(fn () => DB::table('storage_placements')->insert(($this->placement)(['branch_location_id' => $foreign->id, 'storage_area_id' => $foreign->storage_area_id])), 'sede');
    s27Fails(fn () => DB::table('storage_placements')->insert(($this->placement)(['branch_location_id' => $dock->id, 'storage_area_id' => $this->s->spaceA->storage_area_id])), 'sede');

    // La identidad no cambia y no se borra ni se trunca.
    s27Fails(fn () => DB::table('storage_placements')->where('id', $id)->update(['branch_location_id' => $this->s->spaceB->id]), 'no cambia');
    s27Fails(fn () => DB::table('storage_placements')->where('id', $id)->delete(), 'no se borra');
});

test('spec 027 FR-014: las estancias no se truncan', function () {
    s27Fails(fn () => DB::statement('TRUNCATE storage_placements CASCADE'), 'no se trunca');
});

test('spec 027 FR-005 SC-003: la base no confirma un espacio por encima de su capacidad', function () {
    s27Fails(function () {
        DB::table('storage_placements')->insert(($this->placement)(['quantity_kg' => '1000.001']));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    }, 'capacidad');

    DB::transaction(function () {
        DB::table('storage_placements')->insert(($this->placement)(['quantity_kg' => '1000.000']));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    });
});

test('spec 027 FR-014: el libro es de solo inserción, con los campos obligatorios de cada tipo', function () {
    $id = DB::table('storage_movements')->insertGetId(($this->movement)());

    s27Fails(fn () => DB::table('storage_movements')->where('id', $id)->update(['quantity_kg' => '1']), 'solo inserción');
    s27Fails(fn () => DB::table('storage_movements')->where('id', $id)->delete(), 'solo inserción');
    s27Fails(fn () => DB::statement('TRUNCATE storage_movements'), 'solo inserción');

    s27Fails(fn () => DB::table('storage_movements')->insert(($this->movement)(['quantity_kg' => '0'])), 'storage_movements_quantity_check');
    s27Fails(fn () => DB::table('storage_movements')->insert(($this->movement)(['type' => 'OTHER'])), 'storage_movements_type_check');
    s27Fails(fn () => DB::table('storage_movements')->insert(($this->movement)(['type' => 'TRANSFER', 'from_location_id' => $this->s->spaceA->id])), 'storage_movements_shape_check');
    s27Fails(fn () => DB::table('storage_movements')->insert(($this->movement)(['type' => 'DELIVERY', 'from_location_id' => $this->s->spaceA->id, 'to_location_id' => null])), 'storage_movements_shape_check');
    s27Fails(fn () => DB::table('storage_movements')->insert(($this->movement)(['type' => 'SHRINKAGE', 'from_location_id' => $this->s->spaceA->id, 'to_location_id' => null, 'reason' => '  '])), 'storage_movements_shape_check');
    s27Fails(fn () => DB::table('storage_movements')->insert(($this->movement)(['type' => 'TREATMENT', 'from_location_id' => $this->s->spaceA->id, 'to_location_id' => null])), 'storage_movements_shape_check');

    DB::table('storage_movements')->insert(($this->movement)(['type' => 'SHRINKAGE', 'from_location_id' => $this->s->spaceA->id, 'to_location_id' => null, 'reason' => 'Humedad.']));
    DB::table('storage_movements')->insert(($this->movement)(['type' => 'DELIVERY', 'from_location_id' => $this->s->spaceA->id, 'to_location_id' => null, 'destination' => 'Gestor X', 'reference' => 'REM-1']));
});

test('spec 027 R6: el nivel avisado es de un espacio STORAGE y GREEN, YELLOW o RED', function () {
    s27Fails(fn () => DB::table('branch_locations')->where('id', $this->s->spaceA->id)->update(['storage_alert_level' => 'BLUE']), 'branch_locations_storage_alert_level_check');

    DB::table('branch_locations')->where('id', $this->s->spaceA->id)->update(['storage_alert_level' => 'YELLOW']);
    expect(DB::table('branch_locations')->where('id', $this->s->spaceA->id)->value('storage_alert_level'))->toBe('YELLOW');
});

test('spec 027 FR-020 Clarification 17: con algo almacenado, el grupo no cambia de modo', function () {
    DB::table('storage_placements')->insert(($this->placement)());
    DB::table('storage_movements')->insert(($this->movement)());

    s27Fails(fn () => DB::table('reception_group_handlings')->where('id', $this->s->g->handling->id)->update(['mode' => 'PER_WASTE', 'grouped_name' => null]), 'movimiento');
});

test('spec 027 R4: el rollback de la 026 (000003) se niega con residuos en storage_placements', function () {
    DB::table('storage_placements')->insert(($this->placement)());

    expect(fn () => (require database_path('migrations/2026_11_30_000003_add_storage_space_columns_to_branch_locations_table.php'))->down())
        ->toThrow(RuntimeException::class, 'residuos almacenados');
});

test('spec 027 FR-020 contracts §4: el manejo responde HANDLING_LOCKED explicando el almacenamiento', function () {
    DB::table('storage_placements')->insert(($this->placement)());
    DB::table('storage_movements')->insert(($this->movement)());

    $this->actingAs($this->s->c->gestorOperations)->putJson("/api/admin/reception-group-handlings/{$this->s->g->handling->id}", [
        'expected_version' => 1, 'mode' => 'PER_WASTE',
    ])->assertUnprocessable()->assertJsonPath('code', 'HANDLING_LOCKED')->assertJsonPath('message', 'El grupo tiene residuos en el almacenamiento; ya no se puede cambiar entre Agrupado y Por residuo.');
});
