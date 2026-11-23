<?php

use App\Models\Conciliation;
use App\Models\Role;
use App\Models\UnloadReceptionGroup;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConciliationScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 019 (US4, T030, contracts §7, research R10): la recepción de la spec
// 015, en las vistas del transportador y de la planta, dice por grupo el
// estado de su conciliación (NONE, OPEN o AGREED; null si el grupo está dentro
// de tolerancia), cargado en una consulta, sin N+1.

beforeEach(function () {
    $flow = ConciliationScenario::fromUnloadFlow($this);
    $this->u = $flow['u'];
    $this->reception = $flow['reception'];
    $this->noneGroup = $flow['group'];

    // Con la recepción CLOSED el trigger de la 015 congela los grupos: todo en el INSERT.
    $this->openGroup = UnloadReceptionGroup::factory()->create(urcbWeights($this->reception->id, true));
    $this->agreedGroup = UnloadReceptionGroup::factory()->create(urcbWeights($this->reception->id, true));
    $this->withinGroup = UnloadReceptionGroup::factory()->create(urcbWeights($this->reception->id, false));

    $opener = $this->u->crewUser($this->reception->route);
    $this->open = Conciliation::factory()->create(['unload_reception_group_id' => $this->openGroup->id, 'opened_by_user_id' => $opener->id, 'opened_by_organization_id' => $opener->tenant_organization_id])->fresh();
    $this->agreed = Conciliation::factory()->agreed('95.000')->create(['unload_reception_group_id' => $this->agreedGroup->id, 'opened_by_user_id' => $opener->id, 'opened_by_organization_id' => $opener->tenant_organization_id])->fresh();
});

/** @return array<string, mixed> */
function urcbWeights(int $receptionId, bool $outOfTolerance): array
{
    return [
        'unload_reception_id' => $receptionId,
        'loaded_weight_kg' => '100.000',
        'declared_unload_kg' => '100.000',
        'remaining_kg' => '0.000',
        'received_weight_kg' => $outOfTolerance ? '90.000' : '101.000',
        'discrepancy_kg' => $outOfTolerance ? '-10.000' : '1.000',
        'discrepancy_percentage' => $outOfTolerance ? '-10.00' : '1.00',
        'tolerance_percent' => '2.00',
        'requires_conciliation' => $outOfTolerance,
    ];
}

/**
 * @param  list<array<string, mixed>>  $groups
 * @return array<int, mixed>
 */
function urcbByGroup(array $groups): array
{
    return collect($groups)->mapWithKeys(fn (array $group) => [$group['id'] => $group['conciliation']])->all();
}

function urcbAssertBadges(array $groups, object $test): void
{
    $badges = urcbByGroup($groups);

    expect($badges[$test->noneGroup->id])->toBe(['status' => 'NONE', 'uuid' => null, 'reference_number' => null, 'agreed_quantity_kg' => null])
        ->and($badges[$test->openGroup->id])->toBe(['status' => 'OPEN', 'uuid' => $test->open->uuid, 'reference_number' => $test->open->reference_number, 'agreed_quantity_kg' => null])
        ->and($badges[$test->agreedGroup->id])->toBe(['status' => 'AGREED', 'uuid' => $test->agreed->uuid, 'reference_number' => $test->agreed->reference_number, 'agreed_quantity_kg' => '95.000'])
        ->and($badges[$test->withinGroup->id])->toBeNull();
}

test('spec 019 T030 contracts §7: la vista del transportador trae la conciliación de cada grupo', function () {
    // T034b H7: con conciliations.read (LOGÍSTICA de la transportadora); la tripulación solo ve el estado.
    $carrierLogistics = actorWithSeededRoles(['LOGÍSTICA'], $this->reception->tenant_organization_id);
    $groups = UnloadReceptionScenario::receptionResponse($this, $this->u->m->unload, $carrierLogistics)
        ->assertOk()->json('reception.groups');

    urcbAssertBadges($groups, $this);
});

test('spec 019 T034b H7: sin conciliations.read (CONDUCTOR_AUXILIAR) la etiqueta trae solo el estado, sin enlace ni cantidad', function () {
    $crew = $this->u->crewUser($this->reception->route);
    UserRole::query()->where('user_id', $crew->id)->forceDelete();
    UserRole::query()->create([
        'user_id' => $crew->id, 'role_id' => Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->value('id'), 'is_active' => true,
    ]);
    $crew = $crew->fresh();
    expect($crew->hasRole('CONDUCTOR_AUXILIAR'))->toBeTrue()
        ->and($crew->hasPermission('conciliations.read'))->toBeFalse();

    $badges = urcbByGroup(UnloadReceptionScenario::receptionResponse($this, $this->u->m->unload, $crew)->assertOk()->json('reception.groups'));

    expect($badges[$this->noneGroup->id])->toBe(['status' => 'NONE', 'uuid' => null, 'reference_number' => null, 'agreed_quantity_kg' => null])
        ->and($badges[$this->openGroup->id])->toBe(['status' => 'OPEN', 'uuid' => null, 'reference_number' => null, 'agreed_quantity_kg' => null])
        ->and($badges[$this->agreedGroup->id])->toBe(['status' => 'AGREED', 'uuid' => null, 'reference_number' => null, 'agreed_quantity_kg' => null])
        ->and($badges[$this->withinGroup->id])->toBeNull();
});

test('spec 019 T030 contracts §7: la vista de la planta trae la conciliación de cada grupo', function () {
    urcbAssertBadges($this->u->show($this->reception)->assertOk()->json('reception.groups'), $this);
});

test('spec 019 T030 R10: los listados de la 015 también la traen', function () {
    $row = collect($this->u->listReceptions()->assertOk()->json('data'))->firstWhere('id', $this->reception->id);

    urcbAssertBadges($row['groups'], $this);
});

test('spec 019 T030 R10: sin N+1 — una consulta a conciliations y una a conciliation_statuses por petición', function () {
    $crew = $this->u->crewUser($this->reception->route);
    $plant = $this->u->plantUser($this->reception->receiving_organization_id);

    foreach ([
        fn () => UnloadReceptionScenario::receptionResponse($this, $this->u->m->unload, $crew)->assertOk(),
        fn () => $this->u->show($this->reception, $plant)->assertOk(),
        fn () => $this->u->listReceptions($plant)->assertOk(),
    ] as $index => $request) {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request();
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        expect($queries->filter(fn (string $sql) => preg_match('/from "conciliations"/', $sql))->count())->toBe(1, "petición {$index}")
            ->and($queries->filter(fn (string $sql) => preg_match('/from "conciliation_statuses"/', $sql))->count())->toBe(1, "petición {$index}");
    }
});

test('spec 019 R10 (revisión de código, hallazgo 3): conciliations.read se consulta una vez por petición, no una por grupo', function () {
    $plant = $this->u->plantUser($this->reception->receiving_organization_id);
    $readChecks = function () use ($plant): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->u->show($this->reception, $plant)->assertOk();
        $count = collect(DB::getQueryLog())->filter(fn (array $query) => in_array('conciliations.read', $query['bindings'], true))->count();
        DB::disableQueryLog();

        return $count;
    };

    $few = $readChecks();
    foreach (range(1, 3) as $_) {
        UnloadReceptionGroup::factory()->create(urcbWeights($this->reception->id, true));
    }

    expect($few)->toBeLessThanOrEqual(1)
        ->and($readChecks())->toBe($few);
});
