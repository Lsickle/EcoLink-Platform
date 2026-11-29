<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\ReceptionGroupHandling;
use App\Models\SecurityLog;
use App\Models\StorageFloor;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Services\Storage\StorageInventoryService;
use Illuminate\Support\Facades\DB;
use Tests\Support\StorageInventoryScenario;

// Spec 027 (T007; contracts §2; US2; FR-002 a FR-005, FR-008, FR-015,
// FR-022, FR-023): ubicar un residuo recibido desde Por ubicar.

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
});

test('spec 027 FR-002 FR-008 FR-023 US2-1: ubica kg, suma a la misma estancia, baja Por ubicar y queda en el libro y la auditoría', function () {
    $response = $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceA, '300')->assertCreated();

    expect($response->json('data'))->toMatchArray(['quantity_kg' => '300.000', 'quantity_l' => null, 'unplaced_kg' => '1200.000'])
        ->and($response->json('data.space'))->toMatchArray(['id' => $this->s->spaceA->id, 'name' => 'A1'])
        ->and($response->json('data.lot.lot_uuid'))->toBe($this->s->lot->uuid);

    $this->s->place($this, $this->s->c->gestorAdmin, $this->s->lot, $this->s->spaceA, '100.5')->assertCreated()->assertJsonPath('data.quantity_kg', '400.500');

    $placement = StoragePlacement::query()->sole();
    $movements = StorageMovement::query()->orderBy('id')->get();

    expect($placement->first_placed_by)->toBe($this->ops->id)
        ->and($movements->pluck('type')->all())->toBe(['PLACE', 'PLACE'])
        ->and($movements[1]->balances)->toEqual(['to' => ['space_id' => $this->s->spaceA->id, 'unit' => 'KG', 'before' => '300.000', 'after' => '400.500']])
        ->and($movements[1]->user_id)->toBe($this->s->c->gestorAdmin->id)
        ->and(SecurityLog::query()->where('event_type', 'STORAGE_PLACED')->count())->toBe(2);
});

test('spec 027 FR-002 US2-2: en un espacio en litros exige también los litros y la ocupación sube en litros', function () {
    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceL, '200')
        ->assertUnprocessable()->assertJsonPath('code', 'LITERS_REQUIRED');

    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceL, '200', '250')->assertCreated()->assertJsonPath('data.quantity_l', '250.000');

    $space = collect($this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory")->json('data.spaces'))->firstWhere('id', $this->s->spaceL->id);
    expect($space)->toMatchArray(['used' => '250.000', 'percent' => '50.00']);
});

test('spec 027 FR-005 US2-3: sin cupo se rechaza indicando el cupo disponible', function () {
    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceA, '900')->assertCreated();

    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceA, '200')
        ->assertUnprocessable()->assertJsonPath('code', 'CAPACITY_EXCEEDED')->assertJsonPath('free', '100.000');
    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceL, '200', '501')
        ->assertUnprocessable()->assertJsonPath('code', 'CAPACITY_EXCEEDED')->assertJsonPath('free', '500.000');
});

test('spec 027 FR-003 US2-4 US2-5: no se ubica más de lo que el grupo tiene por ubicar; puede quedar repartido', function () {
    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceA, '1000')->assertCreated();
    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceB, '400')->assertCreated()->assertJsonPath('data.unplaced_kg', '100.000');

    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceL, '200', '200')
        ->assertUnprocessable()->assertJsonPath('code', 'UNPLACED_EXCEEDED')->assertJsonPath('unplaced_kg', '100.000');
    expect(StoragePlacement::query()->where('quantity_kg', '>', 0)->count())->toBe(2);
});

test('spec 027 FR-001: el espacio debe ser de la sede que recibió el residuo; un muelle no es un espacio', function () {
    $floor = StorageFloor::factory()->create(['branch_id' => Branch::factory()->create(['organization_id' => $this->s->c->gestor->id])->id]);
    $other = StorageInventoryScenario::space($floor, 'Otra', 'O1', '1000.000', BranchLocation::UNIT_KG);
    $dock = BranchLocation::factory()->create(['branch_id' => $this->s->c->plant->id]);

    $this->s->place($this, $this->ops, $this->s->lot, $other, '10')->assertUnprocessable()->assertJsonPath('code', 'WRONG_BRANCH');
    $this->s->place($this, $this->ops, $this->s->lot, $dock, '10')->assertNotFound();
});

test('spec 027 FR-002 contracts §2: validación de cantidades (> 0, hasta 3 decimales)', function () {
    foreach (['0', '-1', '1.2345', 'abc'] as $kg) {
        $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceA, $kg)->assertUnprocessable()->assertJsonValidationErrors(['quantity_kg']);
    }

    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceL, '10', '0')->assertUnprocessable()->assertJsonValidationErrors(['quantity_l']);
});

test('spec 027 FR-022: solo Operaciones y Administrador de la dueña; Técnico y staff 403; otra organización 404', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->c->platform->id);

    $this->s->place($this, $this->s->c->gestorTechnician, $this->s->lot, $this->s->spaceA, '10')->assertForbidden();
    $this->s->place($this, $this->s->c->gestorLogistics, $this->s->lot, $this->s->spaceA, '10')->assertForbidden();
    $this->s->place($this, $staff, $this->s->lot, $this->s->spaceA, '10')->assertForbidden();
    $this->s->place($this, $this->s->c->gestor2Admin, $this->s->lot, $this->s->spaceA, '10')->assertNotFound()->assertJsonPath('message', 'El recurso no existe.');
    $this->s->place($this, $this->s->c->generatorAdmin, $this->s->lot, $this->s->spaceA, '10')->assertNotFound();
    // Un residuo de otro gestor, en un espacio propio: 404.
    $this->s->place($this, $this->ops, $this->s->perWaste['gestor2'], $this->s->spaceA, '10')->assertNotFound();

    expect(StorageMovement::query()->count())->toBe(0);
});

test('spec 027 FR-015 R3 US2-6: ubicar toma el manejo del grupo y luego el área, en ese orden', function () {
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $locks[] = preg_match('/from "([a-z_]+)"/', $query->sql, $m) ? $m[1] : $query->sql;
        }
    });

    StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '10.000', null);

    $handling = array_search('reception_group_handlings', $locks, true);
    $area = array_search('storage_areas', $locks, true);
    expect($handling)->not->toBeFalse()
        ->and($area)->not->toBeFalse()
        ->and($handling)->toBeLessThan($area);
});

test('spec 027 Clarification 26: en Por residuo no se ubica más que la cantidad del propio residuo', function () {
    $s = StorageInventoryScenario::make($this, ReceptionGroupHandling::MODE_PER_WASTE);
    $ops = $s->c->gestorOperations;
    [$a, $b] = $s->g->handling->lots()->orderBy('id')->get()->all();
    $own = bcadd((string) $a->unloaded_kg, '0', 3);

    $s->place($this, $ops, $a, $s->spaceA, bcadd($own, '0.001', 3))
        ->assertUnprocessable()->assertJsonPath('code', 'UNPLACED_EXCEEDED')->assertJsonPath('unplaced_kg', $own);
    $s->place($this, $ops, $a, $s->spaceA, $own)->assertCreated()->assertJsonPath('data.unplaced_kg', '0.000');
    // El otro residuo del grupo conserva lo suyo.
    $s->place($this, $ops, $b, $s->spaceB, '10')->assertCreated();

    $rows = collect($this->actingAs($ops)->getJson("/api/admin/branches/{$s->c->plant->id}/storage-inventory/unplaced")->assertOk()->json('data'));
    expect($rows->pluck('lot.lot_uuid'))->not->toContain($a->uuid)
        ->and($rows->firstWhere('lot.lot_uuid', $b->uuid)['unplaced_kg'])->toBe(bcsub((string) $b->unloaded_kg, '10', 3));
});
