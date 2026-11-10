<?php

namespace App\Services\Geo\Data;

/**
 * Spec 012b (R1.4): una recolección como `shipment` de VROOM: recogida en la
 * sede, entrega en la planta de su descargue asignado. Solo coordenadas,
 * tiempos y cantidades (FR-025).
 */
final readonly class OptimizationShipment
{
    /**
     * @param  list<int>|null  $amount  [kg, litros] ya enteros (ceil), o null sin capacidad
     * @param  list<array{0: int, 1: int}>  $pickupTimeWindows  timestamps UNIX
     */
    public function __construct(
        public GeoPoint $pickup,
        public GeoPoint $delivery,
        public ?array $amount,
        public int $pickupServiceSeconds,
        public int $deliverySetupSeconds,
        public array $pickupTimeWindows,
    ) {}
}
