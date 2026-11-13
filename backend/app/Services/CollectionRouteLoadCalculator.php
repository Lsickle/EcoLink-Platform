<?php

namespace App\Services;

use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use Illuminate\Support\Collection;

/**
 * Spec 012 (FR-012, FR-032, research R4/R9/R12): carga a bordo por parada y
 * kilómetros de un recorrido, sobre valores YA convertidos a kg/m3
 * (`LoadMeasurementService`).
 *
 *   - la carga sube en cada recolección y baja en el descargue asignado
 *     (`unload_stop_id`), así una recolección para otra planta sigue a bordo;
 *   - en ejecución usa lo real de lo recogido; lo No recogido o cancelado no
 *     suma;
 *   - un residuo sin dato en una dimensión no suma en ella y se marca;
 *   - exceder la capacidad solo advierte (decisión 5), nunca bloquea.
 *
 * Espera las paradas en orden con `transportSchedule.items` cargados.
 */
class CollectionRouteLoadCalculator
{
    /**
     * @param  Collection<int, TransportRouteStop>  $stops
     * @return array{
     *     stops: array<int, array{load_after: array{kg: float, m3: float, missing_weight: bool, missing_volume: bool}, cumulative_km: float|null, stop_missing_weight: bool, stop_missing_volume: bool}>,
     *     max_kg: float, max_m3: float, has_missing_weight: bool, has_missing_volume: bool,
     *     total_km: float|null, km_is_partial: bool, warnings: list<array<string, mixed>>
     * }
     */
    public static function calculate(TransportRoute $route, Collection $stops, ?float $capacityKg, ?float $capacityM3, bool $baseHasLocation): array
    {
        /** @var array<string, array{kg: float, m3: float, missing_weight: bool, missing_volume: bool}> $buckets */
        $buckets = [];
        $perStop = [];
        $warnings = [];
        $maxKg = 0.0;
        $maxM3 = 0.0;
        $anyMissingWeight = false;
        $anyMissingVolume = false;
        $cumulativeKm = 0.0;
        $kmIsPartial = false;

        foreach ($stops as $stop) {
            $stopMissingWeight = false;
            $stopMissingVolume = false;

            if ($stop->leg_km === null) {
                $kmIsPartial = true;
            } else {
                $cumulativeKm += (float) $stop->leg_km;
            }

            if ($stop->isPickup()) {
                $counts = ! in_array($stop->execution_status, [TransportRouteStop::STATUS_NOT_COLLECTED, TransportRouteStop::STATUS_CANCELLED], true);
                $useActual = $stop->execution_status === TransportRouteStop::STATUS_COLLECTED;
                $key = $stop->unload_stop_id === null ? 'none' : (string) $stop->unload_stop_id;
                $buckets[$key] ??= ['kg' => 0.0, 'm3' => 0.0, 'missing_weight' => false, 'missing_volume' => false];

                foreach ($stop->transportSchedule?->items ?? [] as $item) {
                    /** @var TransportScheduleItem $item */
                    // Spec 014 (FR-035): en una recolección que cuenta, un ítem
                    // inactivo es un residuo adicional retirado; no va a bordo.
                    if ($counts && ! $item->is_active) {
                        continue;
                    }

                    $kg = $useActual ? $item->actual_weight_kg : $item->estimated_weight_kg;
                    $m3 = $useActual ? $item->actual_volume_m3 : $item->estimated_volume_m3;

                    $stopMissingWeight = $stopMissingWeight || $kg === null;
                    $stopMissingVolume = $stopMissingVolume || $m3 === null;

                    if (! $counts) {
                        continue;
                    }

                    $buckets[$key]['kg'] += (float) ($kg ?? 0);
                    $buckets[$key]['m3'] += (float) ($m3 ?? 0);
                    $buckets[$key]['missing_weight'] = $buckets[$key]['missing_weight'] || $kg === null;
                    $buckets[$key]['missing_volume'] = $buckets[$key]['missing_volume'] || $m3 === null;
                }

                if ($counts) {
                    $anyMissingWeight = $anyMissingWeight || $stopMissingWeight;
                    $anyMissingVolume = $anyMissingVolume || $stopMissingVolume;

                    if ($stopMissingWeight) {
                        $warnings[] = ['code' => 'MISSING_WEIGHT', 'stop_id' => $stop->id, 'message' => 'Sin dato de peso.'];
                    }

                    if ($stopMissingVolume) {
                        $warnings[] = ['code' => 'MISSING_VOLUME', 'stop_id' => $stop->id, 'message' => 'Sin dato de volumen.'];
                    }
                }
            } else {
                unset($buckets[(string) $stop->id]);
            }

            $loadAfter = [
                'kg' => round(array_sum(array_column($buckets, 'kg')), 3),
                'm3' => round(array_sum(array_column($buckets, 'm3')), 3),
                'missing_weight' => in_array(true, array_column($buckets, 'missing_weight'), true),
                'missing_volume' => in_array(true, array_column($buckets, 'missing_volume'), true),
            ];

            $maxKg = max($maxKg, $loadAfter['kg']);
            $maxM3 = max($maxM3, $loadAfter['m3']);

            if ($capacityKg !== null && $loadAfter['kg'] > $capacityKg) {
                $warnings[] = ['code' => 'CAPACITY_EXCEEDED_KG', 'stop_id' => $stop->id, 'message' => sprintf('La carga supera la capacidad en kg (%s de %s).', self::number($loadAfter['kg']), self::number($capacityKg))];
            }

            if ($capacityM3 !== null && $loadAfter['m3'] > $capacityM3) {
                $warnings[] = ['code' => 'CAPACITY_EXCEEDED_M3', 'stop_id' => $stop->id, 'message' => sprintf('La carga supera la capacidad en m³ (%s de %s).', self::number($loadAfter['m3']), self::number($capacityM3))];
            }

            $perStop[$stop->id] = [
                'load_after' => $loadAfter,
                'cumulative_km' => $stop->leg_km === null ? null : round($cumulativeKm, 2),
                'stop_missing_weight' => $stopMissingWeight,
                'stop_missing_volume' => $stopMissingVolume,
            ];
        }

        if ($route->return_leg_km !== null) {
            $cumulativeKm += (float) $route->return_leg_km;
        }

        $hasAnyKm = $stops->contains(fn (TransportRouteStop $stop) => $stop->leg_km !== null) || $route->return_leg_km !== null;

        return [
            'stops' => $perStop,
            'max_kg' => round($maxKg, 3),
            'max_m3' => round($maxM3, 3),
            'has_missing_weight' => $anyMissingWeight,
            'has_missing_volume' => $anyMissingVolume,
            'total_km' => $hasAnyKm ? round($cumulativeKm, 2) : null,
            'km_is_partial' => $kmIsPartial || $stops->isEmpty() || self::returnLegMissing($route->return_leg_km, $route->return_leg_km_source, $baseHasLocation),
            'warnings' => $warnings,
        ];
    }

    /**
     * Spec 012b (FR-011, research R5, cambio visible (a)): el regreso sin km
     * es un faltante si la base tiene ubicación confirmada; con la base sin
     * ubicación sigue opcional, como en la 012.
     *
     * Revisión 2026-11-10: un regreso MANUAL vacío también es un faltante.
     * Mismo criterio que `RouteKmService::finalStatus()`, así `km_is_partial`
     * y `km_calc_status` dicen lo mismo.
     */
    public static function returnLegMissing(mixed $km, ?string $source, bool $baseHasLocation): bool
    {
        return $km === null && ($baseHasLocation || $source === TransportRouteStop::KM_MANUAL);
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 3, ',', '.'), '0'), ',');
    }
}
