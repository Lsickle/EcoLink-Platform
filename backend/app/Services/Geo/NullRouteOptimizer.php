<?php

namespace App\Services\Geo;

use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationResult;
use App\Services\Geo\Exceptions\GeoNotConfigured;

/** Spec 012b (R10): sin `ORS_API_KEY`, "Sugerir orden" no disponible. */
class NullRouteOptimizer implements RouteOptimizer
{
    public function optimize(OptimizationProblem $problem): OptimizationResult
    {
        throw GeoNotConfigured::routing();
    }

    public function maxTasks(): int
    {
        return (int) config('services.ors.max_optimization_stops', 50);
    }

    public function providerKey(): string
    {
        return 'none';
    }

    public function attribution(): string
    {
        return '';
    }
}
