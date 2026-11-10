<?php

namespace App\Services\Geo;

use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use Illuminate\Support\Facades\Cache;

/**
 * Spec 012b (R1.3): caché obligatoria de resultados (política de Nominatim),
 * por consulta normalizada: 90 días con resultado, 7 sin él. Decora a
 * cualquier proveedor (FR-020). `lastResultFromCache()` alimenta `from_cache`
 * y los `cache_hits` del lote.
 */
class CachedGeocoder implements Geocoder
{
    private const FOUND_TTL_DAYS = 90;

    private const NOT_FOUND_TTL_DAYS = 7;

    private bool $lastFromCache = false;

    public function __construct(private readonly Geocoder $inner) {}

    public function search(GeocodeQuery $query): array
    {
        $key = 'geo:'.$this->inner->providerKey().':'.hash('sha256', $query->normalized());
        $cached = Cache::get($key);

        // Hallazgo web 2026-11-10: una entrada guardada antes de `precision`
        // se vuelve a consultar para no servir una aproximada como exacta.
        if (is_array($cached) && collect($cached)->every(fn ($row) => is_array($row) && array_key_exists('precision', $row))) {
            $this->lastFromCache = true;

            return array_map(fn (array $row) => GeocodeCandidate::fromArray($row), $cached);
        }

        $this->lastFromCache = false;
        $candidates = $this->inner->search($query);

        Cache::put(
            $key,
            array_map(fn (GeocodeCandidate $candidate) => $candidate->toArray(), $candidates),
            now()->addDays($candidates === [] ? self::NOT_FOUND_TTL_DAYS : self::FOUND_TTL_DAYS),
        );

        return $candidates;
    }

    public function lastResultFromCache(): bool
    {
        return $this->lastFromCache;
    }

    public function inner(): Geocoder
    {
        return $this->inner;
    }

    public function providerKey(): string
    {
        return $this->inner->providerKey();
    }

    public function attribution(): string
    {
        return $this->inner->attribution();
    }
}
