<?php

namespace App\Services\Geo\Exceptions;

/** Spec 012b (R3): el candado del throttle global del buscador no se obtuvo a tiempo. */
class GeoServiceBusy extends GeoException
{
    public static function geocoder(): self
    {
        return new self(self::SERVICE_GEOCODER, 'El buscador está ocupado; intente en unos segundos o marque el punto a mano.');
    }

    public function apiCode(): string
    {
        return $this->prefix().'_BUSY';
    }
}
