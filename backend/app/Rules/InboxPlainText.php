<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Spec 023 (FR-005; revisión de seguridad M2, B1 y B2): el título y el
 * cuerpo de un aviso de la bandeja son texto plano que verán todas las
 * organizaciones, así que no pueden servir para phishing ni para engañar
 * con el orden del texto:
 *
 *   - UTF-8 válido (B1: un texto con bytes inválidos es 422, no un 500 de
 *     la base).
 *   - Sin caracteres de control (`\p{Cc}` salvo `\t`, `\n`, `\r`) ni de
 *     dirección (U+202A–U+202E, U+2066–U+2069). El ZWJ (U+200D) sí se
 *     permite (emojis compuestos).
 *   - Sin direcciones web (`http://`, `https://`, `www.`), correos
 *     (`algo@dominio`) ni dominios (`palabra.tld`, con TLD de 2 o más
 *     letras). Los códigos de negocio (`CER-2026-000001`, `SR-23-…`), los
 *     números con puntos (`1.250`) y las abreviaturas (`S.A.S.`) no
 *     coinciden: no tienen un TLD de letras tras el último punto.
 *
 * `violation()` la usan también el servicio al restaurar y los tests.
 */
class InboxPlainText implements ValidationRule
{
    public const ENCODING_MESSAGE = 'El texto tiene caracteres que no son válidos.';

    public const CONTROL_MESSAGE = 'El texto no puede tener caracteres de control ni de dirección.';

    public const LINK_MESSAGE = 'No se permiten direcciones web, correos ni dominios en el texto.';

    private const CONTROL = '/(?![\t\n\r])\p{Cc}|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    private const URL = '/\bhttps?:\/\/|\bwww\./iu';

    private const EMAIL = '/[^\s@{}]+@[^\s@{}]+/u';

    private const DOMAIN = '/(?<![\p{L}\p{N}_-])[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.[a-z]{2,}(?![\p{L}\p{N}_-])/iu';

    public static function violation(string $text): ?string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return self::ENCODING_MESSAGE;
        }

        if (preg_match(self::CONTROL, $text) === 1) {
            return self::CONTROL_MESSAGE;
        }

        foreach ([self::URL, self::EMAIL, self::DOMAIN] as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return self::LINK_MESSAGE;
            }
        }

        return null;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $message = self::violation($value);

        if ($message !== null) {
            $fail($message);
        }
    }
}
