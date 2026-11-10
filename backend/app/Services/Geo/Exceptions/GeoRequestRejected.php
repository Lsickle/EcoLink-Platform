<?php

namespace App\Services\Geo\Exceptions;

/**
 * Spec 012b (R8): el proveedor rechazó la entrada. `reason`:
 *   - `UNROUTABLE_POINT`: un punto fuera de la red vial (ORS 2009/2010), con
 *     su índice en la lista enviada;
 *   - `TOO_MANY_STOPS` / `TOO_MANY_POINTS`: tamaño fuera del límite.
 */
class GeoRequestRejected extends GeoException
{
    public const UNROUTABLE_POINT = 'UNROUTABLE_POINT';

    public const TOO_MANY_STOPS = 'TOO_MANY_STOPS';

    public const TOO_MANY_POINTS = 'TOO_MANY_POINTS';

    public function __construct(string $service, string $message, public readonly string $reason, public readonly ?int $pointIndex = null)
    {
        parent::__construct($service, $message);
    }

    public static function unroutable(?int $pointIndex): self
    {
        return new self(self::SERVICE_ROUTING, 'No se encontró una vía cerca de uno de los puntos; revise su ubicación.', self::UNROUTABLE_POINT, $pointIndex);
    }

    public static function tooMany(string $reason, string $message): self
    {
        return new self(self::SERVICE_ROUTING, $message, $reason);
    }

    public function apiCode(): string
    {
        return $this->reason;
    }

    public function httpStatus(): int
    {
        return 422;
    }
}
