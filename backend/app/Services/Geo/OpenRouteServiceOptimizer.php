<?php

namespace App\Services\Geo;

use App\Services\Geo\Concerns\CallsOpenRouteService;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationResult;
use App\Services\Geo\Data\OptimizationShipment;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use Illuminate\Support\Facades\Log;

/**
 * Spec 012b (R1.4, R9, FR-016, FR-025): "Sugerir orden" con la optimización
 * de openrouteservice (VROOM). Cada recolección es un `shipment` (recogida en
 * la sede, entrega en la planta de su descargue); capacidad [kg, litros].
 *
 * FR-025: los `id` son índices locales 1..n de la consulta (no ids de la
 * base) y no se envía `description`: solo coordenadas, tiempos y cantidades.
 */
class OpenRouteServiceOptimizer implements RouteOptimizer
{
    use CallsOpenRouteService;

    public function optimize(OptimizationProblem $problem): OptimizationResult
    {
        if (count($problem->shipments) > $this->maxTasks()) {
            throw $this->tooManyStops();
        }

        $vehicle = array_filter([
            'id' => 1,
            'profile' => (string) config('services.ors.profile', 'driving-hgv'),
            'start' => $problem->start->toLngLat(),
            'end' => $problem->end->toLngLat(),
            'time_window' => $problem->timeWindow,
            'capacity' => $problem->capacity,
        ], fn ($value) => $value !== null);

        $shipments = array_map(fn (OptimizationShipment $shipment, int $index) => array_filter([
            'id' => $index + 1,
            'amount' => $problem->capacity === null ? null : $shipment->amount,
            'pickup' => array_filter([
                'id' => $index + 1,
                'location' => $shipment->pickup->toLngLat(),
                'service' => $shipment->pickupServiceSeconds,
                'time_windows' => $shipment->pickupTimeWindows === [] ? null : $shipment->pickupTimeWindows,
            ], fn ($value) => $value !== null),
            'delivery' => [
                'id' => $index + 1,
                'location' => $shipment->delivery->toLngLat(),
                'setup' => $shipment->deliverySetupSeconds,
                'service' => 0,
            ],
        ], fn ($value) => $value !== null), $problem->shipments, array_keys($problem->shipments));

        $response = $this->post('/optimization', [
            'vehicles' => [$vehicle],
            'shipments' => $shipments,
            'options' => ['g' => true],
        ], (int) config('services.ors.optimization_timeout', 12), 'services.ors.optimization_base_url');

        if (! $response->successful()) {
            $message = strtolower($this->errorMessage($response));

            if ($response->status() === 413 || str_contains($message, 'limit') || str_contains($message, 'maximum') || str_contains($message, 'exceed')) {
                throw $this->tooManyStops();
            }

            if (in_array($this->errorCode($response), [2009, 2010], true) || str_contains($message, 'routable')) {
                throw GeoRequestRejected::unroutable(null);
            }

            Log::warning('openrouteservice rechazó la optimización.', ['status' => $response->status()]);

            throw GeoServiceUnavailable::for(GeoException::SERVICE_ROUTING);
        }

        $route = $response->json('routes.0') ?? ['steps' => []];
        $steps = array_map(fn (array $step) => [
            'type' => (string) ($step['type'] ?? ''),
            'shipment' => in_array($step['type'] ?? null, ['pickup', 'delivery'], true) ? ((int) $step['id']) - 1 : null,
            'arrival' => isset($step['arrival']) ? (int) $step['arrival'] : null,
        ], $route['steps'] ?? []);

        $unassigned = collect($response->json('unassigned') ?? [])
            ->map(fn (array $row) => ((int) $row['id']) - 1)
            ->unique()
            ->values()
            ->all();

        return new OptimizationResult(
            $steps,
            $unassigned,
            isset($route['distance']) ? (int) $route['distance'] : null,
            isset($route['duration']) ? (int) $route['duration'] : null,
        );
    }

    public function maxTasks(): int
    {
        return (int) config('services.ors.max_optimization_stops', 50);
    }

    public function providerKey(): string
    {
        return 'ors';
    }

    public function attribution(): string
    {
        return 'Rutas y optimización: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap';
    }

    private function tooManyStops(): GeoRequestRejected
    {
        return GeoRequestRejected::tooMany(GeoRequestRejected::TOO_MANY_STOPS, "Sugerir orden admite hasta {$this->maxTasks()} recolecciones con ubicación.");
    }
}
