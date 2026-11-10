<?php

namespace App\Services\Geo;

use App\Services\Geo\Concerns\CallsOpenRouteService;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\DistanceMatrix;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\RouteLeg;
use App\Services\Geo\Data\RouteLegsResult;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Log;

/**
 * Spec 012b (R1.2, FR-008, FR-025): rutas por carretera con openrouteservice,
 * perfil de camión (`driving-hgv`) sin peso ni medidas (supuesto de la spec).
 *
 *   - `legs()`: Directions en bloques de hasta `max_waypoints` (50) puntos
 *     solapados en uno; la geometría de toda la ruta se corta por
 *     `way_points` y se guarda por tramo en polyline5 (R5);
 *   - `matrix()` (P9): Matrix, hasta 3.500 celdas por consulta.
 *
 * Al proveedor solo van coordenadas (FR-025).
 */
class OpenRouteServiceRouting implements RoutingService
{
    use CallsOpenRouteService;

    private const MAX_MATRIX_CELLS = 3500;

    private const UNROUTABLE_CODES = [2009, 2010];

    public function legs(array $points): RouteLegsResult
    {
        $points = array_values($points);
        $chunkSize = max(2, (int) config('services.ors.max_waypoints', 50));
        $legs = [];

        for ($offset = 0; $offset < count($points) - 1; $offset += $chunkSize - 1) {
            $chunk = array_slice($points, $offset, $chunkSize);
            $legs = [...$legs, ...$this->directions($chunk, $offset)];
        }

        return new RouteLegsResult($legs, $this->providerKey(), $this->profileKey());
    }

    public function matrix(array $points): DistanceMatrix
    {
        if (count($points) ** 2 > self::MAX_MATRIX_CELLS) {
            throw GeoRequestRejected::tooMany(GeoRequestRejected::TOO_MANY_POINTS, 'La matriz de distancias admite hasta 3.500 celdas por consulta.');
        }

        $response = $this->post('/v2/matrix/'.$this->profileKey(), [
            'locations' => array_map(fn (GeoPoint $point) => $point->toLngLat(), array_values($points)),
            'metrics' => ['distance', 'duration'],
            'units' => 'm',
        ], (int) config('services.ors.directions_timeout', 8));

        $this->assertNotRejected($response, 0);

        $round = fn (array $rows) => array_map(fn (array $row) => array_map(fn ($value) => $value === null ? null : (int) round($value), $row), $rows);

        return new DistanceMatrix($round($response->json('distances') ?? []), $round($response->json('durations') ?? []));
    }

    public function providerKey(): string
    {
        return 'ors';
    }

    public function profileKey(): string
    {
        return (string) config('services.ors.profile', 'driving-hgv');
    }

    public function attribution(): string
    {
        return 'Rutas: © openrouteservice.org by HeiGIT | datos © colaboradores de OpenStreetMap';
    }

    /**
     * @param  list<GeoPoint>  $chunk
     * @return list<RouteLeg>
     */
    private function directions(array $chunk, int $offset): array
    {
        $response = $this->post('/v2/directions/'.$this->profileKey().'/json', [
            'coordinates' => array_map(fn (GeoPoint $point) => $point->toLngLat(), $chunk),
            'units' => 'm',
            'geometry' => true,
            // Verificado en vivo 2026-11-10: con `instructions: false` ORS no devuelve
            // `segments` y no hay km por tramo (R1.2 decía false). Los pasos se ignoran.
            'instructions' => true,
        ], (int) config('services.ors.directions_timeout', 8));

        $this->assertNotRejected($response, $offset);

        $route = $response->json('routes.0');
        $segments = $route['segments'] ?? [];

        if (! is_array($route) || count($segments) !== count($chunk) - 1) {
            Log::warning('openrouteservice devolvió una ruta incompleta.', ['segments' => count($segments), 'expected' => count($chunk) - 1]);

            throw GeoServiceUnavailable::for(GeoException::SERVICE_ROUTING);
        }

        $wayPoints = $route['way_points'] ?? [];
        $geometries = is_string($route['geometry'] ?? null) && count($wayPoints) === count($chunk)
            ? Polyline5::split($route['geometry'], $wayPoints)
            : [];

        return array_map(fn (int $index) => new RouteLeg(
            (int) round($segments[$index]['distance'] ?? 0),
            (int) round($segments[$index]['duration'] ?? 0),
            $geometries[$index] ?? null,
        ), array_keys($segments));
    }

    private function assertNotRejected(Response $response, int $offset): void
    {
        if ($response->successful()) {
            return;
        }

        if (in_array($this->errorCode($response), self::UNROUTABLE_CODES, true)) {
            $index = preg_match('/coordinate (\d+)/', $this->errorMessage($response), $match) === 1 ? $offset + (int) $match[1] : null;

            throw GeoRequestRejected::unroutable($index);
        }

        Log::warning('openrouteservice rechazó la consulta.', ['status' => $response->status(), 'code' => $this->errorCode($response)]);

        throw GeoServiceUnavailable::for(GeoException::SERVICE_ROUTING);
    }
}
