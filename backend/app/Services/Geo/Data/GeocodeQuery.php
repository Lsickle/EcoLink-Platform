<?php

namespace App\Services\Geo\Data;

use Illuminate\Support\Str;

/**
 * Spec 012b (R1.3, FR-025): lo ÚNICO que se envía al buscador de direcciones:
 * dirección, municipio, departamento y país. Nunca nombres de sedes,
 * organizaciones ni personas.
 */
final readonly class GeocodeQuery
{
    public function __construct(
        public ?string $address,
        public ?string $municipality,
        public ?string $department,
        public string $country = 'Colombia',
    ) {}

    /** "<dirección>, <municipio>, <departamento>, Colombia" (R1.3). */
    public function toQueryString(): string
    {
        return collect([$this->address, $this->municipality, $this->department, $this->country])
            ->map(fn (?string $part) => trim((string) $part))
            ->filter()
            ->implode(', ');
    }

    /**
     * Clave de caché (R1.3): minúsculas, sin tildes, espacios colapsados y
     * "#", "No.", "N°" unificados.
     */
    public function normalized(): string
    {
        $text = str_replace(['N.º', 'N°', 'n°', 'Nº', 'nº'], ' # ', $this->toQueryString());
        $text = Str::lower(Str::ascii($text));
        $text = preg_replace('/\b(?:no|nro|num)\.?(?=\s*\d)/', ' # ', $text) ?? $text;
        $text = preg_replace('/#\s*/', '# ', $text) ?? $text;

        return trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    }
}
