<?php

namespace App\Services;

use Database\Seeders\PlatformOrganizationSeeder;

/**
 * Normalización de la identificación de organizaciones (spec
 * 002-normalizacion-nit; hallazgo #11 de especialista-seguridad, 2026-11-03).
 * `tax_id` se comparaba tal como se escribía, así que `900111222`,
 * `900.111.222` y `900111222-7` eran organizaciones distintas y burlaban
 * RN-002 (unicidad por número + tipo). Aquí vive la ÚNICA regla, usada por el
 * alta de organizaciones, la carga masiva y la migración de datos. Su gemelo
 * en el frontend es `frontend/packages/app/features/admin/taxId.ts`, con los
 * mismos vectores de prueba y mensajes.
 *
 * - NIT: se guarda solo el número base. El dígito de verificación solo se
 *   reconoce tras un guion (sin guion, `9001234568` podría ser el NIT de 10
 *   dígitos de una persona natural) y se comprueba con el algoritmo de la DIAN.
 * - CC y CE: solo dígitos.
 * - Pasaporte y Tax ID: mayúsculas, sin espacios, guiones conservados.
 */
class TaxIdNormalizer
{
    /** Catálogo de tipos (mismo que `OrganizationController::TAX_ID_TYPES`). */
    public const TYPES = ['NIT', 'CC', 'CE', 'Pasaporte', 'Tax ID'];

    /** Pesos de la DIAN, aplicados de derecha a izquierda sobre el número base. */
    private const CHECK_DIGIT_WEIGHTS = [3, 7, 13, 17, 19, 23, 29, 37, 41, 43, 47, 53, 59, 67, 71];

    private const NIT_FORMAT_ERROR = 'El NIT solo puede contener dígitos, puntos, espacios y un guion antes del dígito de verificación.';

    private const NIT_LENGTH_ERROR = 'El NIT debe tener entre 2 y 15 dígitos.';

    private const CHECK_DIGIT_ERROR = 'El dígito de verificación no corresponde a este NIT.';

    private const ALPHANUMERIC_ERROR = 'La identificación solo puede contener letras, números y guiones (hasta 30 caracteres).';

    private const RESERVED_ERROR = 'Esta identificación está reservada.';

    private const CEDULA_ERRORS = [
        'CC' => 'La cédula solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.',
        'CE' => 'La cédula de extranjería solo puede contener hasta 10 dígitos, con puntos o espacios opcionales.',
    ];

    /**
     * El valor a guardar, o `null` si no es válido para su tipo. Un tipo
     * desconocido se devuelve sin cambios (solo recortado): lo rechaza la
     * validación del tipo, no esta regla.
     *
     * `$verifyCheckDigit = false` solo para la migración de datos existentes
     * (decisión del usuario, 2026-11-03: no se valida el dígito ya guardado).
     */
    public static function normalize(string $type, string $raw, bool $verifyCheckDigit = true): ?string
    {
        return self::evaluate($type, $raw, $verifyCheckDigit)['value'];
    }

    /** Por qué el valor no es válido para su tipo, o `null` si lo es. */
    public static function errorFor(string $type, string $raw): ?string
    {
        return self::evaluate($type, $raw, true)['error'];
    }

    public static function checkDigit(string $nitBase): int
    {
        $sum = 0;
        foreach (array_reverse(str_split($nitBase)) as $index => $digit) {
            $sum += (int) $digit * self::CHECK_DIGIT_WEIGHTS[$index];
        }

        $remainder = $sum % 11;

        return $remainder < 2 ? $remainder : 11 - $remainder;
    }

    /**
     * Si un NIT ya normalizado de 10 dígitos termina en el dígito de
     * verificación de sus primeros 9, devuelve esos 9: puede ser ese NIT con
     * el dígito pegado (`9001112227` = `900111222-7`). Hallazgo B
     * (especialista-seguridad, 2026-11-03). Quien llama decide qué hacer;
     * por decisión del usuario, se rechaza solo si esos 9 ya existen, para no
     * bloquear el NIT de 10 dígitos de una persona natural.
     */
    public static function attachedCheckDigitBase(string $type, string $normalized): ?string
    {
        if ($type !== 'NIT' || preg_match('/^\d{10}$/', $normalized) !== 1) {
            return null;
        }

        $base = substr($normalized, 0, 9);

        return self::checkDigit($base) === (int) $normalized[9] ? $base : null;
    }

    /**
     * Una búsqueda escrita como NIT o cédula (`900.123.456-8`, `900 123 456`)
     * convertida al valor guardado, o `null` si no lo parece.
     */
    public static function searchKey(string $search): ?string
    {
        if (preg_match('/^([\d.\s]*\d[\d.\s]*)(?:-\s*\d)?$/', trim($search), $matches) !== 1) {
            return null;
        }

        return preg_replace('/[.\s]/', '', $matches[1]);
    }

    /**
     * @return array{value: ?string, error: ?string}
     */
    private static function evaluate(string $type, string $raw, bool $verifyCheckDigit): array
    {
        if (strtoupper(preg_replace('/\s/', '', $raw)) === PlatformOrganizationSeeder::PLATFORM_TAX_ID) {
            return ['value' => null, 'error' => self::RESERVED_ERROR];
        }

        // Los ceros a la izquierda se quitan en NIT, CC y CE (hallazgo A,
        // especialista-seguridad, 2026-11-03): `0900123456` era otro valor que
        // `900123456`, y el 0 ni siquiera altera el dígito de verificación.
        return match ($type) {
            'NIT' => self::evaluateNit($raw, $verifyCheckDigit),
            'CC', 'CE' => preg_match('/^\d{1,10}$/', $digits = preg_replace('/[.\s]/', '', $raw)) === 1 && ltrim($digits, '0') !== ''
                ? ['value' => ltrim($digits, '0'), 'error' => null]
                : ['value' => null, 'error' => self::CEDULA_ERRORS[$type]],
            'Pasaporte', 'Tax ID' => preg_match('/^(?=.*[A-Z0-9])[A-Z0-9-]{1,30}$/', $value = strtoupper(preg_replace('/\s/', '', $raw))) === 1
                ? ['value' => $value, 'error' => null]
                : ['value' => null, 'error' => self::ALPHANUMERIC_ERROR],
            default => ['value' => trim($raw), 'error' => null],
        };
    }

    /**
     * @return array{value: ?string, error: ?string}
     */
    private static function evaluateNit(string $raw, bool $verifyCheckDigit): array
    {
        if (preg_match('/^(\d+)(?:-(\d))?$/', preg_replace('/[.\s]/', '', $raw), $matches) !== 1) {
            return ['value' => null, 'error' => self::NIT_FORMAT_ERROR];
        }

        $base = ltrim($matches[1], '0');

        if (strlen($base) < 2 || strlen($base) > 15) {
            return ['value' => null, 'error' => self::NIT_LENGTH_ERROR];
        }

        if ($verifyCheckDigit && isset($matches[2]) && (int) $matches[2] !== self::checkDigit($base)) {
            return ['value' => null, 'error' => self::CHECK_DIGIT_ERROR];
        }

        return ['value' => $base, 'error' => null];
    }
}
