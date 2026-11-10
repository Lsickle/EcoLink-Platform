<?php

namespace App\Services\Geo;

use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\DistanceMatrix;
use App\Services\Geo\Data\RouteLegsResult;
use App\Services\Geo\Exceptions\GeoNotConfigured;

/** Spec 012b (R10): sin `ORS_API_KEY`, km y matriz "no disponible". */
class NullRoutingService implements RoutingService
{
    public function legs(array $points): RouteLegsResult
    {
        throw GeoNotConfigured::routing();
    }

    public function matrix(array $points): DistanceMatrix
    {
        throw GeoNotConfigured::routing();
    }

    public function providerKey(): string
    {
        return 'none';
    }

    public function profileKey(): string
    {
        return 'none';
    }

    public function attribution(): string
    {
        return '';
    }
}
