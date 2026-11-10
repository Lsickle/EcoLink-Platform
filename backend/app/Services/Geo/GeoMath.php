<?php

namespace App\Services\Geo;

use App\Services\Geo\Data\GeoPoint;

/** Spec 012b (FR-007, R4, R6.3): distancias, recuadro de Colombia y firmas. */
final class GeoMath
{
    private const EARTH_RADIUS_KM = 6371.0088;

    /** R6.3: incluye San Andrés y Providencia; aproximación aceptable para una advertencia. */
    private const COLOMBIA_BOX = ['min_lat' => -4.30, 'max_lat' => 13.60, 'min_lng' => -82.00, 'max_lng' => -66.80];

    public static function haversineKm(GeoPoint $from, GeoPoint $to): float
    {
        $dLat = deg2rad($to->latitude - $from->latitude);
        $dLng = deg2rad($to->longitude - $from->longitude);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($from->latitude)) * cos(deg2rad($to->latitude)) * sin($dLng / 2) ** 2;

        return self::EARTH_RADIUS_KM * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function isInsideColombia(GeoPoint $point): bool
    {
        return $point->latitude >= self::COLOMBIA_BOX['min_lat'] && $point->latitude <= self::COLOMBIA_BOX['max_lat']
            && $point->longitude >= self::COLOMBIA_BOX['min_lng'] && $point->longitude <= self::COLOMBIA_BOX['max_lng'];
    }

    /** R4: coordenada redondeada a 6 decimales para la firma del tramo. */
    public static function signatureCoordinate(float $value): string
    {
        return number_format($value, 6, '.', '');
    }

    /** `sha256(proveedor|perfil|origen|destino)` (data-model, R4). */
    public static function legSignature(string $provider, string $profile, GeoPoint $from, GeoPoint $to): string
    {
        return hash('sha256', implode('|', [
            $provider,
            $profile,
            self::signatureCoordinate($from->latitude).','.self::signatureCoordinate($from->longitude),
            self::signatureCoordinate($to->latitude).','.self::signatureCoordinate($to->longitude),
        ]));
    }
}
