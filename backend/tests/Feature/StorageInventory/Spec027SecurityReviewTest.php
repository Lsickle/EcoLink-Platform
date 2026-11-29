<?php

use App\Models\Branch;
use App\Models\BranchLocation;
use App\Models\InboxNotification;
use App\Models\SecurityLog;
use App\Models\StorageArea;
use App\Models\StorageFloor;
use App\Models\StorageMovement;
use App\Models\StoragePlacement;
use App\Models\WasteTreatmentExecution;
use App\Policies\StorageInventoryPolicy;
use App\Services\Storage\StorageInventoryService;
use Database\Seeders\NotificationEventSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\GroupedLotScenario;
use Tests\Support\StorageInventoryScenario;
use Tests\Support\StorageLayoutScenario;
use Tests\Support\TreatmentScenario;

// Spec 027, revisión de seguridad (M1, B1 a B7).

beforeEach(function () {
    $this->s = StorageInventoryScenario::make($this);
    $this->ops = $this->s->c->gestorOperations;
    $this->bt = $this->s->c->branchTreatments['A'];
    $this->treatNew = fn (StoragePlacement $placement, string $kg, $actor = null) => $this->actingAs($actor ?? $this->ops)->postJson("/api/admin/storage-placements/{$placement->uuid}/treat", [
        'quantity_kg' => $kg, 'new' => ['treatment_id' => $this->bt->treatment_id, 'started_on' => GroupedLotScenario::daysAgo(1)],
    ]);
    $this->areaOf = function (BranchLocation $space): array {
        $floors = $this->actingAs($this->s->c->gestorAdmin)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-layout")->assertOk()->json('data.floors');

        return collect($floors)->flatMap(fn ($floor) => $floor['areas'])->firstWhere('id', $space->storage_area_id);
    };
});

test('spec 027 M1(a): la 026 no cambia la unidad de un espacio con residuo salido hacia un tratamiento sin finalizar', function () {
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '100.000', null);
    ($this->treatNew)($placement, '100')->assertOk();
    $area = ($this->areaOf)($this->s->spaceA);
    $this->admin = $this->s->c->gestorAdmin;

    $this->actingAs($this->admin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'spaces' => [['id' => $this->s->spaceA->id, 'key' => null, 'name' => 'A1', 'height_m' => $area['spaces'][0]['height_m'], 'max_capacity' => 1000, 'capacity_unit' => 'L', 'warn_pct' => 70, 'crit_pct' => 90]],
    ]))->assertUnprocessable()->assertJsonPath('code', 'SPACE_HAS_STOCK')->assertJsonPath('space_ids', [$this->s->spaceA->id]);
});

test('spec 027 M1(b): una estancia en 0 de un espacio que cambió de unidad se vuelve a usar sin error', function () {
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '100.000', null);
    StorageInventoryService::withdraw($this->ops, $placement, ['type' => 'SHRINKAGE', 'quantity_kg' => '100.000', 'reason' => 'Ajuste']);
    $area = ($this->areaOf)($this->s->spaceA);
    $this->actingAs($this->s->c->gestorAdmin)->putJson("/api/admin/storage-areas/{$area['id']}", StorageLayoutScenario::areaPut($area, [
        'spaces' => [['id' => $this->s->spaceA->id, 'key' => null, 'name' => 'A1', 'height_m' => $area['spaces'][0]['height_m'], 'max_capacity' => 1000, 'capacity_unit' => 'L', 'warn_pct' => 70, 'crit_pct' => 90]],
    ]))->assertOk();

    $this->s->place($this, $this->ops, $this->s->lot, $this->s->spaceA->fresh(), '50', '60')->assertCreated()->assertJsonPath('data.quantity_l', '60.000');
    expect(StoragePlacement::query()->where('branch_location_id', $this->s->spaceA->id)->count())->toBe(1);
});

test('spec 027 M1(c): si la unidad del espacio cambió, el regreso va a Por ubicar', function () {
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '100.000', null);
    $uuid = ($this->treatNew)($placement, '100')->assertOk()->json('data.execution_uuid');
    DB::table('branch_locations')->where('id', $this->s->spaceA->id)->update(['capacity_unit' => 'L']);
    $execution = WasteTreatmentExecution::query()->where('uuid', $uuid)->sole();

    $this->actingAs($this->ops)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => $execution->version, 'reason' => 'Error'])
        ->assertOk()->assertJsonPath('storage_returns.0.to_unplaced', true);
});

test('spec 027 B1: tratar desde el mapa pasa por la policy de tratamientos; una organización inactiva no ve su inventario', function () {
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '100.000', null);
    $foreign = TreatmentScenario::finalizedExecutionFor($this->s->c, $this->s->perWaste['gestor2'], '1.000');

    $this->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$placement->uuid}/treat", ['quantity_kg' => '1', 'execution_uuid' => $foreign->uuid])
        ->assertNotFound()->assertJsonPath('message', WasteTreatmentExecution::NOT_FOUND_MESSAGE);

    $this->s->c->gestor->forceFill(['is_active' => false])->save();
    $this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory")->assertNotFound();
    ($this->treatNew)($placement, '1')->assertNotFound();
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->c->platform->id);
    $this->actingAs($staff)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory")->assertOk();
});

test('spec 027 B2: la búsqueda tiene su limitador (30 por minuto)', function () {
    for ($i = 0; $i < 30; $i++) {
        $this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory/search?q=ab")->assertOk();
    }

    $this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory/search?q=ab")->assertStatus(429);
});

test('spec 027 B2: Por ubicar y la búsqueda filtran en SQL los residuos sin stock ni nada por ubicar', function () {
    // El agrupado tratado completo sin pasar por el almacenamiento no llega al cálculo en PHP.
    $this->s->g->treat('1500.000', GroupedLotScenario::daysAgo(2), GroupedLotScenario::daysAgo(1));
    $groupId = $this->s->lot->unload_reception_group_id;
    $bindings = [];
    DB::listen(function ($query) use (&$bindings) {
        if (str_contains($query->sql, '"m"."type"')) {
            $bindings = [...$bindings, ...$query->bindings];
        }
    });

    $rows = collect($this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory/unplaced")->assertOk()->json('data'));
    $this->actingAs($this->ops)->getJson("/api/admin/branches/{$this->s->c->plant->id}/storage-inventory/search?q=generador")->assertOk();

    expect($rows->pluck('lot.lot_uuid'))->not->toContain($this->s->lot->uuid)
        ->and($rows)->not->toBeEmpty()
        ->and($bindings)->not->toContain($groupId);
});

test('spec 027 B3: no se repite el aviso del mismo espacio y nivel antes de 1 hora', function () {
    $this->seed(NotificationEventSeeder::class);
    $alertsOfA = fn () => InboxNotification::query()->where('entity_uuid', $this->s->spaceA->uuid)->count();
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '750.000', null);
    $first = $alertsOfA();
    expect($first)->toBeGreaterThan(0);

    $inB = StorageInventoryService::transfer($this->ops, $placement, $this->s->spaceB, '700.000', null, null)['to'];
    StorageInventoryService::transfer($this->ops, $inB, $this->s->spaceA, '700.000', null, null);
    expect($alertsOfA())->toBe($first)
        ->and($this->s->spaceA->fresh()->storage_alert_level)->toBe('YELLOW');

    Carbon::setTestNow(now()->addMinutes(61));
    StorageInventoryService::transfer($this->ops, $placement->fresh(), $this->s->spaceB, '700.000', null, null);
    StorageInventoryService::transfer($this->ops, $inB->fresh(), $this->s->spaceA, '700.000', null, null);
    expect($alertsOfA())->toBe($first * 2);
    Carbon::setTestNow();
});

test('spec 027 B4: el libro exige la organización del lote, espacios de su sede y sin tratamiento en entregas y mermas', function () {
    $row = fn (array $over) => [
        'uuid' => (string) Str::uuid(), 'organization_id' => $this->s->c->gestor->id, 'received_lot_id' => $this->s->lot->id, 'type' => 'SHRINKAGE',
        'from_location_id' => $this->s->spaceA->id, 'quantity_kg' => '1.000', 'reason' => 'x', 'balances' => '{}', 'created_at' => now(), ...$over,
    ];
    $fails = function (array $over, string $message) use ($row) {
        try {
            DB::transaction(fn () => DB::table('storage_movements')->insert($row($over)));
            $this->fail('Debió fallar');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain($message);
        }
    };
    $foreignFloor = StorageFloor::factory()->create(['branch_id' => Branch::factory()->create(['organization_id' => $this->s->c->gestor->id])->id]);
    $elsewhere = StorageInventoryScenario::space($foreignFloor, 'Otra', 'O1', '100.000', 'KG');
    $dock = BranchLocation::factory()->create(['branch_id' => $this->s->c->plant->id]);
    $execution = $this->s->g->treat('1.000', GroupedLotScenario::daysAgo(2), GroupedLotScenario::daysAgo(1));

    $fails(['organization_id' => $this->s->c->gestor2->id], 'organización');
    $fails(['from_location_id' => $elsewhere->id], 'sede');
    $fails(['from_location_id' => $dock->id], 'sede');
    $fails(['waste_treatment_execution_id' => $execution->id], 'tratamiento');
    $fails(['type' => 'DELIVERY', 'reason' => null, 'destination' => 'X', 'reference' => 'Y', 'waste_treatment_execution_id' => $execution->id], 'tratamiento');

    DB::table('storage_movements')->insert($row([]));
    expect(StorageMovement::query()->count())->toBe(1);
});

test('spec 027 B4: la estancia exige que la sede del espacio sea de la organización del lote', function () {
    expect(fn () => DB::transaction(fn () => DB::table('storage_placements')->insert([
        'uuid' => (string) Str::uuid(), 'received_lot_id' => $this->s->lot->id, 'branch_location_id' => $this->s->spaceA->id,
        'storage_area_id' => $this->s->spaceA->storage_area_id, 'organization_id' => $this->s->c->gestor2->id,
        'quantity_kg' => '1.000', 'first_placed_at' => now(), 'last_moved_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ])))->toThrow(QueryException::class, 'la sede del espacio debe ser de la organización del residuo');
});

test('spec 027 B5: el historial lee los espacios borrados', function () {
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceB, '10.000', null);
    StorageInventoryService::transfer($this->ops, $placement, $this->s->spaceA, '10.000', null, null);
    $areaB = StorageArea::query()->findOrFail($this->s->spaceB->storage_area_id);
    $this->actingAs($this->s->c->gestorAdmin)->deleteJson("/api/admin/storage-areas/{$areaB->id}", ['expected_version' => $areaB->version])->assertNoContent();

    $rows = $this->actingAs($this->ops)->getJson("/api/admin/received-lots/{$this->s->lot->uuid}/storage-movements")->assertOk()->json('data');
    expect($rows[0]['from'])->toBe(['id' => $this->s->spaceB->id, 'name' => 'B1'])
        ->and($rows[1]['to'])->toBe(['id' => $this->s->spaceB->id, 'name' => 'B1']);
    $this->actingAs($this->ops)->getJson("/api/admin/storage-placements/{$placement->uuid}/movements")->assertOk();
});

test('spec 027 B6: la auditoría de TREATMENT y RETURN lleva la IP y el navegador', function () {
    $placement = StorageInventoryService::place($this->ops, $this->s->lot, $this->s->spaceA, '100.000', null);
    $uuid = $this->withHeaders(['User-Agent' => 'Navegador-027'])->actingAs($this->ops)->postJson("/api/admin/storage-placements/{$placement->uuid}/treat", [
        'quantity_kg' => '50', 'new' => ['treatment_id' => $this->bt->treatment_id, 'started_on' => GroupedLotScenario::daysAgo(1)],
    ])->assertOk()->json('data.execution_uuid');
    $execution = WasteTreatmentExecution::query()->where('uuid', $uuid)->sole();
    $this->withHeaders(['User-Agent' => 'Navegador-027'])->actingAs($this->ops)->postJson("/api/admin/treatment-executions/{$uuid}/cancel", ['expected_version' => $execution->version, 'reason' => 'Error'])->assertOk();

    foreach (['STORAGE_TO_TREATMENT', 'STORAGE_RETURNED'] as $event) {
        expect(SecurityLog::query()->where('event_type', $event)->sole()->only(['ip_address', 'user_agent']))->toBe(['ip_address' => '127.0.0.1', 'user_agent' => 'Navegador-027']);
    }
});

test('spec 027 B7: operar devuelve la negación de ver (403 sin storage_areas.read)', function () {
    $actor = actorWithSeededRoles(['OPERACIONES'], $this->s->c->gestor->id);
    DB::table('role_permissions')->where('role_id', DB::table('roles')->where('code', 'OPERACIONES')->value('id'))
        ->where('permission_id', DB::table('permissions')->where('code', 'storage_areas.read')->value('id'))->update(['is_active' => false]);

    $decision = StorageInventoryPolicy::operate($actor->fresh(), $this->s->c->plant);
    expect($decision->denied())->toBeTrue()
        ->and($decision->message())->toBe('No puede consultar las áreas de almacenamiento.');
});
