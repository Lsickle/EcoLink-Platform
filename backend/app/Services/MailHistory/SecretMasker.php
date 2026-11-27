<?php

namespace App\Services\MailHistory;

/**
 * Spec 024 (research R3; FR-003, SC-002, RN-NOT-157, RTX-006): enmascara los
 * secretos de un texto antes de guardarlo en el historial de correos.
 *
 *   1. Valores exactos (los de `MasksMailHistory::mailSecrets()`), también
 *      codificados en URL (`rawurlencode`/`urlencode`).
 *   2. Filtro genérico (solo cuenta y seguridad): toda URL cuya consulta
 *      lleve `token`, `signature`, `code` o `expires`, y toda secuencia
 *      aislada de exactamente 6 dígitos (códigos OTP).
 */
final class SecretMasker
{
    public const MASK = '••••';

    /** Secretos más cortos no se buscan como valor exacto: taparían texto común. */
    private const MIN_SECRET_LENGTH = 4;

    private const SECRET_URL_PATTERN = '~\bhttps?://[^\s<>"\']*[?&](?:token|signature|code|expires)=[^\s<>"\']*~i';

    private const OTP_PATTERN = '/(?<![\p{L}\p{N}])\d{6}(?![\p{L}\p{N}])/u';

    /**
     * @param  list<string>  $secrets
     */
    public static function mask(string $text, array $secrets = [], bool $generic = true): string
    {
        $variants = collect($secrets)
            ->filter(fn ($secret) => is_string($secret) && mb_strlen($secret) >= self::MIN_SECRET_LENGTH)
            ->flatMap(fn (string $secret) => [$secret, rawurlencode($secret), urlencode($secret), htmlspecialchars($secret, ENT_QUOTES)])
            ->unique()
            ->sortByDesc(fn (string $variant) => strlen($variant))
            ->values()
            ->all();

        if ($variants !== []) {
            $text = str_replace($variants, self::MASK, $text);
        }

        if (! $generic) {
            return $text;
        }

        $text = preg_replace(self::SECRET_URL_PATTERN, self::MASK, $text) ?? $text;

        return preg_replace(self::OTP_PATTERN, self::MASK, $text) ?? $text;
    }
}
