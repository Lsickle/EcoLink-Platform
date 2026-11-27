<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Spec 013 (P5, research R8): consecutivo por organización, tipo de documento
 * y año (`document_sequences`).
 *
 * El UPSERT toma el bloqueo de la fila hasta el commit: dos transacciones
 * concurrentes de la misma organización y año se serializan y nunca reciben
 * el mismo valor; el primer número del año lo resuelve `ON CONFLICT` sin
 * carrera. Si la transacción se revierte, el incremento también: no quedan
 * huecos por errores. Por eso exige estar dentro de una transacción.
 */
final class DocumentSequence
{
    public const MANIFEST_LOAD = 'MANIFEST_LOAD';

    /** Spec 015 (R6): manifiesto de descargue `MDE-{año}-{000001}`, por organización receptora. */
    public const MANIFEST_UNLOAD = 'MANIFEST_UNLOAD';

    /** Spec 019 (R6): conciliación de pesos `CNC-{año}-{000001}`, por organización transportadora. */
    public const CONCILIATION = 'CONCILIATION';

    /** Spec 021 (R7): certificado `CER-{año}-{000001}`, serie GLOBAL con la organización plataforma. */
    public const CERTIFICATE = 'CERTIFICATE';

    /** Spec 025 (R2): tratamiento `TRT-{año}-{000001}`, por organización gestora. */
    public const TREATMENT_EXECUTION = 'TREATMENT_EXECUTION';

    public static function next(int $organizationId, string $code, int $year, ?string $connection = null): int
    {
        $db = DB::connection($connection);

        if ($db->transactionLevel() < 1) {
            throw new LogicException('DocumentSequence::next() debe llamarse dentro de la transacción que crea el documento.');
        }

        $row = $db->selectOne(
            'INSERT INTO document_sequences (organization_id, sequence_code, year, last_value, created_at, updated_at) '
            .'VALUES (?, ?, ?, 1, now(), now()) '
            .'ON CONFLICT (organization_id, sequence_code, year) '
            .'DO UPDATE SET last_value = document_sequences.last_value + 1, updated_at = now() '
            .'RETURNING last_value',
            [$organizationId, $code, $year],
        );

        return (int) $row->last_value;
    }
}
