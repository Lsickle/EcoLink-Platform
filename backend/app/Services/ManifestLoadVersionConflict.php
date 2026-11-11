<?php

namespace App\Services;

use App\Models\ManifestLoad;
use RuntimeException;

/**
 * Spec 013 (research R3.7): `expected_version` (o el contenido que vio el
 * firmante) no coincide con el manifiesto vigente. Se lanza DENTRO de la
 * transacción (revierte todo) y el controlador responde 409 con el
 * manifiesto vigente, como en las specs 009 a 012.
 */
class ManifestLoadVersionConflict extends RuntimeException
{
    public function __construct(public readonly ManifestLoad $manifestLoad, string $message = 'El manifiesto cambió mientras lo firmaba. Recárguelo e intente de nuevo.')
    {
        parent::__construct($message);
    }
}
