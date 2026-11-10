<?php

namespace App\Services\Geo;

use App\Services\Geo\Concerns\SimulatesFailures;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationResult;
use App\Services\Geo\Exceptions\GeoException;

/**
 * Spec 012b (R1.1, SC-007): optimizador simulado y determinista: recoge por
 * vecino más cercano desde la base y luego entrega, agrupando por planta en
 * el orden en que aparecen. Ignora ventanas y capacidad (la evaluación de la
 * propuesta la hace `RouteOrderSuggester`). `withUnassigned()` simula
 * recolecciones que el optimizador no ubica.
 */
class FakeRouteOptimizer implements RouteOptimizer
{
    use SimulatesFailures;

    /** @var list<OptimizationProblem> */
    public array $problems = [];

    /** @var list<int> */
    private array $unassigned = [];

    /** @param  list<int>  $shipmentIndexes */
    public function withUnassigned(array $shipmentIndexes): static
    {
        $this->unassigned = $shipmentIndexes;

        return $this;
    }

    public function optimize(OptimizationProblem $problem): OptimizationResult
    {
        $this->problems[] = $problem;
        $this->simulateFailure(GeoException::SERVICE_ROUTING);

        $remaining = array_values(array_filter(array_keys($problem->shipments), fn (int $index) => ! in_array($index, $this->unassigned, true)));
        $current = $problem->start;
        $time = $problem->timeWindow[0] ?? 0;
        $steps = [['type' => 'start', 'shipment' => null, 'arrival' => $time]];
        $order = [];
        $distance = 0;
        $duration = 0;

        while ($remaining !== []) {
            usort($remaining, fn (int $a, int $b) => (GeoMath::haversineKm($current, $problem->shipments[$a]->pickup) <=> GeoMath::haversineKm($current, $problem->shipments[$b]->pickup)) ?: $a <=> $b);
            $next = array_shift($remaining);
            $time += $this->travel($current, $problem->shipments[$next]->pickup, $distance, $duration);
            $steps[] = ['type' => 'pickup', 'shipment' => $next, 'arrival' => $time];
            $time += $problem->shipments[$next]->pickupServiceSeconds;
            $current = $problem->shipments[$next]->pickup;
            $order[] = $next;
        }

        $byPlant = [];

        foreach ($order as $index) {
            $delivery = $problem->shipments[$index]->delivery;
            $byPlant[$delivery->latitude.','.$delivery->longitude][] = $index;
        }

        foreach ($byPlant as $indexes) {
            $plant = $problem->shipments[$indexes[0]]->delivery;
            $time += $this->travel($current, $plant, $distance, $duration);

            foreach ($indexes as $index) {
                $steps[] = ['type' => 'delivery', 'shipment' => $index, 'arrival' => $time];
            }

            $time += $problem->shipments[$indexes[0]]->deliverySetupSeconds;
            $current = $plant;
        }

        $time += $this->travel($current, $problem->end, $distance, $duration);
        $steps[] = ['type' => 'end', 'shipment' => null, 'arrival' => $time];

        return new OptimizationResult($steps, array_values($this->unassigned), $distance, $duration);
    }

    public function maxTasks(): int
    {
        return (int) config('services.ors.max_optimization_stops', 50);
    }

    public function providerKey(): string
    {
        return 'fake';
    }

    public function attribution(): string
    {
        return 'Rutas y optimización: proveedor de prueba';
    }

    /**
     * Tiempo de viaje del tramo (mismo cálculo que `FakeRoutingService`) y
     * suma de distancia y duración al resumen, como `routes[].distance` y
     * `routes[].duration` de VROOM.
     */
    private function travel(GeoPoint $from, GeoPoint $to, int &$distance, int &$duration): int
    {
        $km = GeoMath::haversineKm($from, $to) * FakeRoutingService::DETOUR_FACTOR;
        $seconds = (int) round($km / FakeRoutingService::SPEED_KMH * 3600);
        $distance += (int) round($km * 1000);
        $duration += $seconds;

        return $seconds;
    }
}
