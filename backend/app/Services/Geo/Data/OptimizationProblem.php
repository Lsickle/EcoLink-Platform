<?php

namespace App\Services\Geo\Data;

/** Spec 012b (R1.4, R9): un vehículo que sale y vuelve a la base, con sus recolecciones. */
final readonly class OptimizationProblem
{
    /**
     * @param  array{0: int, 1: int}|null  $timeWindow  [salida, fin] UNIX
     * @param  list<int>|null  $capacity  [kg, litros], o null si el vehículo no tiene ninguna
     * @param  list<OptimizationShipment>  $shipments
     */
    public function __construct(
        public GeoPoint $start,
        public GeoPoint $end,
        public ?array $timeWindow,
        public ?array $capacity,
        public array $shipments,
    ) {}
}
