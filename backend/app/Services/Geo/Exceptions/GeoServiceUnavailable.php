<?php

namespace App\Services\Geo\Exceptions;

/** Spec 012b (R8): timeout, conexión o 5xx. */
class GeoServiceUnavailable extends GeoException
{
    public static function for(string $service): self
    {
        return new self($service, $service === self::SERVICE_GEOCODER
            ? 'El buscador de direcciones no responde. Intente más tarde o marque el punto a mano.'
            : 'El servicio de rutas no responde. Intente más tarde; puede seguir trabajando.');
    }

    public function apiCode(): string
    {
        return $this->prefix().'_UNAVAILABLE';
    }
}
