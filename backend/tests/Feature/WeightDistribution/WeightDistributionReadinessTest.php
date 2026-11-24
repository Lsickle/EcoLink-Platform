<?php

use App\Models\SecurityLog;
use App\Models\UnloadReception;
use App\Models\WeightDistribution;
use App\Models\WeightDistributionGroup;
use App\Models\WeightDistributionLine;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use App\Services\WeightDistribution\WeightDistributionReadiness;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (US1, T011; research R3, R4 y R5; FR-001 a FR-004, FR-006):
// `WeightDistributionReadiness::evaluate()` crea la distribución de un
// descargue cerrado cuando todos sus grupos tienen base.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
});

/** @return array{distribution: ?WeightDistribution, created: bool} */
function wd20rdEvaluate(UnloadReception $reception, $trigger = null): array
{
    return app(WeightDistributionReadiness::class)->evaluate($reception, $trigger);
}

/** @return array<int, string> sugerencia por id de group item */
function wd20rdSuggestions(WeightDistribution $distribution): array
{
    return WeightDistributionLine::query()->where('weight_distribution_id', $distribution->id)
        ->pluck('suggested_kg', 'unload_reception_group_item_id')->map(fn ($kg) => (string) $kg)->all();
}

test('spec 020 FR-001 FR-003 R4: recepción CLOSED del Subgestor con base en todos sus grupos crea un DRAFT por distribuir con bases SCALE', function () {
    $result = wd20rdEvaluate($this->s->reception, $this->s->subgestorLogistics);
    $distribution = $result['distribution'];

    expect($result['created'])->toBeTrue()
        ->and($distribution)->toBeInstanceOf(WeightDistribution::class)
        ->and($distribution->mode)->toBe(WeightDistribution::MODE_SUBGESTOR)
        ->and($distribution->statusCode())->toBe('DRAFT')
        ->and($distribution->draft_saved_at)->toBeNull()
        ->and($distribution->confirmed_at)->toBeNull()
        ->and($distribution->version)->toBe(1)
        ->and($distribution->carrier_organization_id)->toBe($this->s->subgestor->id)
        ->and($distribution->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($distribution->receiving_organization_id)->toBe($this->s->receiver->id)
        ->and($distribution->created_by_trigger_user_id)->toBe($this->s->subgestorLogistics->id)
        ->and($distribution->structure_hash)->toBe(WeightDistributionMatrix::for($distribution)->structureHash());

    $groups = WeightDistributionGroup::query()->where('weight_distribution_id', $distribution->id)->get()->keyBy('unload_reception_group_id');

    expect($groups)->toHaveCount(2)
        ->and((string) $groups[$this->s->groupA->id]->base_kg)->toBe('101.000')
        ->and($groups[$this->s->groupA->id]->base_source)->toBe('SCALE')
        ->and($groups[$this->s->groupA->id]->conciliation_id)->toBeNull()
        ->and((string) $groups[$this->s->groupB->id]->base_kg)->toBe('30.300');
});

test('spec 020 FR-006 R5: la sugerencia reparte cada base en proporción a lo cargado y suma exacta; la línea sin peso recibe 0', function () {
    $distribution = wd20rdEvaluate($this->s->reception)['distribution'];
    $suggestions = wd20rdSuggestions($distribution);
    $items = $this->s->items;

    expect($suggestions[$items['A1']->id])->toBe('40.400')
        ->and($suggestions[$items['A2']->id])->toBe('60.600')
        ->and($suggestions[$items['B1']->id])->toBe('10.100')
        ->and($suggestions[$items['B2']->id])->toBe('20.200')
        ->and($suggestions[$items['B3']->id])->toBe('0.000');

    // El borrador arranca con la sugerencia.
    $quantities = WeightDistributionLine::query()->where('weight_distribution_id', $distribution->id)
        ->pluck('quantity_kg', 'unload_reception_group_item_id')->map(fn ($kg) => (string) $kg)->all();
    expect($quantities)->toBe($suggestions);

    foreach (WeightDistributionMatrix::for($distribution)->groups() as $group) {
        expect($group['difference_kg'])->toBe('0.000');
    }
});

test('spec 020 FR-006: un grupo sin ningún peso cargado reparte la base en partes iguales al gramo', function () {
    $reception = $this->s->externalReception();
    $this->s->group($reception, $this->s->treatmentB, $this->s->receiver, '10.001', [
        'Z1' => [1, 2, null],
        'Z2' => [2, 2, null],
    ]);

    $suggestions = wd20rdSuggestions(wd20rdEvaluate($reception)['distribution']);

    expect($suggestions[$this->s->items['Z1']->id])->toBe('5.001')
        ->and($suggestions[$this->s->items['Z2']->id])->toBe('5.000');
});

test('spec 020 FR-002 R4: con un grupo fuera de tolerancia sin conciliación, o con la conciliación abierta, no crea nada', function () {
    $variant = $this->s->outOfToleranceReception();

    expect(wd20rdEvaluate($variant['reception'])['distribution'])->toBeNull();

    $this->s->conciliation($variant['outOfTolerance']);

    expect(wd20rdEvaluate($variant['reception']))->toBe(['distribution' => null, 'created' => false])
        ->and(WeightDistribution::query()->count())->toBe(0);
});

test('spec 020 FR-001: con la conciliación AGREED la base del grupo es lo acordado, con su conciliation_id', function () {
    $variant = $this->s->outOfToleranceReception();
    $conciliation = $this->s->conciliation($variant['outOfTolerance'], '95.000');

    $distribution = wd20rdEvaluate($variant['reception'])['distribution'];
    $groups = $distribution->groups()->get()->keyBy('unload_reception_group_id');

    expect((string) $groups[$variant['outOfTolerance']->id]->base_kg)->toBe('95.000')
        ->and($groups[$variant['outOfTolerance']->id]->base_source)->toBe('AGREED')
        ->and($groups[$variant['outOfTolerance']->id]->conciliation_id)->toBe($conciliation->id)
        ->and($groups[$variant['within']->id]->base_source)->toBe('SCALE')
        ->and((string) $groups[$variant['within']->id]->base_kg)->toBe('10.000');

    $suggestions = wd20rdSuggestions($distribution);
    expect($suggestions[$this->s->items['X1']->id])->toBe('47.500')
        ->and($suggestions[$this->s->items['X2']->id])->toBe('47.500');
});

test('spec 020 FR-002: una recepción sin cerrar no crea nada', function () {
    expect(wd20rdEvaluate($this->s->openReception())['distribution'])->toBeNull()
        ->and(WeightDistribution::query()->count())->toBe(0);
});

test('spec 020 FR-004 R4: es idempotente; la segunda llamada devuelve la misma sin crear otra', function () {
    $first = wd20rdEvaluate($this->s->reception);
    $second = wd20rdEvaluate($this->s->reception);

    expect($first['created'])->toBeTrue()
        ->and($second['created'])->toBeFalse()
        ->and($second['distribution']->id)->toBe($first['distribution']->id)
        ->and(WeightDistribution::query()->count())->toBe(1)
        ->and(WeightDistributionLine::query()->count())->toBe(5);
});

test('spec 020 R3: una recepción EXTERNAL del Subgestor también queda en modo SUBGESTOR', function () {
    expect(wd20rdEvaluate($this->s->externalReception())['distribution']->mode)->toBe(WeightDistribution::MODE_SUBGESTOR);
});

test('spec 020 R11: registra WEIGHT_DISTRIBUTION_CREATED con el modo, sin datos personales', function () {
    $distribution = wd20rdEvaluate($this->s->reception, $this->s->subgestorLogistics)['distribution'];

    $log = SecurityLog::query()->where('event_type', 'WEIGHT_DISTRIBUTION_CREATED')->sole();

    expect($log->result)->toBe('SUCCESS')
        ->and($log->user_id)->toBe($this->s->subgestorLogistics->id)
        ->and($log->metadata['weight_distribution_id'])->toBe($distribution->id)
        ->and($log->metadata['unload_reception_id'])->toBe($this->s->reception->id)
        ->and($log->metadata['mode'])->toBe('SUBGESTOR');
});
