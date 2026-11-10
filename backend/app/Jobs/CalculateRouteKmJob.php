<?php

namespace App\Jobs;

use App\Models\TransportRoute;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Exceptions\GeoNotConfigured;
use App\Services\Geo\Exceptions\GeoQuotaExceeded;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use App\Services\Geo\GeoCapabilities;
use App\Services\Geo\GeoDailyQuota;
use App\Services\RouteKmService;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Spec 012b (US2, FR-008/FR-009, research R4, T067): calcula los km por
 * carretera de un recorrido en la cola `geo-routing`, después del commit.
 *
 *   1. lee el recorrido SIN bloquear; si la versión cambió o está FIN/CANC,
 *      termina (un guardado más nuevo despachó su propio job);
 *   2. llama al proveedor FUERA de toda transacción, por tramos de puntos
 *      confirmados consecutivos;
 *   3. escribe bajo `lockForUpdate()` sin subir `version` y descarta si
 *      cambió (`RouteKmService::applyResults()`);
 *   4. revisión 2026-11-10: si mientras corría cambió un extremo, se
 *      reencola (`followUpIfStale()`). El cupo `KM_JOBS` se cobra una vez,
 *      cuando el proveedor respondió.
 *
 * Caída o timeout tras los reintentos: `UNAVAILABLE`; cuota: `QUOTA_EXCEEDED`
 * (sin reintentar: el circuit breaker ya está abierto); sin clave:
 * `NOT_CONFIGURED`. En todos, los km existentes no cambian (US2-4).
 *
 * Decisión técnica (2026-11-09): la unicidad es por recorrido Y versión
 * (`uniqueId`). Por recorrido solo, un guardado nuevo mientras el job viejo
 * está en cola se descartaría y sus km no llegarían nunca.
 */
class CalculateRouteKmJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * B1 (revisión de seguridad 2026-11-10): cola propia, separada de la del
     * buscador (`geo-geocode`), para que un lote grande no atrase los km.
     */
    public const QUEUE = 'geo-routing';

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [5, 20];

    public int $timeout = 60;

    public int $uniqueFor = 120;

    /** Tope de reencolados seguidos por cambios mientras corría (evita un bucle). */
    public const MAX_FOLLOW_UPS = 3;

    /** Solo para tests: fuerza (o no) el comportamiento de último intento. */
    public ?bool $forceFinalAttempt = null;

    /**
     * @param  int|null  $chargeOrganizationId  organización a la que se cobra el
     *                                          cupo `KM_JOBS`; null = la dueña del recorrido
     * @param  int|null  $triggerBranchId  sede cuya confirmación de ubicación
     *                                     disparó el recálculo; agrupa por recorrido y sede
     * @param  int  $generation  0 = original; >0 = reencolado por `followUpIfStale()`
     */
    public function __construct(
        public readonly int $routeId,
        public readonly int $version,
        public readonly ?int $chargeOrganizationId = null,
        public readonly ?int $triggerBranchId = null,
        public readonly int $generation = 0,
    ) {
        $this->onQueue(self::QUEUE);
        $this->afterCommit();

        // Revisión 2026-11-10 [Media]: los recálculos por confirmación de
        // ubicación esperan una ventana corta y son únicos por recorrido y
        // sede; las confirmaciones seguidas de la misma sede se agrupan en un
        // solo job, que lee la ubicación vigente al correr.
        if ($triggerBranchId !== null) {
            $window = self::confirmWindowSeconds();
            $this->delay($window);
            $this->uniqueFor = $window + 120;
        }
    }

    public static function confirmWindowSeconds(): int
    {
        return max(1, (int) config('services.geo.confirm_recalc_window_seconds', 60));
    }

    public function uniqueId(): string
    {
        $base = $this->triggerBranchId === null
            ? $this->routeId.':'.$this->version
            : $this->routeId.':branch:'.$this->triggerBranchId;

        return $this->generation === 0 ? $base : $base.':followup:'.$this->generation;
    }

    public function handle(RouteKmService $km, RoutingService $routing, GeoCapabilities $capabilities): void
    {
        $route = TransportRoute::query()->find($this->routeId);

        if ($route === null || (int) $route->version !== $this->version || in_array($route->statusCode(), ['FIN', 'CANC'], true)) {
            return;
        }

        $reason = $capabilities->routingReason();

        if ($reason !== null) {
            $km->markStatus($this->routeId, $this->version, $reason === GeoCapabilities::NOT_CONFIGURED ? TransportRoute::KM_NOT_CONFIGURED : TransportRoute::KM_QUOTA_EXCEEDED, $this->messageFor($reason));

            return;
        }

        $provider = $routing->providerKey();
        $plan = $km->planFor($route);
        $needed = collect($plan['legs'])->filter(fn (array $leg) => $leg['source'] === null && $leg['km'] === null && $leg['from'] !== null && $leg['to'] !== null);

        // Revisión 2026-11-10 (R4): firma de cada tramo que este job intentó,
        // con los extremos que leyó. Si al terminar algún tramo por calcular
        // tiene otra firma, se reencola (`followUpIfStale()`).
        $attempted = $needed->mapWithKeys(fn (array $leg) => [$leg['key'] => $km->signature($provider, $leg['from'], $leg['to'])])->all();

        if ($needed->isEmpty()) {
            $km->applyResults($this->routeId, $this->version, [], null, $provider);
            $this->followUpIfStale($km, $attempted, $provider);

            return;
        }

        // M2 (revisión de seguridad 2026-11-10): tope diario por organización
        // también para los cálculos en cola (guardados y recálculos), no solo
        // para "Calcular km". Los km existentes no cambian.
        // Revisión 2026-11-10 [Media]: el recálculo que dispara la confirmación
        // de una sede lo paga la organización que confirmó, no la dueña.
        // Revisión 2026-11-10: aquí solo se verifica el cupo; se cobra una
        // vez, cuando el proveedor respondió (no en cada reintento).
        $chargeOrganizationId = $this->chargeOrganizationId ?? (int) $route->organization_id;

        if (! GeoDailyQuota::hasRemainingForOrganization(GeoDailyQuota::KM_JOBS, $chargeOrganizationId)) {
            $km->markStatus($this->routeId, $this->version, TransportRoute::KM_QUOTA_EXCEEDED, GeoDailyQuota::message());

            return;
        }

        $results = [];
        $message = null;

        try {
            foreach ($this->runs($plan['points']) as [$from, $to]) {
                $runLegs = collect($plan['legs'])->filter(fn (array $leg) => $leg['index'] >= $from && $leg['index'] < $to);

                if ($runLegs->intersectByKeys($needed)->isEmpty()) {
                    continue;
                }

                /** @var list<GeoPoint> $points */
                $points = array_map(fn (array $point) => $point['point'], array_slice($plan['points'], $from, $to - $from + 1));

                try {
                    $calculated = $routing->legs($points)->legs;
                } catch (GeoRequestRejected $rejected) {
                    $branch = $rejected->pointIndex === null ? null : ($plan['points'][$from + $rejected->pointIndex]['branch'] ?? null);
                    $message = $branch === null
                        ? 'No se encontró una vía cerca de una de las sedes; revise su ubicación.'
                        : "No se encontró una vía cerca de la sede {$branch->name}; revise su ubicación.";

                    continue;
                }

                foreach ($runLegs as $leg) {
                    $result = $calculated[$leg['index'] - $from] ?? null;

                    if ($result !== null) {
                        $results[$leg['key']] = ['leg' => $result, 'signature' => $km->signature($routing->providerKey(), $leg['from'], $leg['to'])];
                    }
                }
            }
        } catch (GeoNotConfigured) {
            $km->markStatus($this->routeId, $this->version, TransportRoute::KM_NOT_CONFIGURED, $this->messageFor(GeoCapabilities::NOT_CONFIGURED));

            return;
        } catch (GeoQuotaExceeded) {
            $km->markStatus($this->routeId, $this->version, TransportRoute::KM_QUOTA_EXCEEDED, $this->messageFor(GeoCapabilities::QUOTA_EXCEEDED));

            return;
        } catch (GeoServiceUnavailable) {
            if (! $this->isFinalAttempt()) {
                $this->release($this->backoff[max(0, $this->attempts() - 1)] ?? 20);

                return;
            }

            $km->markStatus($this->routeId, $this->version, TransportRoute::KM_UNAVAILABLE, 'El servicio de rutas no responde. Los km existentes no cambiaron; intente "Calcular km" más tarde.');

            return;
        }

        GeoDailyQuota::hitForOrganization(GeoDailyQuota::KM_JOBS, $chargeOrganizationId);
        $km->applyResults($this->routeId, $this->version, $results, $message, $provider);
        $this->followUpIfStale($km, $attempted, $provider);
    }

    /**
     * Revisión 2026-11-10 (R4, hallazgo 10): si una sede se reconfirmó
     * mientras este job corría, su recálculo no se encoló (el candado de
     * unicidad de este job seguía tomado) y `applyResults()` descartó los
     * tramos con la firma vieja. Para que el resultado final refleje la
     * última ubicación confirmada: se suelta el candado propio y, si queda un
     * tramo por calcular con una firma distinta de la intentada, se encola
     * otro job (`generation + 1`, otra clave de unicidad). Soltar el candado
     * ANTES de revisar cierra la carrera: una confirmación posterior ya puede
     * encolar su propio job.
     *
     * @param  array<string, string>  $attempted
     */
    private function followUpIfStale(RouteKmService $km, array $attempted, string $provider): void
    {
        (new UniqueLock(app(Cache::class)))->release($this);

        if ($this->generation >= self::MAX_FOLLOW_UPS || ! $km->hasStaleLegs($this->routeId, $this->version, $attempted, $provider)) {
            return;
        }

        self::dispatch($this->routeId, $this->version, $this->chargeOrganizationId, $this->triggerBranchId, $this->generation + 1);
    }

    /**
     * Tramos de puntos confirmados consecutivos [desde, hasta] (índices de
     * punto), de al menos dos puntos.
     *
     * @param  list<array{point: GeoPoint|null}>  $points
     * @return list<array{0: int, 1: int}>
     */
    private function runs(array $points): array
    {
        $runs = [];
        $start = null;

        foreach ($points as $index => $point) {
            if ($point['point'] !== null) {
                $start ??= $index;

                continue;
            }

            if ($start !== null && $index - 1 > $start) {
                $runs[] = [$start, $index - 1];
            }

            $start = null;
        }

        $last = count($points) - 1;

        if ($start !== null && $last > $start) {
            $runs[] = [$start, $last];
        }

        return $runs;
    }

    private function isFinalAttempt(): bool
    {
        if ($this->forceFinalAttempt !== null) {
            return $this->forceFinalAttempt;
        }

        // Cola `sync` (tests, local sin worker): no hay reintentos.
        return $this->job === null || $this->job->getConnectionName() === 'sync' || $this->attempts() >= $this->tries;
    }

    private function messageFor(string $reason): string
    {
        return $reason === GeoCapabilities::NOT_CONFIGURED
            ? 'El cálculo de km no está disponible (servicio de rutas sin configurar).'
            : 'Se agotó la cuota diaria del servicio gratuito de rutas. Intente más tarde.';
    }
}
