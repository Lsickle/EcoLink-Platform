<?php

namespace App\Services\Geo\Data;

/** Spec 012b (R1.1): n puntos -> n-1 tramos, con el proveedor y el perfil que los calcularon. */
final readonly class RouteLegsResult
{
    /** @param  list<RouteLeg>  $legs */
    public function __construct(
        public array $legs,
        public string $provider,
        public string $profile,
    ) {}
}
