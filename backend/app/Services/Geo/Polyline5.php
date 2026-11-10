<?php

namespace App\Services\Geo;

use App\Services\Geo\Data\GeoPoint;

/**
 * Spec 012b (R1.1, R5): polyline de Google con precisión 5, formato canónico
 * de la geometría guardada. Un proveedor que entregue otro formato lo
 * convierte en su adaptador (SC-007).
 */
final class Polyline5
{
    private const FACTOR = 100000;

    /** @param  list<GeoPoint>  $points */
    public static function encode(array $points): string
    {
        $encoded = '';
        $previousLat = 0;
        $previousLng = 0;

        foreach ($points as $point) {
            $lat = (int) round($point->latitude * self::FACTOR);
            $lng = (int) round($point->longitude * self::FACTOR);
            $encoded .= self::encodeValue($lat - $previousLat).self::encodeValue($lng - $previousLng);
            $previousLat = $lat;
            $previousLng = $lng;
        }

        return $encoded;
    }

    /** @return list<GeoPoint> */
    public static function decode(string $encoded): array
    {
        $points = [];
        $index = 0;
        $length = strlen($encoded);
        $lat = 0;
        $lng = 0;

        while ($index < $length) {
            $lat += self::decodeValue($encoded, $index);
            $lng += self::decodeValue($encoded, $index);
            $points[] = new GeoPoint($lat / self::FACTOR, $lng / self::FACTOR);
        }

        return $points;
    }

    /**
     * Corta la geometría de toda la ruta en un tramo por par de waypoints
     * consecutivos (`way_points` de ORS = índices en la línea).
     *
     * @param  list<int>  $wayPoints
     * @return list<string>
     */
    public static function split(string $encoded, array $wayPoints): array
    {
        $points = self::decode($encoded);
        $legs = [];

        for ($i = 0; $i < count($wayPoints) - 1; $i++) {
            $from = $wayPoints[$i];
            $to = $wayPoints[$i + 1];
            $legs[] = self::encode(array_slice($points, $from, $to - $from + 1));
        }

        return $legs;
    }

    private static function encodeValue(int $value): string
    {
        $value = $value < 0 ? ~($value << 1) : $value << 1;
        $chunk = '';

        while ($value >= 0x20) {
            $chunk .= chr((0x20 | ($value & 0x1F)) + 63);
            $value >>= 5;
        }

        return $chunk.chr($value + 63);
    }

    private static function decodeValue(string $encoded, int &$index): int
    {
        $result = 0;
        $shift = 0;

        do {
            $byte = ord($encoded[$index++]) - 63;
            $result |= ($byte & 0x1F) << $shift;
            $shift += 5;
        } while ($byte >= 0x20 && $index < strlen($encoded));

        return ($result & 1) ? ~($result >> 1) : $result >> 1;
    }
}
