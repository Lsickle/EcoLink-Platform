<?php

namespace App\Services\Geo\Contracts;

use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationResult;

/** Spec 012b (R1.1, R1.4, FR-020): puerto del optimizador ("Sugerir orden"). */
interface RouteOptimizer
{
    public function optimize(OptimizationProblem $problem): OptimizationResult;

    /** Recolecciones máximas por consulta (FR-018, P8: `ORS_MAX_OPTIMIZATION_STOPS`). */
    public function maxTasks(): int;

    public function providerKey(): string;

    public function attribution(): string;
}
