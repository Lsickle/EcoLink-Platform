<?php

namespace App\Services\Geo\Data;

/**
 * Spec 012b (R1.1): punto en grados decimales. Los adaptadores invierten a
 * `[lng, lat]` cuando el proveedor lo pide; la API propia siempre usa
 * `latitude`/`longitude` con nombre.
 */
final readonly class GeoPoint
{
    public function __construct(public float $latitude, public float $longitude) {}

    /** @return array{0: float, 1: float} */
    public function toLngLat(): array
    {
        return [$this->longitude, $this->latitude];
    }

    /** @return array{latitude: float, longitude: float} */
    public function toArray(): array
    {
        return ['latitude' => $this->latitude, 'longitude' => $this->longitude];
    }
}
