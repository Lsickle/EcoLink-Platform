<?php

namespace App\Services\Storage;

/**
 * Spec 026 (research R3; FR-002, FR-003, FR-007, FR-008): geometría de las
 * áreas de almacenamiento. El servidor es la fuente de verdad; la web hace el
 * mismo cálculo para dibujar (`storageGeometry.ts`).
 *
 * Todo en metros enteros. El árbol de cortes de una RECT (`layout`) es:
 *   - una hoja: `{"space_id": 12}` (espacio existente) o `{"key": "tmp-1"}`
 *     (espacio nuevo, solo en el guardado);
 *   - o una división: `{"dir": "V"|"H", "at": 8, "a": nodo, "b": nodo}`, con
 *     `at` absoluto desde la esquina del área; `a` queda a la izquierda (V) o
 *     arriba (H) y `b` a la derecha o abajo. Cada línea deja al menos 1 m a
 *     cada lado dentro de la celda que corta.
 *
 * Los mensajes de error van por campo (`length`, `width`, `layout`,
 * `points`), para el 422 `INVALID_GEOMETRY`.
 */
final class StorageGeometry
{
    /** Límite técnico de cualquier medida o coordenada (m), contra valores absurdos. */
    public const MAX_SIZE_M = 1000;

    /** Límite técnico de espacios por área (SC-004 habla de 50 por piso). */
    public const MAX_SPACES_PER_AREA = 100;

    public const MIN_VERTICES = 3;

    public const MAX_VERTICES = 50;

    private const LEAF_KEY_PATTERN = '/^[A-Za-z0-9_-]{1,40}$/';

    /**
     * Celdas hoja del árbol, en orden (a antes que b). Supone un árbol válido.
     *
     * @return list<array{id: string, space_id: int|null, key: string|null, x: int, y: int, w: int, h: int}>
     */
    public static function leaves(array $layout, int $length, int $width): array
    {
        $cells = [];
        self::collectLeaves($layout, 0, 0, $length, $width, $cells);

        return $cells;
    }

    /** `id:12` o `key:tmp-1`. */
    public static function leafId(array $leaf): string
    {
        return array_key_exists('space_id', $leaf) ? 'id:'.$leaf['space_id'] : 'key:'.$leaf['key'];
    }

    /**
     * Errores de una RECT: medidas y árbol de cortes (FR-003; US1 escenario 6:
     * achicar por debajo de una línea interna indica el mínimo).
     *
     * @return array<string, string>
     */
    public static function rectErrors(mixed $length, mixed $width, mixed $layout): array
    {
        $errors = [];

        if (! self::isMeasure($length)) {
            $errors['length'] = 'El largo debe estar entre 1 y '.self::MAX_SIZE_M.' m, en metros enteros.';
        }

        if (! self::isMeasure($width)) {
            $errors['width'] = 'El ancho debe estar entre 1 y '.self::MAX_SIZE_M.' m, en metros enteros.';
        }

        if ($errors !== []) {
            return $errors;
        }

        $state = ['errors' => [], 'leaves' => [], 'nodes' => 0, 'max' => ['V' => 0, 'H' => 0]];
        self::validateNode($layout, 0, 0, $length, $width, $state);

        if ($state['max']['V'] >= $length) {
            $errors['length'] = 'El largo no puede ser menor que '.($state['max']['V'] + 1).' m por las divisiones internas.';
        }

        if ($state['max']['H'] >= $width) {
            $errors['width'] = 'El ancho no puede ser menor que '.($state['max']['H'] + 1).' m por las divisiones internas.';
        }

        if ($state['errors'] !== []) {
            $errors['layout'] = $state['errors'][0];
        } elseif (count($state['leaves']) > self::MAX_SPACES_PER_AREA) {
            $errors['layout'] = 'El área no puede tener más de '.self::MAX_SPACES_PER_AREA.' espacios.';
        }

        return $errors;
    }

    /**
     * Errores de un polígono (FR-002): 3 a 50 vértices enteros, relativos al
     * origen (`x`, `y`) del área y dentro del piso; con superficie; sin lados
     * que se crucen ni se toquen.
     *
     * @return array<string, string>
     */
    public static function polygonErrors(mixed $points, int $x = 0, int $y = 0): array
    {
        if (! is_array($points) || ! array_is_list($points) || count($points) < self::MIN_VERTICES || count($points) > self::MAX_VERTICES) {
            return ['points' => 'El polígono debe tener entre '.self::MIN_VERTICES.' y '.self::MAX_VERTICES.' vértices.'];
        }

        foreach ($points as $point) {
            if (! is_array($point) || ! array_is_list($point) || count($point) !== 2 || ! is_int($point[0]) || ! is_int($point[1])
                || abs($point[0]) > self::MAX_SIZE_M || abs($point[1]) > self::MAX_SIZE_M) {
                return ['points' => 'Los vértices deben ser pares de números enteros de metros.'];
            }

            if ($x + $point[0] < 0 || $y + $point[1] < 0) {
                return ['points' => 'Todos los vértices deben quedar dentro del piso (coordenadas desde 0).'];
            }
        }

        $count = count($points);

        for ($i = 0; $i < $count; $i++) {
            for ($j = $i + 2; $j < $count; $j++) {
                if ($i === 0 && $j === $count - 1) {
                    continue;
                }

                if (self::segmentsIntersect($points[$i], $points[($i + 1) % $count], $points[$j], $points[($j + 1) % $count])) {
                    return ['points' => 'Hay lados del polígono que se cruzan o se tocan.'];
                }
            }
        }

        if (self::polygonArea($points) <= 0) {
            return ['points' => 'El polígono debe tener superficie.'];
        }

        for ($i = 0; $i < $count; $i++) {
            $previous = $points[($i - 1 + $count) % $count];
            $current = $points[$i];
            $next = $points[($i + 1) % $count];

            if ($current === $next || (self::orientation($previous, $current, $next) === 0
                && ($previous[0] - $current[0]) * ($next[0] - $current[0]) + ($previous[1] - $current[1]) * ($next[1] - $current[1]) > 0)) {
                return ['points' => 'Hay lados del polígono que se cruzan o se tocan.'];
            }
        }

        return [];
    }

    /** @param  list<array{0: int, 1: int}>  $points */
    public static function polygonArea(array $points): float
    {
        $sum = 0;
        $count = count($points);

        for ($i = 0; $i < $count; $i++) {
            [$x1, $y1] = $points[$i];
            [$x2, $y2] = $points[($i + 1) % $count];
            $sum += $x1 * $y2 - $x2 * $y1;
        }

        return abs($sum) / 2;
    }

    public static function ellipseArea(int $radiusX, int $radiusY): float
    {
        return M_PI * $radiusX * $radiusY;
    }

    public static function volume(float $area, int $height): float
    {
        return $area * $height;
    }

    /**
     * @param  array{x: int, y: int, w: int, h: int}  $outer
     * @param  array{x: int, y: int, w: int, h: int}  $inner
     */
    public static function rectContains(array $outer, array $inner): bool
    {
        return $outer['x'] <= $inner['x'] && $outer['y'] <= $inner['y']
            && $outer['x'] + $outer['w'] >= $inner['x'] + $inner['w']
            && $outer['y'] + $outer['h'] >= $inner['y'] + $inner['h'];
    }

    /** @param  array{x: int, y: int, w: int, h: int}  $first @param  array{x: int, y: int, w: int, h: int}  $second */
    public static function rectsOverlap(array $first, array $second): bool
    {
        return $first['x'] < $second['x'] + $second['w'] && $second['x'] < $first['x'] + $first['w']
            && $first['y'] < $second['y'] + $second['h'] && $second['y'] < $first['y'] + $first['h'];
    }

    /**
     * No se usa para FR-009: la revisión de seguridad de la 026 (R3) mostró
     * un polígono válido que la pasa sin contener al viejo, y un espacio con
     * residuos ya no cambia de forma. Se conserva como utilidad.
     *
     * Polígonos simples: `$inner` queda dentro de `$outer` (o igual). Todos los
     * vértices de `$inner` dentro o sobre `$outer`, ningún vértice de `$outer`
     * estrictamente dentro de `$inner` y ningún cruce propio entre lados.
     *
     * @param  list<array{0: int, 1: int}>  $outer
     * @param  list<array{0: int, 1: int}>  $inner
     */
    public static function polygonContains(array $outer, array $inner): bool
    {
        foreach ($inner as $point) {
            if (! self::onBoundary($point, $outer) && ! self::strictlyInside($point, $outer)) {
                return false;
            }
        }

        foreach ($outer as $point) {
            if (! self::onBoundary($point, $inner) && self::strictlyInside($point, $inner)) {
                return false;
            }
        }

        $outerCount = count($outer);
        $innerCount = count($inner);

        for ($i = 0; $i < $outerCount; $i++) {
            for ($j = 0; $j < $innerCount; $j++) {
                if (self::properlyCross($outer[$i], $outer[($i + 1) % $outerCount], $inner[$j], $inner[($j + 1) % $innerCount])) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function isMeasure(mixed $value): bool
    {
        return is_int($value) && $value >= 1 && $value <= self::MAX_SIZE_M;
    }

    /**
     * @param  array{errors: list<string>, leaves: array<string, true>, nodes: int, max: array{V: int, H: int}}  $state
     */
    private static function validateNode(mixed $node, int $x, int $y, int $w, int $h, array &$state): void
    {
        if ($state['errors'] !== []) {
            return;
        }

        if (++$state['nodes'] > 2 * self::MAX_SPACES_PER_AREA + 1) {
            $state['errors'][] = 'El área no puede tener más de '.self::MAX_SPACES_PER_AREA.' espacios.';

            return;
        }

        if (! is_array($node) || array_is_list($node)) {
            $state['errors'][] = 'Cada nodo del árbol debe ser una hoja o una división.';

            return;
        }

        if (! array_key_exists('dir', $node)) {
            self::validateLeaf($node, $state);

            return;
        }

        $keys = array_keys($node);
        sort($keys);

        if ($keys !== ['a', 'at', 'b', 'dir']) {
            $state['errors'][] = 'Cada nodo de división debe tener dir, at, a y b.';

            return;
        }

        if (! in_array($node['dir'], ['V', 'H'], true)) {
            $state['errors'][] = 'La dirección de una línea debe ser V u H.';

            return;
        }

        if (! is_int($node['at'])) {
            $state['errors'][] = 'La posición de una línea debe ser un número entero de metros.';

            return;
        }

        $vertical = $node['dir'] === 'V';
        $at = $node['at'];
        $state['max'][$node['dir']] = max($state['max'][$node['dir']], $at);
        [$start, $size] = $vertical ? [$x, $w] : [$y, $h];

        if ($at < $start + 1 || $at > $start + $size - 1) {
            $state['errors'][] = "La línea a {$at} m debe dejar al menos 1 m a cada lado dentro del espacio que corta.";

            return;
        }

        if ($vertical) {
            self::validateNode($node['a'], $x, $y, $at - $x, $h, $state);
            self::validateNode($node['b'], $at, $y, $x + $w - $at, $h, $state);
        } else {
            self::validateNode($node['a'], $x, $y, $w, $at - $y, $state);
            self::validateNode($node['b'], $x, $at, $w, $y + $h - $at, $state);
        }
    }

    /** @param  array{errors: list<string>, leaves: array<string, true>, nodes: int, max: array{V: int, H: int}}  $state */
    private static function validateLeaf(array $leaf, array &$state): void
    {
        $isSpace = array_keys($leaf) === ['space_id'] && is_int($leaf['space_id']) && $leaf['space_id'] > 0;
        $isNew = array_keys($leaf) === ['key'] && is_string($leaf['key']) && preg_match(self::LEAF_KEY_PATTERN, $leaf['key']) === 1;

        if (! $isSpace && ! $isNew) {
            $state['errors'][] = 'Cada hoja del árbol debe tener un space_id o una key (letras, números, - o _).';

            return;
        }

        $id = self::leafId($leaf);

        if (isset($state['leaves'][$id])) {
            $state['errors'][] = "La hoja {$id} se repite en el árbol.";

            return;
        }

        $state['leaves'][$id] = true;
    }

    /** @param  list<array{id: string, space_id: int|null, key: string|null, x: int, y: int, w: int, h: int}>  $cells */
    private static function collectLeaves(array $node, int $x, int $y, int $w, int $h, array &$cells): void
    {
        if (! array_key_exists('dir', $node)) {
            $cells[] = [
                'id' => self::leafId($node), 'space_id' => $node['space_id'] ?? null, 'key' => $node['key'] ?? null,
                'x' => $x, 'y' => $y, 'w' => $w, 'h' => $h,
            ];

            return;
        }

        $at = $node['at'];

        if ($node['dir'] === 'V') {
            self::collectLeaves($node['a'], $x, $y, $at - $x, $h, $cells);
            self::collectLeaves($node['b'], $at, $y, $x + $w - $at, $h, $cells);
        } else {
            self::collectLeaves($node['a'], $x, $y, $w, $at - $y, $cells);
            self::collectLeaves($node['b'], $x, $at, $w, $y + $h - $at, $cells);
        }
    }

    /** -1, 0 o 1 según el giro de p → q → r. */
    private static function orientation(array $p, array $q, array $r): int
    {
        return (($q[0] - $p[0]) * ($r[1] - $p[1]) - ($q[1] - $p[1]) * ($r[0] - $p[0])) <=> 0;
    }

    private static function onSegment(array $p, array $a, array $b): bool
    {
        return self::orientation($a, $b, $p) === 0
            && min($a[0], $b[0]) <= $p[0] && $p[0] <= max($a[0], $b[0])
            && min($a[1], $b[1]) <= $p[1] && $p[1] <= max($a[1], $b[1]);
    }

    /** Intersección cerrada (incluye tocarse en un punto o superponerse). */
    private static function segmentsIntersect(array $p1, array $p2, array $q1, array $q2): bool
    {
        $o1 = self::orientation($p1, $p2, $q1);
        $o2 = self::orientation($p1, $p2, $q2);
        $o3 = self::orientation($q1, $q2, $p1);
        $o4 = self::orientation($q1, $q2, $p2);

        if ($o1 !== $o2 && $o3 !== $o4) {
            return true;
        }

        return ($o1 === 0 && self::onSegment($q1, $p1, $p2)) || ($o2 === 0 && self::onSegment($q2, $p1, $p2))
            || ($o3 === 0 && self::onSegment($p1, $q1, $q2)) || ($o4 === 0 && self::onSegment($p2, $q1, $q2));
    }

    /** Cruce propio: los segmentos se cortan en un punto interior de ambos. */
    private static function properlyCross(array $p1, array $p2, array $q1, array $q2): bool
    {
        $o1 = self::orientation($p1, $p2, $q1);
        $o2 = self::orientation($p1, $p2, $q2);
        $o3 = self::orientation($q1, $q2, $p1);
        $o4 = self::orientation($q1, $q2, $p2);

        return $o1 * $o2 < 0 && $o3 * $o4 < 0;
    }

    /** @param  list<array{0: int, 1: int}>  $polygon */
    private static function onBoundary(array $point, array $polygon): bool
    {
        $count = count($polygon);

        for ($i = 0; $i < $count; $i++) {
            if (self::onSegment($point, $polygon[$i], $polygon[($i + 1) % $count])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Rayo horizontal (par/impar); supone que el punto no está sobre el borde.
     *
     * @param  list<array{0: int, 1: int}>  $polygon
     */
    private static function strictlyInside(array $point, array $polygon): bool
    {
        [$px, $py] = $point;
        $inside = false;
        $count = count($polygon);

        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            [$xi, $yi] = $polygon[$i];
            [$xj, $yj] = $polygon[$j];

            if (($yi > $py) !== ($yj > $py) && $px < ($xj - $xi) * ($py - $yi) / ($yj - $yi) + $xi) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }
}
