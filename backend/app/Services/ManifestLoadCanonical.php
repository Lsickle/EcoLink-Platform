<?php

namespace App\Services;

use App\Models\ManifestLoadSignature;
use App\Models\User;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * Spec 013 (research R1.4–R1.5): JSON canónico y las dos huellas del
 * manifiesto de cargue.
 *
 *   - `content_hash` = SHA-256 de la instantánea (`content_snapshot`). Cada
 *     firma guarda el que vio (`signed_content_hash`).
 *   - `document_hash` = SHA-256 de `{content_hash, signatures[]}`, con las
 *     firmas ordenadas por rol (encargado y conductor). Es la "Huella del
 *     documento" impresa en el PDF. Incluye `capture_mode` y, si la firma es
 *     remota, el nombre del usuario que la registró (P9).
 *
 * Canónico: claves ordenadas de forma recursiva (las listas conservan su
 * orden), `JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`, decimales como
 * cadena con 3 decimales, fechas en UTC `Y-m-d\TH:i:s\Z` y `null` explícito.
 * Los vectores de `tests/Unit/ManifestCanonicalTest.php` fijan el formato.
 */
final class ManifestLoadCanonical
{
    public static function canonicalJson(mixed $value): string
    {
        return json_encode(self::normalize($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    public static function contentHash(array $snapshot): string
    {
        return hash('sha256', self::canonicalJson($snapshot));
    }

    /**
     * @param  list<array<string, mixed>>  $signatures  ver `signaturePayload()`
     */
    public static function documentHash(string $contentHash, array $signatures): string
    {
        usort($signatures, fn (array $a, array $b) => array_search($a['role'], ManifestLoadSignature::ROLES, true) <=> array_search($b['role'], ManifestLoadSignature::ROLES, true));

        return hash('sha256', self::canonicalJson(['content_hash' => $contentHash, 'signatures' => array_values($signatures)]));
    }

    /**
     * Lo que de cada firma entra en `document_hash` (R1.4).
     *
     * @return array<string, mixed>
     */
    public static function signaturePayload(ManifestLoadSignature $signature): array
    {
        $remote = $signature->capture_mode === ManifestLoadSignature::CAPTURE_REMOTE;

        $payload = [
            'role' => $signature->signer_role,
            'signer_name' => $signature->signer_name,
            'signer_document_type' => $signature->signer_document_type,
            'signer_document_number' => $signature->signer_document_number,
            'registered_contact' => (bool) $signature->is_registered_contact,
            'signed_at' => self::utc($signature->signed_at),
            'image_sha256' => $signature->signature_sha256,
            'capture_mode' => $signature->capture_mode,
            'remote_recorded_by' => $remote ? self::userName($signature->recordedBy) : null,
        ];

        // Spec 014 (T067): la calidad del firmante del transportador en sitio
        // entra en la huella. Solo si existe: las firmas anteriores (sin
        // calidad) conservan exactamente el JSON con el que se calculó su
        // `document_hash` (vectores de `ManifestCanonicalTest`).
        if ($signature->signer_capacity !== null) {
            $payload['signer_capacity'] = $signature->signer_capacity;
        }

        return $payload;
    }

    /** Nombre visible de un usuario: su persona o, si no tiene, su usuario. */
    public static function userName(?User $user): ?string
    {
        if ($user === null) {
            return null;
        }

        $user->loadMissing('person:id,full_name');

        return $user->person?->full_name ?: $user->username;
    }

    public static function quantity(mixed $value): ?string
    {
        return $value === null ? null : number_format((float) $value, 3, '.', '');
    }

    public static function utc(?DateTimeInterface $date): ?string
    {
        return $date === null ? null : Carbon::instance($date)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    private static function normalize(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return self::utc($value);
        }

        if (is_float($value)) {
            return self::quantity($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        $normalized = array_map(fn (mixed $item) => self::normalize($item), $value);

        // Un objeto vacío sigue siendo objeto en el JSON canónico.
        return $normalized === [] && ! array_is_list($value) ? (object) [] : $normalized;
    }
}
