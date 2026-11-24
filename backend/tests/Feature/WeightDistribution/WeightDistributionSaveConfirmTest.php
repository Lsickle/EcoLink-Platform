<?php

use App\Models\SecurityLog;
use App\Models\User;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionLine;
use App\Models\WorkflowLog;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US1, T012; contracts §3 y §4; FR-007 a FR-010, FR-012, FR-018,
// FR-021): guardar el borrador y confirmar la distribución del Subgestor.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
    $this->distribution = app(WeightDistributionReadiness::class)->evaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];
});

/** Llave de celda de un group item del escenario. */
function wd20scKey(WeightDistributionScenario $s, WeightDistribution $distribution, string $item): string
{
    $line = WeightDistributionLine::query()->where('weight_distribution_id', $distribution->id)
        ->where('unload_reception_group_item_id', $s->items[$item]->id)->sole();

    return WeightDistributionMatrix::cellKey($line->weight_distribution_group_id, $line->waste_id, $line->generator_branch_id);
}

/**
 * Celdas cuadradas del escenario: A1 50.5, A2 50.5 (= 101), B1+B2 30.001,
 * B3 0.299 (= 30.300). Con `$overrides` por clave de item.
 *
 * @param  array<string, string|null>  $overrides
 * @return array<string, string|null>
 */
function wd20scCells(WeightDistributionScenario $s, WeightDistribution $distribution, array $overrides = []): array
{
    $values = ['A1' => '50.5', 'A2' => '50.5', 'B1' => '30.001', 'B3' => '0.299', ...$overrides];
    $cells = [];

    foreach ($values as $item => $value) {
        $cells[wd20scKey($s, $distribution, $item)] = $value;
    }

    return $cells;
}

/** @param  array<string, mixed>  $cells */
function wd20scPut($test, User $actor, WeightDistribution $distribution, array $cells, ?int $version = null): TestResponse
{
    return $test->actingAs($actor)->putJson("/api/admin/weight-distributions/{$distribution->uuid}", [
        'expected_version' => $version ?? $distribution->fresh()->version,
        'cells' => $cells,
    ]);
}

function wd20scConfirm($test, User $actor, WeightDistribution $distribution, ?int $version = null): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/weight-distributions/{$distribution->uuid}/confirm", [
        'expected_version' => $version ?? $distribution->fresh()->version,
    ]);
}

test('spec 020 FR-008: PUT con todas las celdas guarda el borrador aunque no cuadre, sube la versión y fija draft_saved_*', function () {
    $cells = wd20scCells($this->s, $this->distribution, ['A1' => '10']);

    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, $cells)->assertOk()
        ->assertJsonPath('data.version', 2)
        ->assertJsonPath('data.status.code', 'DRAFT')
        ->assertJsonPath('data.cells.'.wd20scKey($this->s, $this->distribution, 'A1').'.quantity_kg', '10.000');

    $distribution = $this->distribution->fresh();
    expect($distribution->version)->toBe(2)
        ->and($distribution->draft_saved_at)->not->toBeNull()
        ->and($distribution->draft_saved_by)->toBe($this->s->subgestorLogistics->id)
        ->and($distribution->statusCode())->toBe('DRAFT');

    $groups = collect(WeightDistributionMatrix::for($distribution)->groups())->keyBy('id');
    $groupA = $groups->firstWhere('base_kg', '101.000');
    expect($groupA['sum_kg'])->toBe('60.500')
        ->and($groupA['difference_kg'])->toBe('-40.500');
});

test('spec 020 Clarification 14 R5: una celda con varias líneas se reparte entre ellas al gramo, en proporción a lo cargado', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution))->assertOk();

    $quantities = WeightDistributionLine::query()->where('weight_distribution_id', $this->distribution->id)
        ->pluck('quantity_kg', 'unload_reception_group_item_id')->map(fn ($kg) => (string) $kg);

    expect($quantities[$this->s->items['B1']->id])->toBe('10.000')
        ->and($quantities[$this->s->items['B2']->id])->toBe('20.001')
        ->and($quantities[$this->s->items['B3']->id])->toBe('0.299');
});

test('spec 020 FR-008: una celda null se guarda vacía', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution, ['B1' => null]))->assertOk()
        ->assertJsonPath('data.cells.'.wd20scKey($this->s, $this->distribution, 'B1').'.quantity_kg', null);

    expect(WeightDistributionLine::query()->whereIn('unload_reception_group_item_id', [$this->s->items['B1']->id, $this->s->items['B2']->id])->whereNull('quantity_kg')->count())->toBe(2);
});

test('spec 020 FR-012: PUT y confirm con expected_version vieja → 409 DISTRIBUTION_CHANGED', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution))->assertOk();

    wd20scPut($this, $this->s->subgestorOperations, $this->distribution, wd20scCells($this->s, $this->distribution), version: 1)
        ->assertStatus(409)->assertJsonPath('code', 'DISTRIBUTION_CHANGED');
    wd20scConfirm($this, $this->s->subgestorOperations, $this->distribution, version: 1)
        ->assertStatus(409)->assertJsonPath('code', 'DISTRIBUTION_CHANGED');

    expect($this->distribution->fresh()->version)->toBe(2);
});

test('spec 020 contracts §3: llave bloqueada o inexistente → 422 UNKNOWN_CELL; falta una → 422 MISSING_CELL', function () {
    $cells = wd20scCells($this->s, $this->distribution);
    $locked = WeightDistributionMatrix::cellKey(
        (int) $this->distribution->groups()->value('id'), $this->s->wastes[3]->id, $this->s->branches[1]->id,
    );

    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, [...$cells, $locked => '1'])
        ->assertUnprocessable()->assertJsonPath('code', 'UNKNOWN_CELL');

    $missing = $cells;
    array_pop($missing);
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, $missing)
        ->assertUnprocessable()->assertJsonPath('code', 'MISSING_CELL');

    expect($this->distribution->fresh()->version)->toBe(1);
});

test('spec 020 FR-007: validación por celda (texto, negativo, más de 3 decimales)', function (mixed $value) {
    $key = wd20scKey($this->s, $this->distribution, 'A1');

    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution, ['A1' => $value]))
        ->assertUnprocessable()->assertJsonValidationErrors(["cells.{$key}"]);

    expect($this->distribution->fresh()->version)->toBe(1);
})->with(['texto' => 'abc', 'negativo' => '-1', 'cuatro decimales' => '1.2345', 'coma' => '1,5']);

test('spec 020 FR-009: confirmar descuadrado o con vacías → 422 GROUPS_UNBALANCED con la diferencia por grupo', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution, ['A1' => '50', 'B3' => null]))->assertOk();

    $response = wd20scConfirm($this, $this->s->subgestorLogistics, $this->distribution)
        ->assertUnprocessable()->assertJsonPath('code', 'GROUPS_UNBALANCED')
        ->assertJsonCount(2, 'groups');

    $groups = collect($response->json('groups'))->keyBy('base_kg');
    expect($groups['101.000'])->toMatchArray(['sum_kg' => '100.500', 'difference_kg' => '-0.500', 'empty_count' => 0])
        ->and($groups['30.300'])->toMatchArray(['sum_kg' => '30.001', 'difference_kg' => '-0.299', 'empty_count' => 1]);

    expect($this->distribution->fresh()->statusCode())->toBe('DRAFT');
});

test('spec 020 FR-009: cuadrado → CONFIRMED con confirmed_at/by y WorkflowLog', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution))->assertOk();

    wd20scConfirm($this, $this->s->subgestorOperations, $this->distribution)->assertOk()
        ->assertJsonPath('data.status.code', 'CONFIRMED')
        ->assertJsonPath('data.version', 3)
        ->assertJsonPath('data.permissions.manage', false);

    $distribution = $this->distribution->fresh();
    expect($distribution->isConfirmed())->toBeTrue()
        ->and($distribution->confirmed_by_user_id)->toBe($this->s->subgestorOperations->id);

    $log = WorkflowLog::query()->where('process_type', 'WEIGHT_DISTRIBUTION')->where('process_id', $distribution->id)->sole();
    expect($log->new_status)->toBe('CONFIRMED')->and($log->source)->toBe('api');
});

test('spec 020 Edge Case: un grupo con base 0 exige todas sus celdas en 0 para confirmar', function () {
    $reception = $this->s->externalReception();
    $this->s->group($reception, $this->s->treatmentB, $this->s->subgestor, '0.000', ['Z1' => [3, 3, null]]);
    $distribution = app(WeightDistributionReadiness::class)->evaluate($reception)['distribution'];
    $e1 = wd20scKey($this->s, $distribution, 'E1');
    $z1 = wd20scKey($this->s, $distribution, 'Z1');

    wd20scPut($this, $this->s->subgestorLogistics, $distribution, [$e1 => '49.999', $z1 => '0.001'])->assertOk();
    wd20scConfirm($this, $this->s->subgestorLogistics, $distribution)->assertUnprocessable()->assertJsonPath('code', 'GROUPS_UNBALANCED');

    wd20scPut($this, $this->s->subgestorLogistics, $distribution, [$e1 => '50', $z1 => '0'])->assertOk();
    wd20scConfirm($this, $this->s->subgestorLogistics, $distribution)->assertOk()->assertJsonPath('data.status.code', 'CONFIRMED');
});

test('spec 020 FR-010: tras confirmar, PUT y confirm → 422 CONFIRMED_IMMUTABLE', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution))->assertOk();
    wd20scConfirm($this, $this->s->subgestorLogistics, $this->distribution)->assertOk();

    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution, ['A1' => '1']))
        ->assertUnprocessable()->assertJsonPath('code', 'CONFIRMED_IMMUTABLE');
    wd20scConfirm($this, $this->s->subgestorLogistics, $this->distribution)
        ->assertUnprocessable()->assertJsonPath('code', 'CONFIRMED_IMMUTABLE');
});

test('spec 020 FR-021 SC-006: la recepción, los grupos, sus líneas, el MDE y la conciliación quedan byte a byte iguales', function () {
    $variant = $this->s->outOfToleranceReception();
    $this->s->conciliation($variant['outOfTolerance'], '95.000');
    $distribution = app(WeightDistributionReadiness::class)->evaluate($variant['reception'])['distribution'];

    $snapshot = fn () => collect(['unload_receptions', 'unload_reception_groups', 'unload_reception_group_items', 'manifest_unloads', 'conciliations', 'conciliation_proposals'])
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()])
        ->all();
    $before = $snapshot();

    $cells = [
        wd20scKey($this->s, $distribution, 'X1') => '45',
        wd20scKey($this->s, $distribution, 'X2') => '50',
        wd20scKey($this->s, $distribution, 'X3') => '10',
    ];
    wd20scPut($this, $this->s->subgestorLogistics, $distribution, $cells)->assertOk();
    wd20scConfirm($this, $this->s->subgestorLogistics, $distribution)->assertOk();

    expect($snapshot())->toBe($before);
});

test('spec 020 FR-017 FR-018: 404 idéntico para la ajena; 403 para el staff, la receptora y CONDUCTOR_AUXILIAR', function () {
    $cells = wd20scCells($this->s, $this->distribution);
    $missing = $this->actingAs($this->s->strangerLogistics)->putJson('/api/admin/weight-distributions/'.fake()->uuid(), ['expected_version' => 1, 'cells' => $cells])->assertNotFound();

    $stranger = wd20scPut($this, $this->s->strangerLogistics, $this->distribution, $cells)->assertNotFound();
    wd20scConfirm($this, $this->s->strangerLogistics, $this->distribution)->assertNotFound();
    expect($stranger->json('message'))->toBe($missing->json('message'))->toBe(WeightDistribution::NOT_FOUND_MESSAGE);

    foreach ([$this->s->staff, $this->s->receiverLogistics, $this->s->receiverAdmin, $this->s->subgestorDriver] as $actor) {
        wd20scPut($this, $actor, $this->distribution, $cells)->assertForbidden();
        wd20scConfirm($this, $actor, $this->distribution)->assertForbidden();
    }

    expect($this->distribution->fresh()->version)->toBe(1);
});

test('spec 020 R11: eventos WEIGHT_DISTRIBUTION_DRAFT_SAVED y WEIGHT_DISTRIBUTION_CONFIRMED', function () {
    wd20scPut($this, $this->s->subgestorLogistics, $this->distribution, wd20scCells($this->s, $this->distribution))->assertOk();
    wd20scConfirm($this, $this->s->subgestorOperations, $this->distribution)->assertOk();

    $saved = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_DRAFT_SAVED')->sole();
    $confirmed = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_CONFIRMED')->sole();

    expect($saved->user_id)->toBe($this->s->subgestorLogistics->id)
        ->and($saved->metadata['weight_distribution_id'])->toBe($this->distribution->id)
        ->and($saved->metadata['version'])->toBe(2)
        ->and($confirmed->user_id)->toBe($this->s->subgestorOperations->id)
        ->and($confirmed->metadata['weight_distribution_id'])->toBe($this->distribution->id);
});
