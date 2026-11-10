<?php

namespace App\Services\Geo\Concerns;

use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use App\Services\Geo\GeoCircuitBreaker;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Spec 012b (R1.2, R8, R10, FR-021): llamada común a openrouteservice. La
 * clave va SOLO en la cabecera `Authorization`, se lee de la configuración y
 * nunca se registra ni se incluye en un mensaje de error. Tras un 429 (o un
 * 403 por cuota) se abre el circuit breaker de 30 min.
 */
trait CallsOpenRouteService
{
    private const QUOTA_BREAKER_MINUTES = 30;

    private function assertQuotaAvailable(): void
    {
        if (GeoCircuitBreaker::isOpen('ors', GeoCircuitBreaker::QUOTA)) {
            throw GeoQuotaExceeded::for(GeoException::SERVICE_ROUTING, GeoCircuitBreaker::retryAfter('ors', GeoCircuitBreaker::QUOTA));
        }
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function post(string $path, array $body, int $timeout, string $baseUrlKey = 'services.ors.base_url'): Response
    {
        $this->assertQuotaAvailable();

        try {
            $response = Http::withHeaders(['Authorization' => (string) config('services.ors.api_key')])
                ->timeout($timeout)
                ->connectTimeout(3)
                ->acceptJson()
                ->asJson()
                ->post(rtrim((string) config($baseUrlKey), '/').$path, $body);
        } catch (ConnectionException) {
            Log::warning('openrouteservice no respondió (timeout o conexión).', ['path' => $path]);

            throw GeoServiceUnavailable::for(GeoException::SERVICE_ROUTING);
        }

        if (in_array($response->status(), [429, 403], true)) {
            $retryAfter = (int) ($response->header('Retry-After') ?: self::QUOTA_BREAKER_MINUTES * 60);
            GeoCircuitBreaker::open('ors', GeoCircuitBreaker::QUOTA, self::QUOTA_BREAKER_MINUTES);
            Log::warning('openrouteservice: cuota agotada o acceso rechazado.', ['path' => $path, 'status' => $response->status()]);

            throw GeoQuotaExceeded::for(GeoException::SERVICE_ROUTING, $retryAfter);
        }

        if ($response->serverError()) {
            Log::warning('openrouteservice respondió con error del servidor.', ['path' => $path, 'status' => $response->status()]);

            throw GeoServiceUnavailable::for(GeoException::SERVICE_ROUTING);
        }

        return $response;
    }

    /** Código de error de ORS (`error.code`), si viene. */
    private function errorCode(Response $response): ?int
    {
        $code = $response->json('error.code');

        return is_numeric($code) ? (int) $code : null;
    }

    private function errorMessage(Response $response): string
    {
        $error = $response->json('error');

        return is_array($error) ? (string) ($error['message'] ?? '') : (string) $error;
    }
}
