<?php

use App\Services\WeightDistribution\LargestRemainder;

// Spec 020 (research R5, FR-006, T006): reparto en gramos enteros por el
// método del mayor resto, extraído de `UnloadReceptionService::splitDeclared`
// (spec 015). La suma de las partes es exactamente el total, al gramo.

/** @param  array<int|string, string>  $parts */
function wd20Sum(array $parts): string
{
    return array_reduce($parts, fn (string $carry, string $part) => bcadd($carry, $part, 3), '0.000');
}

test('spec 020 R5: reparte en proporción a los pesos y la suma da el total al gramo', function () {
    $parts = LargestRemainder::split('100.000', [1 => '1', 2 => '1', 3 => '1']);

    expect($parts)->toBe([1 => '33.334', 2 => '33.333', 3 => '33.333'])
        ->and(wd20Sum($parts))->toBe('100.000');

    expect(LargestRemainder::split('100.000', [10 => '30.000', 20 => '70.000']))->toBe([10 => '30.000', 20 => '70.000']);
});

test('spec 020 R5: la suma es exacta con pesos y totales arbitrarios', function () {
    $parts = LargestRemainder::split('987.654', [7 => '12.345', 3 => '0.001', 9 => '500.500', 4 => '77.777']);

    expect(wd20Sum($parts))->toBe('987.654')
        ->and(array_keys($parts))->toBe([7, 3, 9, 4]);
});

test('spec 020 FR-006: los pesos nulos o 0 reciben 0', function () {
    expect(LargestRemainder::split('50.000', ['a' => null, 'b' => '0.000', 'c' => '10.000']))
        ->toBe(['a' => '0.000', 'b' => '0.000', 'c' => '50.000']);
});

test('spec 020 FR-006: si todos los pesos son nulos o 0, partes iguales', function () {
    expect(LargestRemainder::split('10.000', [4 => null, 5 => '0', 6 => null]))
        ->toBe([4 => '3.334', 5 => '3.333', 6 => '3.333']);
});

test('spec 020 R5: total 0 reparte 0 a todos', function () {
    expect(LargestRemainder::split('0.000', [1 => '10.000', 2 => '5.000']))->toBe([1 => '0.000', 2 => '0.000'])
        ->and(LargestRemainder::split('0', [1 => null]))->toBe([1 => '0.000']);
});

test('spec 020 R5: el desempate es estable por llave, no por el orden de entrada', function () {
    expect(LargestRemainder::split('0.001', [5 => '1', 2 => '1']))->toBe([5 => '0.000', 2 => '0.001'])
        ->and(LargestRemainder::split('0.001', [2 => '1', 5 => '1']))->toBe([2 => '0.001', 5 => '0.000']);
});

test('spec 020 R5: total con 3 decimales', function () {
    expect(LargestRemainder::split('0.007', [1 => '1', 2 => '1']))->toBe([1 => '0.004', 2 => '0.003'])
        ->and(LargestRemainder::split('1.5', [1 => '2', 2 => '1']))->toBe([1 => '1.000', 2 => '0.500']);
});

test('spec 020 R5: sin llaves no hay partes', function () {
    expect(LargestRemainder::split('100.000', []))->toBe([]);
});

test('spec 020 R5: un total negativo se rechaza', function () {
    LargestRemainder::split('-1.000', [1 => '1']);
})->throws(InvalidArgumentException::class);
