<?php

use App\Models\WeightDistribution;
use App\Services\WeightDistribution\WeightDistributionMatrix;
use Illuminate\Support\Facades\DB;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (research R5 y R6, Clarification 14, T008): filas (generador,
// sede), columnas (grupo, residuo), celdas `{group_id}:{waste_id}:{branch_id}`,
// base/suma/diferencia por grupo, huella de estructura y reparto de una celda
// entre sus líneas.

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
});

/** @return array{distribution: WeightDistribution, matrix: WeightDistributionMatrix, a: int, b: int} */
function wd20Matrix(WeightDistributionScenario $s, array $quantities = []): array
{
    $distribution = $s->distribution(quantities: $quantities);
    $groupIds = $distribution->groups()->orderBy('id')->pluck('id', 'unload_reception_group_id');

    return [
        'distribution' => $distribution,
        'matrix' => WeightDistributionMatrix::for($distribution),
        'a' => $groupIds[$s->groupA->id],
        'b' => $groupIds[$s->groupB->id],
    ];
}

test('spec 020 R6: deriva las líneas por group_item -> TSI -> WSRI -> WSR (generador, sede y residuo)', function () {
    $lines = WeightDistributionMatrix::deriveLines($this->s->reception)->keyBy('unload_reception_group_item_id');

    expect($lines)->toHaveCount(5);

    foreach (['A1' => [1, 1], 'A2' => [2, 1], 'B1' => [1, 2], 'B2' => [1, 2], 'B3' => [3, 3]] as $key => [$generator, $waste]) {
        $line = $lines[$this->s->items[$key]->id];

        expect($line['generator_organization_id'])->toBe($this->s->generators[$generator]->id)
            ->and($line['generator_branch_id'])->toBe($this->s->branches[$generator]->id)
            ->and($line['waste_id'])->toBe($this->s->wastes[$waste]->id)
            ->and($line['unload_reception_group_id'])->toBe($this->s->items[$key]->unload_reception_group_id)
            ->and($line['loaded_weight_kg'])->toBe($this->s->items[$key]->loaded_weight_kg);
    }
});

test('spec 020 Clarification 14: dos líneas del mismo residuo y sede en el grupo se suman en una celda', function () {
    ['matrix' => $matrix, 'b' => $b] = wd20Matrix($this->s, ['B1' => '11.000', 'B2' => '19.500']);
    $key = "{$b}:{$this->s->wastes[2]->id}:{$this->s->branches[1]->id}";

    expect($matrix->cells()[$key])->toBe([
        'quantity_kg' => '30.500',
        'suggested_kg' => '30.000',
        'loaded_kg' => '30.000',
        'line_count' => 2,
    ]);
});

test('spec 020 R6: las celdas sin carga no aparecen; una línea sin peso sí, con loaded_kg null', function () {
    ['matrix' => $matrix, 'a' => $a, 'b' => $b] = wd20Matrix($this->s);
    $w = fn (int $n) => $this->s->wastes[$n]->id;
    $br = fn (int $n) => $this->s->branches[$n]->id;

    expect(array_keys($matrix->cells()))->toEqualCanonicalizing([
        "{$a}:{$w(1)}:{$br(1)}", "{$a}:{$w(1)}:{$br(2)}", "{$b}:{$w(2)}:{$br(1)}", "{$b}:{$w(3)}:{$br(3)}",
    ])
        ->and($matrix->cells())->not->toHaveKey("{$a}:{$w(1)}:{$br(3)}")
        ->and($matrix->cells()["{$b}:{$w(3)}:{$br(3)}"])->toBe([
            'quantity_kg' => '0.000', 'suggested_kg' => '0.000', 'loaded_kg' => null, 'line_count' => 1,
        ]);
});

test('spec 020 R6: una celda con alguna línea vacía queda vacía (borrador, FR-008)', function () {
    ['matrix' => $matrix, 'b' => $b] = wd20Matrix($this->s, ['B1' => null]);

    expect($matrix->cells()["{$b}:{$this->s->wastes[2]->id}:{$this->s->branches[1]->id}"]['quantity_kg'])->toBeNull();
});

test('spec 020 R6: filas por generador y sede, columnas por tratamiento, gestor y residuo', function () {
    ['matrix' => $matrix, 'a' => $a, 'b' => $b] = wd20Matrix($this->s);

    expect(array_column($matrix->rows(), 'key'))->toBe([
        "{$this->s->generators[1]->id}:{$this->s->branches[1]->id}",
        "{$this->s->generators[2]->id}:{$this->s->branches[2]->id}",
        "{$this->s->generators[3]->id}:{$this->s->branches[3]->id}",
    ])
        ->and($matrix->rows()[0]['generator'])->toBe(['id' => $this->s->generators[1]->id, 'name' => 'Generador 1'])
        ->and($matrix->rows()[0]['branch'])->toBe(['id' => $this->s->branches[1]->id, 'name' => 'Sede G1'])
        ->and(array_column($matrix->columns(), 'key'))->toBe([
            "{$a}:{$this->s->wastes[1]->id}",
            "{$b}:{$this->s->wastes[2]->id}",
            "{$b}:{$this->s->wastes[3]->id}",
        ])
        ->and($matrix->columns()[1]['waste'])->toBe(['id' => $this->s->wastes[2]->id, 'name' => 'Residuo W2'])
        ->and($matrix->columns()[1]['group_id'])->toBe($b);
});

test('spec 020 FR-007: base, suma y diferencia por grupo', function () {
    ['matrix' => $matrix, 'a' => $a, 'b' => $b] = wd20Matrix($this->s, ['A1' => '41.000', 'B1' => null]);
    $groups = collect($matrix->groups())->keyBy('id');

    expect($groups[$a]['base_kg'])->toBe('101.000')
        ->and($groups[$a]['base_source'])->toBe('SCALE')
        ->and($groups[$a]['sum_kg'])->toBe('101.000')
        ->and($groups[$a]['difference_kg'])->toBe('0.000')
        ->and($groups[$a]['treatment'])->toBe(['id' => $this->s->treatmentA->id, 'name' => 'A Incineración'])
        ->and($groups[$a]['gestor'])->toBe(['id' => $this->s->receiver->id, 'name' => $this->s->receiver->legal_name])
        ->and($groups[$b]['base_kg'])->toBe('30.300')
        ->and($groups[$b]['sum_kg'])->toBe('20.000')
        ->and($groups[$b]['difference_kg'])->toBe('-10.300')
        ->and(array_column($matrix->groups(), 'id'))->toBe([$a, $b]);
});

test('spec 020 R6: la huella depende de las llaves y de las bases, no del orden ni de las cantidades', function () {
    ['matrix' => $matrix, 'distribution' => $distribution, 'a' => $a] = wd20Matrix($this->s);
    $keys = array_keys($matrix->cells());
    $bases = collect($matrix->groups())->pluck('base_kg', 'id')->all();

    expect($matrix->structureHash())->toMatch('/^[0-9a-f]{64}$/')
        ->and(WeightDistributionMatrix::hashFor(array_reverse($keys), $bases))->toBe($matrix->structureHash())
        ->and(WeightDistributionMatrix::hashFor($keys, [...$bases, $a => '101.001']))->not->toBe($matrix->structureHash())
        ->and(WeightDistributionMatrix::hashFor(array_slice($keys, 1), $bases))->not->toBe($matrix->structureHash());

    $distribution->lines()->update(['quantity_kg' => '1.000']);

    expect(WeightDistributionMatrix::for($distribution->fresh())->structureHash())->toBe($matrix->structureHash());
});

test('spec 020 Clarification 14: la cantidad de una celda se reparte entre sus líneas en proporción al cargado, al gramo', function () {
    ['matrix' => $matrix, 'distribution' => $distribution, 'b' => $b] = wd20Matrix($this->s);
    $lineIds = $distribution->lines()->pluck('id', 'unload_reception_group_item_id');
    $b1 = $lineIds[$this->s->items['B1']->id];
    $b2 = $lineIds[$this->s->items['B2']->id];

    expect($matrix->splitCellAcrossLines("{$b}:{$this->s->wastes[2]->id}:{$this->s->branches[1]->id}", '31.000'))
        ->toBe([$b1 => '10.333', $b2 => '20.667'])
        ->and($matrix->splitCellAcrossLines("{$b}:{$this->s->wastes[3]->id}:{$this->s->branches[3]->id}", '5.000'))
        ->toBe([$lineIds[$this->s->items['B3']->id] => '5.000']);
});

test('spec 020 R6: una celda bloqueada no se reparte', function () {
    ['matrix' => $matrix, 'a' => $a] = wd20Matrix($this->s);

    $matrix->splitCellAcrossLines("{$a}:{$this->s->wastes[1]->id}:{$this->s->branches[3]->id}", '1.000');
})->throws(InvalidArgumentException::class);

test('spec 020 R6: el número de consultas no crece con las líneas', function () {
    ['distribution' => $distribution] = wd20Matrix($this->s);

    $count = function (WeightDistribution $distribution): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $matrix = WeightDistributionMatrix::for($distribution->fresh());
        $matrix->groups();
        $matrix->rows();
        $matrix->columns();
        $matrix->cells();
        $matrix->structureHash();
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $small = $count($distribution);
    $big = $count($this->s->distribution($this->s->plainCarrierReception()));
    $other = $this->s->outOfToleranceReception();
    $this->s->conciliation($other['outOfTolerance'], agreed: '95.000');
    $bigger = $count($this->s->distribution($other['reception']));

    expect($small)->toBeLessThanOrEqual(6)
        ->and($big)->toBe($small)
        ->and($bigger)->toBe($small);
});
