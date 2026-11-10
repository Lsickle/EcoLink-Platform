<?php

namespace App\Services\Geo\Data;

/**
 * Spec 012b (R1.4): resultado neutral del optimizador. `steps` en orden, con
 * `shipment` = índice 0-based en `OptimizationProblem::$shipments`.
 */
final readonly class OptimizationResult
{
    /**
     * @param  list<array{type: string, shipment: int|null, arrival: int|null}>  $steps  type = start | pickup | delivery | end
     * @param  list<int>  $unassigned  índices de shipments no asignados
     */
    public function __construct(
        public array $steps,
        public array $unassigned,
        public ?int $distanceMeters = null,
        public ?int $durationSeconds = null,
    ) {}
}
