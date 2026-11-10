<?php

namespace App\Services\Geo;

use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Spec 012b (R1.3, R3, FR-023, FR-025): adaptador de Nominatim (OSMF).
 *
 *   - solo `q = dirección, municipio, departamento, Colombia` y el correo de
 *     contacto de EcoLink; nunca nombres (FR-025);
 *   - User-Agent propio que identifica la aplicación y su responsable;
 *   - toda consulta pasa por el throttle global de 1 por segundo (R3);
 *   - tras un 429 o un 503, circuit breaker de 10 min (R8).
 */
class NominatimGeocoder implements Geocoder
{
    private const BREAKER_MINUTES = 10;

    /** `addresstype` o `type` de Nominatim -> precisión (hallazgo web 2026-11-10). */
    private const PRECISION_BY_TYPE = [
        'house' => GeocodeCandidate::PRECISION_ADDRESS,
        'house_number' => GeocodeCandidate::PRECISION_ADDRESS,
        'building' => GeocodeCandidate::PRECISION_ADDRESS,
        'apartments' => GeocodeCandidate::PRECISION_ADDRESS,
        'road' => GeocodeCandidate::PRECISION_STREET,
        'street' => GeocodeCandidate::PRECISION_STREET,
        'neighbourhood' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'suburb' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'quarter' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'city_block' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'city_district' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'district' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'borough' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'hamlet' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'isolated_dwelling' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'locality' => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
        'city' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'town' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'village' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'municipality' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'county' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'state' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'region' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'province' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'country' => GeocodeCandidate::PRECISION_MUNICIPALITY,
        'administrative' => GeocodeCandidate::PRECISION_MUNICIPALITY,
    ];

    public function __construct(private readonly GeocoderThrottle $throttle) {}

    public function search(GeocodeQuery $query): array
    {
        if (GeoCircuitBreaker::isOpen($this->providerKey(), GeoCircuitBreaker::UNAVAILABLE)) {
            throw GeoServiceUnavailable::for(GeoException::SERVICE_GEOCODER);
        }

        $email = (string) config('services.nominatim.email');
        $userAgent = trim(config('services.nominatim.user_agent', 'EcoLink360/1.0').($email !== '' ? " (+{$email})" : ''));
        $params = array_filter([
            'q' => $query->toQueryString(),
            'countrycodes' => 'co',
            'format' => 'jsonv2',
            'limit' => 5,
            'addressdetails' => 0,
            'email' => $email !== '' ? $email : null,
        ], fn ($value) => $value !== null);

        try {
            $response = $this->throttle->run(fn () => Http::withHeaders(['User-Agent' => $userAgent])
                ->timeout((int) config('services.nominatim.timeout', 5))
                ->connectTimeout(3)
                ->acceptJson()
                ->get(rtrim((string) config('services.nominatim.base_url'), '/').'/search', $params));
        } catch (ConnectionException) {
            Log::warning('Nominatim no respondió (timeout o conexión).');

            throw GeoServiceUnavailable::for(GeoException::SERVICE_GEOCODER);
        }

        if ($response->status() === 429) {
            GeoCircuitBreaker::open($this->providerKey(), GeoCircuitBreaker::UNAVAILABLE, self::BREAKER_MINUTES);
            Log::warning('Nominatim respondió 429 (límite de uso).');

            throw GeoQuotaExceeded::for(GeoException::SERVICE_GEOCODER, self::BREAKER_MINUTES * 60);
        }

        if ($response->failed()) {
            if ($response->status() === 503) {
                GeoCircuitBreaker::open($this->providerKey(), GeoCircuitBreaker::UNAVAILABLE, self::BREAKER_MINUTES);
            }

            Log::warning('Nominatim respondió con error.', ['status' => $response->status()]);

            throw GeoServiceUnavailable::for(GeoException::SERVICE_GEOCODER);
        }

        return collect($response->json() ?? [])
            ->filter(fn ($row) => is_array($row) && isset($row['lat'], $row['lon']))
            ->map(fn (array $row) => new GeocodeCandidate(
                (float) $row['lat'],
                (float) $row['lon'],
                Str::limit((string) ($row['display_name'] ?? ''), 160),
                isset($row['importance']) ? (float) $row['importance'] : null,
                self::precisionOf($row),
            ))
            ->values()
            ->all();
    }

    /**
     * Hallazgo web 2026-11-10: para direcciones colombianas Nominatim muchas
     * veces solo llega al centro del municipio o de la ciudad. Se clasifica
     * con `addresstype`, luego `category` (jsonv2) o `class`, luego `type` y
     * por último `place_rank`. Sin ningún dato se asume `MUNICIPALITY`
     * (aproximada): es el caso conservador.
     *
     * @param  array<string, mixed>  $row
     */
    public static function precisionOf(array $row): string
    {
        $addressType = strtolower((string) ($row['addresstype'] ?? ''));
        $class = strtolower((string) ($row['category'] ?? $row['class'] ?? ''));
        $type = strtolower((string) ($row['type'] ?? ''));

        if (isset(self::PRECISION_BY_TYPE[$addressType])) {
            return self::PRECISION_BY_TYPE[$addressType];
        }

        if ($class === 'highway') {
            return GeocodeCandidate::PRECISION_STREET;
        }

        if ($class === 'building') {
            return GeocodeCandidate::PRECISION_ADDRESS;
        }

        if (isset(self::PRECISION_BY_TYPE[$type])) {
            return self::PRECISION_BY_TYPE[$type];
        }

        if (isset($row['place_rank']) && is_numeric($row['place_rank'])) {
            $rank = (int) $row['place_rank'];

            return match (true) {
                $rank >= 28 => GeocodeCandidate::PRECISION_ADDRESS,
                $rank >= 26 => GeocodeCandidate::PRECISION_STREET,
                $rank >= 17 => GeocodeCandidate::PRECISION_NEIGHBOURHOOD,
                default => GeocodeCandidate::PRECISION_MUNICIPALITY,
            };
        }

        return GeocodeCandidate::PRECISION_MUNICIPALITY;
    }

    public function providerKey(): string
    {
        return 'nominatim';
    }

    public function attribution(): string
    {
        return 'Búsqueda: © colaboradores de OpenStreetMap (Nominatim)';
    }
}
