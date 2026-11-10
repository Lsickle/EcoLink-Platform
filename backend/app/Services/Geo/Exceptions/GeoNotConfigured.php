<?php

namespace App\Services\Geo\Exceptions;

/** Spec 012b (R10): sin `ORS_API_KEY`. */
class GeoNotConfigured extends GeoException
{
    public static function routing(): self
    {
        return new self(self::SERVICE_ROUTING, 'El cálculo de km y Sugerir orden no están disponibles (servicio sin configurar).');
    }

    public function apiCode(): string
    {
        return $this->prefix().'_NOT_CONFIGURED';
    }
}
