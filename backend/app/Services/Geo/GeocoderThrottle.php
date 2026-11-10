<?php

namespace App\Services\Geo;

use App\Services\Geo\Exceptions\GeoServiceBusy;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;

/**
 * Spec 012b (R3): throttle GLOBAL de Nominatim (política OSMF: 1 consulta por
 * segundo sumando toda la aplicación). Candado atómico en el store de cache
 * (database o Redis), compartido por los contenedores web y worker, y por la
 * sugerencia individual, el lote y el centro del municipio.
 *
 * Si el candado no se obtiene en 3 s (p. ej. un lote corriendo), la consulta
 * sincrónica responde `GEOCODER_BUSY` y el punto se puede marcar a mano.
 */
class GeocoderThrottle
{
    public const LOCK_KEY = 'geo:nominatim:throttle';

    public const LAST_AT_KEY = 'geo:nominatim:last_at';

    private const LOCK_SECONDS = 10;

    private const WAIT_SECONDS = 3;

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Closure $callback): mixed
    {
        $lock = Cache::lock(self::LOCK_KEY, self::LOCK_SECONDS);

        try {
            $lock->block(self::WAIT_SECONDS);
        } catch (LockTimeoutException) {
            throw GeoServiceBusy::geocoder();
        }

        try {
            $minInterval = (int) config('services.nominatim.min_interval_ms', 1100);
            $lastAt = Cache::get(self::LAST_AT_KEY);
            $elapsed = $lastAt === null ? PHP_INT_MAX : Carbon::now()->getTimestampMs() - (int) $lastAt;

            if ($elapsed < $minInterval) {
                Sleep::usleep(($minInterval - $elapsed) * 1000);
            }

            try {
                return $callback();
            } finally {
                Cache::put(self::LAST_AT_KEY, Carbon::now()->getTimestampMs(), 60);
            }
        } finally {
            $lock->release();
        }
    }
}
