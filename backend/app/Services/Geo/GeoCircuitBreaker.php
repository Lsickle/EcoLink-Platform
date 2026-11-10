<?php

namespace App\Services\Geo;

use Illuminate\Support\Facades\Cache;

/**
 * Spec 012b (R8): circuit breaker simple por proveedor. Tras un 429 (o la
 * caída del buscador) se responde enseguida sin llamar, para no seguir
 * gastando cuota ni esperando:
 *   - `geo:{proveedor}:quota_exceeded` (30 min, rutas);
 *   - `geo:{proveedor}:unavailable` (10 min, buscador).
 */
final class GeoCircuitBreaker
{
    public const QUOTA = 'quota_exceeded';

    public const UNAVAILABLE = 'unavailable';

    public static function open(string $provider, string $kind, int $minutes): void
    {
        Cache::put(self::key($provider, $kind), now()->addMinutes($minutes)->getTimestamp(), now()->addMinutes($minutes));
    }

    public static function isOpen(string $provider, string $kind): bool
    {
        return Cache::has(self::key($provider, $kind));
    }

    /** Segundos hasta que se cierra, o null si está cerrado. */
    public static function retryAfter(string $provider, string $kind): ?int
    {
        $until = Cache::get(self::key($provider, $kind));

        return $until === null ? null : max(1, (int) $until - now()->getTimestamp());
    }

    public static function key(string $provider, string $kind): string
    {
        return "geo:{$provider}:{$kind}";
    }
}
