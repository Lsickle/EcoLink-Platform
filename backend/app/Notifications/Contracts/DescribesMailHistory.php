<?php

namespace App\Notifications\Contracts;

/**
 * Spec 024 (FR-001, research R3 y R4): datos que solo conoce el punto de
 * envío y que el historial de correos no puede deducir del mensaje.
 *
 *   - `mailHistoryOrganizationId()`: organización de un destinatario por
 *     dirección (sin usuario), p. ej. el Generador del encargado que firmó un
 *     manifiesto. NULL si no se conoce.
 *   - `mailHistoryFileIds()`: filas de `files` que pueden ser los adjuntos;
 *     el historial guarda el `file_id` del que coincida por SHA-256 para poder
 *     re-adjuntarlo en un reenvío.
 */
interface DescribesMailHistory
{
    public function mailHistoryOrganizationId(string $address): ?int;

    /**
     * @return list<int>
     */
    public function mailHistoryFileIds(): array;
}
