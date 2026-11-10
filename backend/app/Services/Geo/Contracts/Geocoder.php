<?php

namespace App\Services\Geo\Contracts;

use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;

/** Spec 012b (R1.1, FR-020): puerto del buscador de direcciones. */
interface Geocoder
{
    /**
     * @return list<GeocodeCandidate> ordenados por relevancia; [] = sin resultado
     */
    public function search(GeocodeQuery $query): array;

    /** 'nominatim', 'fake', … (auditoría, SC-007). */
    public function providerKey(): string;

    /** Atribución que la pantalla muestra (FR-023). */
    public function attribution(): string;
}
