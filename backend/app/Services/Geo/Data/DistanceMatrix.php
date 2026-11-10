<?php

namespace App\Services\Geo\Data;

/** Spec 012b (P9): matriz n×n de distancias (m) y duraciones (s). */
final readonly class DistanceMatrix
{
    /**
     * @param  list<list<int|null>>  $distances
     * @param  list<list<int|null>>  $durations
     */
    public function __construct(public array $distances, public array $durations) {}
}
