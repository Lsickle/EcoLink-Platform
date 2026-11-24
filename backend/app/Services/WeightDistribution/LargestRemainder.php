<?php

namespace App\Services\WeightDistribution;

use InvalidArgumentException;

/**
 * Spec 020 (research R5, FR-006): reparto de un total en kg entre llaves, en
 * proporción a sus pesos, en gramos enteros con bcmath y por el método del
 * mayor resto: la suma de las partes es exactamente el total, al gramo.
 * Extraído de `UnloadReceptionService::splitDeclared` (spec 015), que lo usa.
 *
 *   - Los pesos nulos o 0 reciben 0.
 *   - Si todos los pesos son nulos o 0, partes iguales (FR-006).
 *   - Los gramos que sobran van a los mayores restos; el desempate es estable
 *     por llave (ascendente), no por el orden de entrada.
 *   - La salida conserva el orden de entrada de las llaves.
 */
final class LargestRemainder
{
    /**
     * @template TKey of array-key
     *
     * @param  string  $totalKg  total en kg, no negativo, hasta 3 decimales
     * @param  array<TKey, string|null>  $weightsByKey  peso de cada llave en kg (null = sin peso)
     * @return array<TKey, string> parte de cada llave en kg, con 3 decimales
     */
    public static function split(string $totalKg, array $weightsByKey): array
    {
        if (bccomp($totalKg, '0', 3) === -1) {
            throw new InvalidArgumentException("El total a repartir no puede ser negativo: {$totalKg}.");
        }

        if ($weightsByKey === []) {
            return [];
        }

        $target = self::grams($totalKg);
        $weights = [];

        foreach ($weightsByKey as $key => $weight) {
            $grams = $weight === null ? '0' : self::grams($weight);
            $weights[$key] = bccomp($grams, '0', 0) === 1 ? $grams : '0';
        }

        $sum = array_reduce($weights, fn (string $carry, string $grams) => bcadd($carry, $grams, 0), '0');

        if (bccomp($sum, '0', 0) === 0) {
            $weights = array_map(fn () => '1', $weights);
            $sum = (string) count($weights);
        }

        $shares = [];
        $assigned = '0';

        foreach ($weights as $key => $grams) {
            $numerator = bcmul($target, $grams, 0);
            $shares[$key] = ['grams' => bcdiv($numerator, $sum, 0), 'remainder' => bcmod($numerator, $sum, 0), 'weighted' => $grams !== '0'];
            $assigned = bcadd($assigned, $shares[$key]['grams'], 0);
        }

        $left = (int) bcsub($target, $assigned, 0);
        $order = array_keys(array_filter($shares, fn (array $share) => $share['weighted']));
        usort($order, fn (int|string $a, int|string $b) => bccomp($shares[$b]['remainder'], $shares[$a]['remainder'], 0) ?: $a <=> $b);

        foreach (array_slice($order, 0, max(0, $left)) as $key) {
            $shares[$key]['grams'] = bcadd($shares[$key]['grams'], '1', 0);
        }

        return array_map(fn (array $share) => bcdiv($share['grams'], '1000', 3), $shares);
    }

    private static function grams(string $kg): string
    {
        return bcmul($kg, '1000', 0);
    }
}
