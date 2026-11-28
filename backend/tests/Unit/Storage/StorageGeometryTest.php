<?php

use App\Services\Storage\StorageGeometry;

// Spec 026 (T006; research R3; FR-002, FR-003, FR-007, FR-008): geometría
// del servidor, fuente de verdad. Medidas en metros enteros; el árbol de una
// RECT usa posiciones absolutas desde la esquina del área (`at`), `a` a la
// izquierda o arriba y `b` a la derecha o abajo.

function s26Split(string $dir, int $at, array $a, array $b): array
{
    return ['dir' => $dir, 'at' => $at, 'a' => $a, 'b' => $b];
}

test('spec 026 FR-003: leaves() reparte el área en celdas según el árbol (bodega 20 × 12 dividida a los 8 m y luego a los 5 m)', function () {
    $layout = s26Split('V', 8, ['space_id' => 1], s26Split('H', 5, ['space_id' => 2], ['key' => 'tmp-1']));

    $cells = array_map(fn (array $cell) => [$cell['id'], $cell['x'], $cell['y'], $cell['w'], $cell['h']], StorageGeometry::leaves($layout, 20, 12));

    expect($cells)->toBe([
        ['id:1', 0, 0, 8, 12],
        ['id:2', 8, 0, 12, 5],
        ['key:tmp-1', 8, 5, 12, 7],
    ]);
});

test('spec 026 FR-003: un árbol válido no tiene errores; una hoja sola es el área completa', function () {
    expect(StorageGeometry::rectErrors(20, 12, ['space_id' => 4]))->toBe([])
        ->and(StorageGeometry::rectErrors(20, 12, s26Split('V', 8, ['space_id' => 1], ['key' => 'n1'])))->toBe([])
        ->and(StorageGeometry::rectErrors(2, 1, s26Split('V', 1, ['key' => 'a'], ['key' => 'b'])))->toBe([]);
});

test('spec 026 FR-003: el árbol inválido se rechaza con el motivo', function (int $length, int $width, mixed $layout, string $field, string $message) {
    expect(StorageGeometry::rectErrors($length, $width, $layout))->toHaveKey($field)
        ->and(StorageGeometry::rectErrors($length, $width, $layout)[$field])->toContain($message);
})->with([
    'línea en el borde' => [20, 12, s26Split('V', 0, ['key' => 'a'], ['key' => 'b']), 'layout', 'al menos 1 m'],
    'línea fuera del área' => [20, 12, s26Split('H', 12, ['key' => 'a'], ['key' => 'b']), 'width', '13 m'],
    'línea fuera de su celda' => [20, 12, s26Split('V', 8, s26Split('V', 10, ['key' => 'a'], ['key' => 'b']), ['key' => 'c']), 'layout', 'al menos 1 m'],
    'dirección desconocida' => [20, 12, s26Split('X', 8, ['key' => 'a'], ['key' => 'b']), 'layout', 'V u H'],
    'posición no entera' => [20, 12, ['dir' => 'V', 'at' => 8.5, 'a' => ['key' => 'a'], 'b' => ['key' => 'b']], 'layout', 'entero'],
    'hoja sin identificador' => [20, 12, ['name' => 'x'], 'layout', 'hoja'],
    'hoja con dos identificadores' => [20, 12, ['space_id' => 1, 'key' => 'a'], 'layout', 'hoja'],
    'hoja repetida' => [20, 12, s26Split('V', 8, ['space_id' => 1], ['space_id' => 1]), 'layout', 'repite'],
    'clave inválida' => [20, 12, ['key' => 'a b<'], 'layout', 'hoja'],
    'nodo con campos de más' => [20, 12, ['dir' => 'V', 'at' => 8, 'a' => ['key' => 'a'], 'b' => ['key' => 'b'], 'extra' => 1], 'layout', 'nodo'],
    'no es objeto' => [20, 12, 'texto', 'layout', 'nodo'],
    'largo menor que una línea interna' => [7, 12, s26Split('V', 8, ['key' => 'a'], ['key' => 'b']), 'length', 'no puede ser menor que 9 m'],
    'largo 0' => [0, 12, ['key' => 'a'], 'length', 'entre 1 y'],
    'medida enorme' => [5000, 12, ['key' => 'a'], 'length', 'entre 1 y'],
]);

test('spec 026 R3: el árbol no puede tener más hojas que el máximo', function () {
    $layout = ['key' => 'k0'];

    for ($i = 1; $i <= StorageGeometry::MAX_SPACES_PER_AREA; $i++) {
        $layout = s26Split('V', $i, $layout, ['key' => "k{$i}"]);
    }

    expect(StorageGeometry::rectErrors(StorageGeometry::MAX_SPACES_PER_AREA + 1, 2, $layout)['layout'] ?? '')->toContain('más de');
});

test('spec 026 FR-002: un polígono válido (el patio de contenedores del prototipo) no tiene errores y su superficie es la del shoelace', function () {
    $points = [[0, 0], [16, 0], [16, 5], [24, 5], [24, 10], [0, 10]];

    expect(StorageGeometry::polygonErrors($points, 1, 16))->toBe([])
        ->and(StorageGeometry::polygonArea($points))->toBe(200.0);
});

test('spec 026 FR-002: el polígono inválido se rechaza', function (mixed $points, int $x, int $y, string $message) {
    expect(StorageGeometry::polygonErrors($points, $x, $y))->toHaveKey('points')
        ->and(StorageGeometry::polygonErrors($points, $x, $y)['points'])->toContain($message);
})->with([
    'dos vértices' => [[[0, 0], [5, 0]], 0, 0, 'entre 3 y 50'],
    'vértice no entero' => [[[0, 0], [5.5, 0], [5, 5]], 0, 0, 'enteros'],
    'vértice con tres números' => [[[0, 0, 1], [5, 0], [5, 5]], 0, 0, 'enteros'],
    'lados cruzados (moño)' => [[[0, 0], [10, 10], [10, 0], [0, 10]], 0, 0, 'se cruzan'],
    'vértice repetido' => [[[0, 0], [10, 0], [10, 10], [10, 0], [0, 10]], 0, 0, 'se cruzan'],
    'sin superficie' => [[[0, 0], [5, 0], [10, 0]], 0, 0, 'superficie'],
    'fuera del piso' => [[[-3, 0], [5, 0], [5, 5]], 1, 0, 'dentro del piso'],
]);

test('spec 026 FR-008: superficie de la elipse (π · rx · ry) y volumen = superficie × alto', function () {
    expect(round(StorageGeometry::ellipseArea(6, 4), 2))->toBe(75.4)
        ->and(StorageGeometry::volume(96.0, 5))->toBe(480.0);
});

test('spec 026 FR-009: contención de rectángulos y polígonos (base del bloqueo por residuos)', function () {
    $old = ['x' => 0, 'y' => 0, 'w' => 8, 'h' => 12];

    expect(StorageGeometry::rectContains(['x' => 0, 'y' => 0, 'w' => 10, 'h' => 12], $old))->toBeTrue()
        ->and(StorageGeometry::rectContains(['x' => 0, 'y' => 0, 'w' => 7, 'h' => 12], $old))->toBeFalse()
        ->and(StorageGeometry::rectContains(['x' => 1, 'y' => 0, 'w' => 9, 'h' => 12], $old))->toBeFalse();

    $square = [[0, 0], [10, 0], [10, 10], [0, 10]];

    expect(StorageGeometry::polygonContains([[0, 0], [12, 0], [12, 10], [0, 10]], $square))->toBeTrue()
        ->and(StorageGeometry::polygonContains($square, $square))->toBeTrue()
        ->and(StorageGeometry::polygonContains([[0, 0], [10, 0], [10, 8], [0, 10]], $square))->toBeFalse()
        // Muesca: un vértice nuevo entra al cuadrado viejo.
        ->and(StorageGeometry::polygonContains([[0, 0], [10, 0], [5, 5], [10, 10], [0, 10]], $square))->toBeFalse();
});
