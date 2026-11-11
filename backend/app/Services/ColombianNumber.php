<?php

namespace App\Services;

/**
 * Spec 013 (prueba en el navegador): números para leer en Colombia, con
 * miles "." y decimal ",", sin ceros sobrantes (24 -> "24", 24.5 -> "24,5",
 * 1234.125 -> "1.234,125", 0.25 -> "0,25"). Solo presentación: la instantánea
 * canónica y las huellas siguen con "120.000" (`ManifestLoadCanonical`).
 */
final class ColombianNumber
{
    public static function format(mixed $value, int $maxDecimals = 3): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $fixed = number_format((float) $value, $maxDecimals, '.', '');
        [$integer, $decimals] = array_pad(explode('.', $fixed), 2, '');
        $negative = str_starts_with($integer, '-');
        $integer = ltrim($integer, '-');
        $grouped = number_format((int) $integer, 0, ',', '.');
        $decimals = rtrim($decimals, '0');
        $result = ($negative && ($integer !== '0' || $decimals !== '') ? '-' : '').$grouped;

        return $decimals === '' ? $result : "{$result},{$decimals}";
    }
}
