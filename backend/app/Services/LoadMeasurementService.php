<?php

namespace App\Services;

use App\Models\Vehicle;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;

/**
 * Spec 012 (FR-011, research R4): conversión de la carga de cada residuo a
 * kg y m3. Vive SOLO en el backend: al programar un residuo se guardan
 * `transport_schedule_items.estimated_weight_kg/estimated_volume_m3` y el
 * frontend solo suma valores ya convertidos. NULL = sin dato en esa
 * dimensión (no se controla para ese residuo y se indica).
 *
 * Reglas (supuestos de la spec, corregibles):
 *   - cantidad en KG x1, TON x1000, LB x0,4536 -> kg; M3 x1, LT x0,001 -> m3;
 *   - sin densidades: no se convierte entre peso y volumen;
 *   - la dimensión que falte se completa con el peso estimado del residuo
 *     (S1: en kg) o con sus medidas en cm (alto x ancho x largo / 1.000.000,
 *     por la cantidad de contenedores si existe);
 *   - S1: el volumen de la cabecera de la solicitud solo si la solicitud
 *     tiene un único residuo (el asistente captura las medidas allí).
 *   - S2: la capacidad en kg del vehículo solo cuenta con `KG`/`TON`; otra
 *     unidad, 0 o NULL -> "sin capacidad registrada".
 */
class LoadMeasurementService
{
    private const TO_KG = ['KG' => 1.0, 'TON' => 1000.0, 'LB' => 0.4536];

    private const TO_M3 = ['M3' => 1.0, 'LT' => 0.001];

    /**
     * @return array{kg: float|null, m3: float|null}
     */
    public static function estimate(
        ?string $unitCode,
        float $quantity,
        ?float $estimatedWeightKg = null,
        ?float $heightCm = null,
        ?float $widthCm = null,
        ?float $lengthCm = null,
        ?int $containerQuantity = null,
        ?float $headerVolumeM3 = null,
        bool $isSingleItem = false,
    ): array {
        $unit = $unitCode === null ? null : mb_strtoupper(trim($unitCode));

        $kg = isset(self::TO_KG[$unit]) ? round($quantity * self::TO_KG[$unit], 3) : null;
        $m3 = isset(self::TO_M3[$unit]) ? round($quantity * self::TO_M3[$unit], 3) : null;

        if ($kg === null && $estimatedWeightKg !== null && $estimatedWeightKg > 0) {
            $kg = round($estimatedWeightKg, 3);
        }

        if ($m3 === null && $heightCm > 0 && $widthCm > 0 && $lengthCm > 0) {
            $m3 = round($heightCm * $widthCm * $lengthCm / 1_000_000 * max($containerQuantity ?? 1, 1), 3);
        }

        if ($m3 === null && $isSingleItem && $headerVolumeM3 !== null && $headerVolumeM3 > 0) {
            $m3 = round($headerVolumeM3, 3);
        }

        return ['kg' => $kg, 'm3' => $m3];
    }

    /**
     * Carga estimada de un residuo de la solicitud programado con
     * `$quantity` (en su unidad).
     *
     * @return array{kg: float|null, m3: float|null}
     */
    public static function forRequestItem(WasteServiceRequestItem $item, float $quantity, ?int $containerQuantity = null, ?int $requestItemsCount = null): array
    {
        $item->loadMissing(['measurementUnit', 'serviceRequest']);
        $header = $item->serviceRequest;

        return self::estimate(
            $item->measurementUnit?->code,
            $quantity,
            self::floatOrNull($item->estimated_weight),
            self::floatOrNull($item->height),
            self::floatOrNull($item->width),
            self::floatOrNull($item->length),
            $containerQuantity,
            $header === null ? null : self::headerVolume($header),
            ($requestItemsCount ?? $header?->items()->count()) === 1,
        );
    }

    /**
     * Carga real (FR-012, R4): la misma conversión sobre la cantidad real. La
     * dimensión que no sale de la unidad se escala desde la estimada en la
     * proporción real/programada (sin densidades).
     *
     * @return array{kg: float|null, m3: float|null}
     */
    public static function actual(?string $unitCode, float $actualQuantity, ?float $scheduledQuantity, ?float $estimatedKg, ?float $estimatedM3): array
    {
        $fromUnit = self::estimate($unitCode, $actualQuantity);
        $ratio = $scheduledQuantity !== null && $scheduledQuantity > 0 ? $actualQuantity / $scheduledQuantity : null;

        return [
            'kg' => $fromUnit['kg'] ?? ($estimatedKg !== null && $ratio !== null ? round($estimatedKg * $ratio, 3) : null),
            'm3' => $fromUnit['m3'] ?? ($estimatedM3 !== null && $ratio !== null ? round($estimatedM3 * $ratio, 3) : null),
        ];
    }

    /** S2: capacidad en kg, o NULL si no está registrada en KG/TON. */
    public static function vehicleCapacityKg(Vehicle $vehicle): ?float
    {
        $capacity = self::floatOrNull($vehicle->max_load_capacity);
        $unit = mb_strtoupper(trim((string) $vehicle->capacity_unit));

        if ($capacity === null || $capacity <= 0 || ! in_array($unit, ['KG', 'TON'], true)) {
            return null;
        }

        return round($capacity * self::TO_KG[$unit], 3);
    }

    public static function vehicleCapacityM3(Vehicle $vehicle): ?float
    {
        $capacity = self::floatOrNull($vehicle->max_volume_m3);

        return $capacity === null || $capacity <= 0 ? null : round($capacity, 3);
    }

    /** S1: `estimated_total_volume` (m3) o alto x ancho x largo de la cabecera (cm). */
    private static function headerVolume(WasteServiceRequest $header): ?float
    {
        $total = self::floatOrNull($header->estimated_total_volume);

        if ($total !== null && $total > 0) {
            return $total;
        }

        $height = self::floatOrNull($header->estimated_height);
        $width = self::floatOrNull($header->estimated_width);
        $length = self::floatOrNull($header->estimated_length);

        return $height > 0 && $width > 0 && $length > 0 ? $height * $width * $length / 1_000_000 : null;
    }

    private static function floatOrNull(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }
}
