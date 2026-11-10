<?php

namespace App\Services\Geo;

use App\Services\Geo\Concerns\SimulatesFailures;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Exceptions\GeoException;

/**
 * Spec 012b (R1.1, SC-007): buscador simulado. Por defecto devuelve UN
 * candidato determinista dentro de Bogotá derivado de la consulta; el test
 * puede fijar los candidatos (`willReturn()`) o un modo de falla. Registra
 * las consultas para verificar FR-025.
 */
class FakeGeocoder implements Geocoder
{
    use SimulatesFailures;

    /** @var list<GeocodeQuery> */
    public array $queries = [];

    /** @var list<GeocodeCandidate>|null */
    private ?array $candidates = null;

    /** @param  list<GeocodeCandidate>|null  $candidates  null = candidato determinista */
    public function willReturn(?array $candidates): static
    {
        $this->candidates = $candidates;

        return $this;
    }

    public function search(GeocodeQuery $query): array
    {
        $this->queries[] = $query;
        $this->simulateFailure(GeoException::SERVICE_GEOCODER);

        if ($this->candidates !== null) {
            return $this->candidates;
        }

        $hash = crc32($query->normalized());

        return [new GeocodeCandidate(
            round(4.60 + ($hash % 1500) / 10000, 7),
            round(-74.15 + (intdiv($hash, 1500) % 1200) / 10000, 7),
            'Resultado simulado',
            0.5,
            GeocodeCandidate::PRECISION_ADDRESS,
        )];
    }

    public function providerKey(): string
    {
        return 'fake';
    }

    public function attribution(): string
    {
        return 'Búsqueda: proveedor de prueba';
    }
}
