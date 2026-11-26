<?php

namespace App\Services\Certificates;

use App\Models\Certificate;
use App\Models\CertificateVerification;
use Illuminate\Contracts\Encryption\DecryptException;

/**
 * Spec 021 (T036; contracts §9; FR-023 a FR-025; research R9; RN-134,
 * RN-CER-027/028): verificación pública del token del QR.
 *
 *   - El token son 32 bytes en base64url (43 caracteres, sin relleno); otro
 *     formato ni se busca. Se busca por `verification_token_hash =
 *     sha256(token)`, solo entre emitidos: un borrador no tiene token.
 *     Inexistente, mal formado o borrador: el mismo "no encontrado".
 *   - Estado: revocado con una versión emitida vigente del mismo par
 *     (solicitud, gestor) → REPLACED, con el enlace a la verificación de esa
 *     versión (su token descifrado, R9) solo si ya está disponible al
 *     generador (T042 H2; si no, o si no se descifra, T042 H4, sin enlace);
 *     revocado sin ella → REVOKED; vencido
 *     → EXPIRED; si no, VALID. Prueba autenticidad, no la entrega (US4-6): el
 *     estado de entrega al generador no importa.
 *   - Cada consulta queda en `certificate_verifications` con su resultado,
 *     sin IP ni user agent (Clarification 17).
 */
final class CertificateVerificationService
{
    private const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{43}$/';

    /**
     * @return array{certificate: Certificate, status: string, replaced_by_url: ?string}|null
     */
    public static function verify(string $token): ?array
    {
        $certificate = preg_match(self::TOKEN_PATTERN, $token) === 1
            ? Certificate::query()
                ->where('verification_token_hash', hash('sha256', $token))
                ->whereNotNull('issued_at')
                ->with(['generatorOrganization:id,legal_name', 'gestorOrganization:id,legal_name', 'items.waste' => fn ($query) => $query->withTrashed()->select('id', 'name')])
                ->first()
            : null;

        if ($certificate === null) {
            self::record(null, CertificateVerification::RESULT_NOT_FOUND);

            return null;
        }

        $replacement = $certificate->isRevoked() ? self::currentIssuedVersion($certificate) : null;
        $status = match (true) {
            $replacement !== null => CertificateVerification::RESULT_REPLACED,
            $certificate->isRevoked() => CertificateVerification::RESULT_REVOKED,
            $certificate->isExpired() => CertificateVerification::RESULT_EXPIRED,
            default => CertificateVerification::RESULT_VALID,
        };

        self::record($certificate->id, $status);

        return [
            'certificate' => $certificate,
            'status' => $status,
            'replaced_by_url' => self::replacedByUrl($replacement),
        ];
    }

    /**
     * T042 H2 (decisión del usuario 2026-11-25): el enlace a la versión nueva
     * respeta la retención del Subgestor; solo si ya le quedó disponible al
     * generador (`made_available_at`). T042 H4: si su token no se descifra
     * (p. ej. APP_KEY rotada sin `APP_PREVIOUS_KEYS`), se reporta y se
     * responde sin enlace en vez de un 500.
     */
    private static function replacedByUrl(?Certificate $replacement): ?string
    {
        if ($replacement === null || $replacement->made_available_at === null) {
            return null;
        }

        try {
            $token = $replacement->verificationToken();
        } catch (DecryptException $exception) {
            report($exception);

            return null;
        }

        return $token === null ? null : CertificateService::verificationUrl($token);
    }

    /** FR-021: la versión emitida no revocada del mismo par, si existe. */
    private static function currentIssuedVersion(Certificate $certificate): ?Certificate
    {
        return Certificate::query()->current()
            ->where('service_request_id', $certificate->service_request_id)
            ->where('gestor_organization_id', $certificate->gestor_organization_id)
            ->whereNotNull('issued_at')
            ->whereNull('revoked_at')
            ->whereKeyNot($certificate->id)
            ->first();
    }

    private static function record(?int $certificateId, string $result): void
    {
        CertificateVerification::query()->create(['certificate_id' => $certificateId, 'result' => $result]);
    }
}
