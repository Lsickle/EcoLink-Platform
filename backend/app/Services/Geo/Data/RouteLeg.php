<?php

namespace App\Services\Geo\Data;

/** Spec 012b (R1.1, R5): un tramo entre dos puntos consecutivos; geometría en polyline5. */
final readonly class RouteLeg
{
    public function __construct(
        public int $distanceMeters,
        public int $durationSeconds,
        public ?string $geometry = null,
    ) {}

    public function km(): float
    {
        return round($this->distanceMeters / 1000, 2);
    }
}
