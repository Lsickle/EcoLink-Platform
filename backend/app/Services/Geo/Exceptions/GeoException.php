<?php

namespace App\Services\Geo\Exceptions;

use RuntimeException;

/**
 * Spec 012b (R1.1, R8): error normalizado de un servicio externo. El mensaje
 * es el que ve el usuario, en español; NUNCA lleva la petición, la respuesta
 * cruda del proveedor ni la clave (FR-021).
 */
abstract class GeoException extends RuntimeException
{
    public const SERVICE_GEOCODER = 'geocoder';

    public const SERVICE_ROUTING = 'routing';

    public function __construct(public readonly string $service, string $message)
    {
        parent::__construct($message);
    }

    /** Código de la API (contracts/api.md). */
    abstract public function apiCode(): string;

    public function httpStatus(): int
    {
        return 503;
    }

    public function retryAfter(): ?int
    {
        return null;
    }

    protected function prefix(): string
    {
        return $this->service === self::SERVICE_GEOCODER ? 'GEOCODER' : 'ROUTING';
    }
}
