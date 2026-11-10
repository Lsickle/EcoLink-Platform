<?php

namespace App\Services\Geo;

use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Contracts\RoutingService;

/**
 * Spec 012b (R10, contracts "capabilities"): qué servicios externos están
 * disponibles ahora, armado en el backend (el front no adivina):
 *   - sin `ORS_API_KEY` el binding resuelve Null: `NOT_CONFIGURED`;
 *   - con el circuit breaker de cuota abierto: `QUOTA_EXCEEDED`.
 * El mapa (OpenFreeMap) y el buscador (Nominatim) no dependen de la clave.
 */
class GeoCapabilities
{
    public const NOT_CONFIGURED = 'NOT_CONFIGURED';

    public const QUOTA_EXCEEDED = 'QUOTA_EXCEEDED';

    public function __construct(private readonly RoutingService $routing, private readonly RouteOptimizer $optimizer) {}

    /**
     * @return array{routing: bool, routing_reason: string|null, optimization: bool, optimization_reason: string|null}
     */
    public function forRequest(): array
    {
        $routingReason = $this->routingReason();
        $optimizationReason = $this->optimizer instanceof NullRouteOptimizer
            ? self::NOT_CONFIGURED
            : (GeoCircuitBreaker::isOpen($this->optimizer->providerKey(), GeoCircuitBreaker::QUOTA) ? self::QUOTA_EXCEEDED : null);

        return [
            'routing' => $routingReason === null,
            'routing_reason' => $routingReason,
            'optimization' => $optimizationReason === null,
            'optimization_reason' => $optimizationReason,
        ];
    }

    public function routingReason(): ?string
    {
        if ($this->routing instanceof NullRoutingService) {
            return self::NOT_CONFIGURED;
        }

        return GeoCircuitBreaker::isOpen($this->routing->providerKey(), GeoCircuitBreaker::QUOTA) ? self::QUOTA_EXCEEDED : null;
    }
}
