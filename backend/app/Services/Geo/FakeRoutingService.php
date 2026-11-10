<?php

namespace App\Services\Geo;

use App\Services\Geo\Concerns\SimulatesFailures;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\DistanceMatrix;
use App\Services\Geo\Data\RouteLeg;
use App\Services\Geo\Data\RouteLegsResult;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;

/**
 * Spec 012b (R1.1, SC-007): rutas simuladas, deterministas: distancia
 * haversine × 1,3 a 30 km/h y una recta como geometría. Registra las
 * llamadas (`$calls`) para verificar FR-025 y el número de consultas.
 */
class FakeRoutingService implements RoutingService
{
    use SimulatesFailures;

    public const DETOUR_FACTOR = 1.3;

    public const SPEED_KMH = 30;

    /** @var list<list<Data\GeoPoint>> */
    public array $calls = [];

    public function legs(array $points): RouteLegsResult
    {
        $this->calls[] = $points;
        $this->simulateFailure(GeoException::SERVICE_ROUTING);

        $legs = [];

        for ($i = 0; $i < count($points) - 1; $i++) {
            $km = GeoMath::haversineKm($points[$i], $points[$i + 1]) * self::DETOUR_FACTOR;
            $legs[] = new RouteLeg((int) round($km * 1000), (int) round($km / self::SPEED_KMH * 3600), Polyline5::encode([$points[$i], $points[$i + 1]]));
        }

        return new RouteLegsResult($legs, $this->providerKey(), $this->profileKey());
    }

    public function matrix(array $points): DistanceMatrix
    {
        $this->calls[] = $points;
        $this->simulateFailure(GeoException::SERVICE_ROUTING);

        $distances = [];
        $durations = [];

        foreach ($points as $i => $from) {
            foreach ($points as $j => $to) {
                $km = $i === $j ? 0.0 : GeoMath::haversineKm($from, $to) * self::DETOUR_FACTOR;
                $distances[$i][$j] = (int) round($km * 1000);
                $durations[$i][$j] = (int) round($km / self::SPEED_KMH * 3600);
            }
        }

        return new DistanceMatrix($distances, $durations);
    }

    public function providerKey(): string
    {
        return 'fake';
    }

    public function profileKey(): string
    {
        return 'driving-hgv';
    }

    public function attribution(): string
    {
        return 'Rutas: proveedor de prueba';
    }

    protected function onSimulatedFailure(GeoException $exception): void
    {
        if ($exception instanceof GeoQuotaExceeded) {
            GeoCircuitBreaker::open($this->providerKey(), GeoCircuitBreaker::QUOTA, 30);
        }
    }
}
