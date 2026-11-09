<?php

namespace App\Services;

use App\Models\TransportRoute;
use RuntimeException;

/**
 * Spec 012 (FR-026, research R8): `expected_version` no coincide con la
 * versión vigente del recorrido. Se lanza DENTRO de la transacción (revierte
 * todo) y el controlador responde 409 con la versión vigente.
 */
class CollectionRouteVersionConflict extends RuntimeException
{
    public function __construct(public readonly TransportRoute $route)
    {
        parent::__construct('El recorrido cambió mientras lo editaba. Recárguelo e intente de nuevo.');
    }
}
