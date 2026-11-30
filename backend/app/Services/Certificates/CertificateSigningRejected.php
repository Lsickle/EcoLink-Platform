<?php

namespace App\Services\Certificates;

use App\Exceptions\CodedUnprocessable;
use RuntimeException;

/**
 * Spec 029 (Clarification 14; code-review 5, B4): rechazo de una firma que,
 * además de revertir la transacción, descarta firmas ya guardadas (las que
 * firmaron otro contenido o cuyo trazo falta o fue alterado). Uso interno de
 * `CertificateService::sign()`: se lanza dentro de la transacción y, ya
 * revertida, el servicio descarta `$signatureIds` en otra transacción y
 * responde con `$response`.
 */
final class CertificateSigningRejected extends RuntimeException
{
    /**
     * @param  list<int>  $signatureIds
     */
    public function __construct(
        public readonly CodedUnprocessable $response,
        public readonly array $signatureIds,
        public readonly string $reason,
    ) {
        parent::__construct($response->getMessage());
    }
}
