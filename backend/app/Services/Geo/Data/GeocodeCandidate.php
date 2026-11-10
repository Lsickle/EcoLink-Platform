<?php

namespace App\Services\Geo\Data;

/**
 * Spec 012b (R1.3): candidato del buscador. `label` es el `display_name` del
 * proveedor, solo para elegir entre varios; no se guarda en `branches`.
 *
 * `precision` (hallazgo web 2026-11-10): hasta dónde llegó el proveedor
 * (`ADDRESS`, `STREET`, `NEIGHBOURHOOD` o `MUNICIPALITY`); null = el
 * proveedor no lo informa. `MUNICIPALITY` es una sugerencia aproximada (el
 * centro del municipio o de la ciudad): sirve de referencia, pero hay que
 * mover el punto. Nunca cambia la confirmación manual.
 */
final readonly class GeocodeCandidate
{
    public const PRECISION_ADDRESS = 'ADDRESS';

    public const PRECISION_STREET = 'STREET';

    public const PRECISION_NEIGHBOURHOOD = 'NEIGHBOURHOOD';

    public const PRECISION_MUNICIPALITY = 'MUNICIPALITY';

    public const PRECISIONS = [self::PRECISION_ADDRESS, self::PRECISION_STREET, self::PRECISION_NEIGHBOURHOOD, self::PRECISION_MUNICIPALITY];

    public function __construct(
        public float $latitude,
        public float $longitude,
        public string $label = '',
        public ?float $importance = null,
        public ?string $precision = null,
    ) {}

    public function isApproximate(): bool
    {
        return self::isApproximatePrecision($this->precision);
    }

    public static function isApproximatePrecision(?string $precision): bool
    {
        return $precision === self::PRECISION_MUNICIPALITY;
    }

    /** @return array{latitude: float, longitude: float, label: string, importance: float|null, precision: string|null} */
    public function toArray(): array
    {
        return ['latitude' => $this->latitude, 'longitude' => $this->longitude, 'label' => $this->label, 'importance' => $this->importance, 'precision' => $this->precision];
    }

    /** @param  array{latitude: float, longitude: float, label?: string, importance?: float|null, precision?: string|null}  $data */
    public static function fromArray(array $data): self
    {
        $precision = isset($data['precision']) && in_array($data['precision'], self::PRECISIONS, true) ? $data['precision'] : null;

        return new self((float) $data['latitude'], (float) $data['longitude'], (string) ($data['label'] ?? ''), isset($data['importance']) ? (float) $data['importance'] : null, $precision);
    }
}
