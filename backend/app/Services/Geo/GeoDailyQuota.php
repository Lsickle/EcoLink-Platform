<?php

namespace App\Services\Geo;

use App\Models\User;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Spec 012b, M2 (revisión de seguridad 2026-11-10): tope DIARIO por
 * organización sobre la cuota gratuita compartida de los servicios externos
 * (`config('services.geo.daily_limits')`). Sin él, un solo usuario podía
 * agotar la cuota de ORS (o abusar de Nominatim) para toda la plataforma.
 *
 * Al superarlo se responde con la MISMA degradación de FR-022 que la cuota
 * del proveedor: 503 `{message, code: *_QUOTA_EXCEEDED, retry_after}` con
 * `Retry-After`. El planificador sigue funcionando sin el servicio.
 *
 * La ventana es de 24 h desde la primera consulta (`Limit::perDay`).
 */
class GeoDailyQuota
{
    public const KM = 'km';

    public const KM_JOBS = 'km_jobs';

    public const SUGGEST_ORDER = 'suggest_order';

    public const GEOCODING = 'geocoding';

    private const DAY_SECONDS = 86400;

    public static function max(string $kind): int
    {
        return max(0, (int) config("services.geo.daily_limits.{$kind}", 0));
    }

    /** Limitador de ruta (`RateLimiter::for`), por organización del actor. */
    public static function limit(string $kind, Request $request): Limit
    {
        return Limit::perDay(self::max($kind))
            ->by("geo-daily:{$kind}:".self::subject($request->user(), $request->ip()))
            ->response(fn (Request $request, array $headers) => self::exceededResponse(self::serviceFor($kind), (int) ($headers['Retry-After'] ?? self::DAY_SECONDS)));
    }

    /**
     * Revisión 2026-11-10: el cobro diario de "Calcular km" y "Sugerir orden"
     * ya no va en el limitador de ruta (cobraba también los 422/503): lo hace
     * el controlador DESPUÉS de validar disponibilidad y elegibilidad.
     * Supera el tope: 503 `*_QUOTA_EXCEEDED` con `Retry-After` (FR-022).
     *
     * @throws HttpResponseException
     */
    public static function consumeForRequest(string $kind, Request $request): void
    {
        $key = "geo-daily:{$kind}:".self::subject($request->user(), $request->ip());

        if (RateLimiter::tooManyAttempts($key, self::max($kind))) {
            throw new HttpResponseException(self::exceededResponse(self::serviceFor($kind), max(1, RateLimiter::availableIn($key))));
        }

        RateLimiter::hit($key, self::DAY_SECONDS);
    }

    /**
     * Para los jobs (km en cola): ¿queda cupo para la organización? No cobra:
     * revisión 2026-11-10, se cobra una sola vez por cálculo exitoso
     * (`hitForOrganization()`), no en cada reintento.
     */
    public static function hasRemainingForOrganization(string $kind, int $organizationId): bool
    {
        return ! RateLimiter::tooManyAttempts(self::jobKey($kind, $organizationId), self::max($kind));
    }

    public static function hitForOrganization(string $kind, int $organizationId): void
    {
        RateLimiter::hit(self::jobKey($kind, $organizationId), self::DAY_SECONDS);
    }

    private static function jobKey(string $kind, int $organizationId): string
    {
        return "geo-daily-job:{$kind}:org:{$organizationId}";
    }

    public static function message(): string
    {
        return 'Se alcanzó el tope diario de consultas de su organización a este servicio: no está disponible, intente mañana.';
    }

    private static function subject(?User $user, ?string $ip): string
    {
        if ($user?->tenant_organization_id !== null) {
            return 'org:'.$user->tenant_organization_id;
        }

        return $user !== null ? 'user:'.$user->id : 'ip:'.$ip;
    }

    private static function exceededResponse(string $service, int $retryAfter): JsonResponse
    {
        $exception = new GeoQuotaExceeded($service, self::message(), $retryAfter);

        return response()->json([
            'message' => $exception->getMessage(),
            'code' => $exception->apiCode(),
            'retry_after' => $retryAfter,
        ], 503, ['Retry-After' => (string) $retryAfter]);
    }

    /** Servicio de la API según el tope (prefijo del código de error). */
    private static function serviceFor(string $kind): string
    {
        return $kind === self::GEOCODING ? GeoException::SERVICE_GEOCODER : GeoException::SERVICE_ROUTING;
    }
}
