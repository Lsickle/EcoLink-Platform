<?php

namespace App\Services\Geo\Contracts;

use App\Services\Geo\Data\DistanceMatrix;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\RouteLegsResult;

/** Spec 012b (R1.1, FR-020): puerto del servicio de rutas por carretera. */
interface RoutingService
{
    /**
     * Tramos consecutivos de una ruta ordenada (n puntos -> n-1 tramos).
     *
     * @param  list<GeoPoint>  $points
     */
    public function legs(array $points): RouteLegsResult;

    /**
     * Matriz de distancias y duraciones (P9).
     *
     * @param  list<GeoPoint>  $points
     */
    public function matrix(array $points): DistanceMatrix;

    public function providerKey(): string;

    public function profileKey(): string;

    public function attribution(): string;
}
