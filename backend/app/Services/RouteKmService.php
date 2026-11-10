<?php

namespace App\Services;

use App\Jobs\CalculateRouteKmJob;
use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\User;
use App\Policies\BranchGeolocationPolicy;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\RouteLeg;
use App\Services\Geo\GeoMath;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Spec 012b (US2, FR-008 a FR-011, research R4/R5): km reales por tramo.
 *
 * Puntos del recorrido: base -> sede de cada recolección / planta de cada
 * descargue, en `stop_sequence` -> base (regreso). Solo cuenta una ubicación
 * CONFIRMED (FR-003; P1: una PENDING con punto anterior no es calculable).
 *
 *   - un tramo `CALCULATED` cuya firma cambió se vacía (reordenar, quitar
 *     una parada, cambiar la base, reconfirmar una sede);
 *   - un tramo `MANUAL` se conserva siempre (FR-010, US2-5);
 *   - si queda algo calculable, `km_calc_status = PENDING`,
 *     `km_calc_version = version` y `CalculateRouteKmJob` después del commit
 *     en la cola `geo`. El guardado NUNCA llama al proveedor (FR-009);
 *   - el job escribe sin subir `version` y descarta si cambió (R4).
 *
 * Decisión técnica (2026-11-09): la firma que se compara usa el proveedor
 * que CALCULÓ el tramo (`leg_km_provider`), no el vigente: así cambiar de
 * proveedor o quitar la clave no vacía los km ya guardados (edge case
 * "Cambio de proveedor", SC-007).
 */
class RouteKmService
{
    private const CALC_COLUMNS = ['_duration_seconds', '_geometry', '_km_signature', '_km_provider', '_calculated_at'];

    public function __construct(private readonly RoutingService $routing) {}

    /**
     * Columnas a escribir en un tramo según el `PUT` (contracts):
     *   - `MANUAL`: el `leg_km` enviado (también null);
     *   - `CALCULATED`: ignora el enviado; conserva el calculado o lo deja
     *     por recalcular;
     *   - sin el campo (compatibilidad): un valor distinto del guardado es
     *     MANUAL; uno igual o ausente conserva el origen.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function legChanges(array $data, string $kmKey, string $sourceKey, mixed $currentKm, ?string $currentSource, string $prefix): array
    {
        $cleared = [];

        foreach (self::CALC_COLUMNS as $suffix) {
            $cleared[$prefix.$suffix] = null;
        }

        $source = $data[$sourceKey] ?? null;

        if ($source === TransportRouteStop::KM_MANUAL) {
            return [$prefix.'_km' => $data[$kmKey] ?? null, $prefix.'_km_source' => TransportRouteStop::KM_MANUAL, ...$cleared];
        }

        if ($source === TransportRouteStop::KM_CALCULATED) {
            return $currentSource === TransportRouteStop::KM_CALCULATED ? [] : [$prefix.'_km' => null, $prefix.'_km_source' => null, ...$cleared];
        }

        if (! array_key_exists($kmKey, $data)) {
            return [];
        }

        $sent = $data[$kmKey];
        $same = ($sent === null && $currentKm === null)
            || ($sent !== null && $currentKm !== null && abs((float) $sent - (float) $currentKm) < 0.005);

        if ($same) {
            return [];
        }

        return [$prefix.'_km' => $sent, $prefix.'_km_source' => TransportRouteStop::KM_MANUAL, ...$cleared];
    }

    /**
     * Tramos del recorrido con sus extremos confirmados.
     *
     * @param  Collection<int, TransportRouteStop>  $stops  en orden, con `transportSchedule.sourceBranch` y `unloadBranch`
     * @return array{points: list<array{branch: Branch|null, point: GeoPoint|null, role: string, stop: TransportRouteStop|null}>, legs: list<array{key: string, index: int, from: GeoPoint|null, to: GeoPoint|null, source: string|null, km: mixed, signature: string|null, provider: string|null}>}
     */
    public function plan(TransportRoute $route, ?Branch $start, Collection $stops): array
    {
        $points = [['branch' => $start, 'point' => $start?->confirmedPoint(), 'role' => 'START', 'stop' => null]];

        foreach ($stops->values() as $stop) {
            $branch = $stop->isPickup() ? $stop->transportSchedule?->sourceBranch : $stop->unloadBranch;
            $points[] = ['branch' => $branch, 'point' => $branch?->confirmedPoint(), 'role' => $stop->stop_type, 'stop' => $stop];
        }

        $legs = [];

        foreach ($stops->values() as $index => $stop) {
            $legs[] = [
                'key' => 'stop:'.$stop->id, 'index' => $index,
                'from' => $points[$index]['point'], 'to' => $points[$index + 1]['point'],
                'source' => $stop->leg_km_source, 'km' => $stop->leg_km,
                'signature' => $stop->leg_km_signature, 'provider' => $stop->leg_km_provider,
            ];
        }

        if ($stops->isNotEmpty()) {
            $last = count($points) - 1;
            $points[] = ['branch' => $start, 'point' => $start?->confirmedPoint(), 'role' => 'END', 'stop' => null];
            $legs[] = [
                'key' => 'return', 'index' => $last,
                'from' => $points[$last]['point'], 'to' => $points[$last + 1]['point'],
                'source' => $route->return_leg_km_source, 'km' => $route->return_leg_km,
                'signature' => $route->return_leg_km_signature, 'provider' => $route->return_leg_km_provider,
            ];
        }

        return ['points' => $points, 'legs' => $legs];
    }

    /** @return array{points: list<array<string, mixed>>, legs: list<array<string, mixed>>} */
    public function planFor(TransportRoute $route): array
    {
        $start = $route->start_branch_id === null ? null : Branch::query()->find($route->start_branch_id);

        return $this->plan($route, $start, self::loadStops($route));
    }

    /** @return Collection<int, TransportRouteStop> */
    public static function loadStops(TransportRoute $route): Collection
    {
        return TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->orderBy('stop_sequence')
            ->with(['transportSchedule:id,source_branch_id', 'transportSchedule.sourceBranch', 'unloadBranch'])
            ->get();
    }

    /** Firma de un tramo (R4), con el proveedor dado. */
    public function signature(?string $provider, GeoPoint $from, GeoPoint $to): string
    {
        return GeoMath::legSignature($provider ?? $this->routing->providerKey(), (string) config('services.ors.profile', 'driving-hgv'), $from, $to);
    }

    /**
     * Vacía los tramos calculados cuya firma cambió y devuelve cuántos quedan
     * por calcular (los dos extremos confirmados, sin km y no manuales).
     */
    public function invalidate(TransportRoute $route): int
    {
        $plan = $this->planFor($route);
        $stopsById = collect($plan['points'])->pluck('stop')->filter()->keyBy('id');
        $pending = 0;

        foreach ($plan['legs'] as $leg) {
            $calculable = $leg['from'] !== null && $leg['to'] !== null;

            if ($leg['source'] === TransportRouteStop::KM_CALCULATED) {
                $expected = $calculable ? $this->signature($leg['provider'], $leg['from'], $leg['to']) : null;

                if ($expected !== null && $expected === $leg['signature']) {
                    continue;
                }

                $this->writeLeg($route, $stopsById, $leg['key'], self::clearedLeg($leg['key']));
                $leg['source'] = null;
                $leg['km'] = null;
            }

            if ($leg['source'] === null && $leg['km'] === null && $calculable) {
                $pending++;
            }
        }

        return $pending;
    }

    /**
     * Marca el cálculo pendiente y despacha el job después del commit; en
     * FIN/CANC no se despacha. Sin nada calculable, `force` deja el estado
     * final (DONE/PARTIAL), p. ej. para "Calcular km".
     */
    public function schedule(TransportRoute $route, int $pending, bool $force = false, ?int $chargeOrganizationId = null, ?int $triggerBranchId = null): void
    {
        if (in_array($route->statusCode(), ['FIN', 'CANC'], true)) {
            return;
        }

        if ($pending > 0) {
            $route->forceFill([
                'km_calc_status' => TransportRoute::KM_PENDING,
                'km_calc_version' => $route->version,
                'km_calc_requested_at' => now(),
                'km_calc_finished_at' => null,
                'km_calc_message' => null,
            ])->save();

            CalculateRouteKmJob::dispatch($route->id, (int) $route->version, $chargeOrganizationId, $triggerBranchId)->afterCommit();

            return;
        }

        if ($force || $route->km_calc_status === TransportRoute::KM_PENDING) {
            $route->forceFill([
                'km_calc_status' => $this->finalStatus($this->planFor($route)),
                'km_calc_finished_at' => now(),
            ])->save();
        }
    }

    /**
     * Recalcula sin subir la versión (no es una edición del usuario): al
     * confirmar la ubicación de una sede (T072) o desde el job.
     */
    public function recalculateWithoutBump(int $routeId, ?int $chargeOrganizationId = null, ?int $triggerBranchId = null): void
    {
        DB::transaction(function () use ($routeId, $chargeOrganizationId, $triggerBranchId) {
            $route = TransportRoute::query()->whereKey($routeId)->lockForUpdate()->first();

            if ($route === null || ! in_array($route->statusCode(), ['BOR', 'CONF', 'EJEC'], true)) {
                return;
            }

            $pending = $this->invalidate($route);
            CollectionRouteEditor::refreshTotals($route, null, bumpVersion: false);
            $this->schedule($route->fresh(), $pending, force: true, chargeOrganizationId: $chargeOrganizationId, triggerBranchId: $triggerBranchId);
        });
    }

    /**
     * Escribe el resultado del job bajo `lockForUpdate()` y con la versión
     * intacta; descarta si cambió. Solo tramos que siguen por calcular y con
     * los mismos extremos (R4).
     *
     * @param  array<string, array{leg: RouteLeg, signature: string}>  $results
     */
    public function applyResults(int $routeId, int $version, array $results, ?string $message, string $provider): bool
    {
        return DB::transaction(function () use ($routeId, $version, $results, $message, $provider) {
            $route = TransportRoute::query()->whereKey($routeId)->lockForUpdate()->first();

            if ($route === null || (int) $route->version !== $version || in_array($route->statusCode(), ['FIN', 'CANC'], true)) {
                return false;
            }

            $plan = $this->planFor($route);
            $stopsById = collect($plan['points'])->pluck('stop')->filter()->keyBy('id');

            foreach ($plan['legs'] as $leg) {
                $result = $results[$leg['key']] ?? null;

                if ($result === null || $leg['source'] !== null || $leg['km'] !== null || $leg['from'] === null || $leg['to'] === null
                    || $this->signature($provider, $leg['from'], $leg['to']) !== $result['signature']) {
                    continue;
                }

                $prefix = $leg['key'] === 'return' ? 'return_leg' : 'leg';
                $this->writeLeg($route, $stopsById, $leg['key'], [
                    $prefix.'_km' => $result['leg']->km(),
                    $prefix.'_km_source' => TransportRouteStop::KM_CALCULATED,
                    $prefix.'_duration_seconds' => $result['leg']->durationSeconds,
                    $prefix.'_geometry' => $result['leg']->geometry,
                    $prefix.'_km_signature' => $result['signature'],
                    $prefix.'_km_provider' => $provider,
                    $prefix.'_calculated_at' => now(),
                ]);
            }

            CollectionRouteEditor::refreshTotals($route, null, bumpVersion: false);
            $route->refresh();
            $route->forceFill([
                'km_calc_status' => $this->finalStatus($this->planFor($route)),
                'km_calc_finished_at' => now(),
                'km_calc_message' => $message,
            ])->save();

            return true;
        });
    }

    /**
     * Revisión 2026-11-10 (R4): ¿queda un tramo por calcular (sin km, no
     * manual, con los dos extremos confirmados) cuya firma vigente no es la
     * que el job intentó? Pasa si una sede se reconfirmó mientras el job
     * corría. Un tramo intentado con la misma firma que el proveedor no pudo
     * calcular (sin vía) no cuenta: no se reencola en bucle.
     *
     * @param  array<string, string>  $attempted  clave del tramo => firma intentada
     */
    public function hasStaleLegs(int $routeId, int $version, array $attempted, string $provider): bool
    {
        $route = TransportRoute::query()->find($routeId);

        if ($route === null || (int) $route->version !== $version || ! in_array($route->statusCode(), ['BOR', 'CONF', 'EJEC'], true)) {
            return false;
        }

        foreach ($this->planFor($route)['legs'] as $leg) {
            if ($leg['source'] !== null || $leg['km'] !== null || $leg['from'] === null || $leg['to'] === null) {
                continue;
            }

            if (($attempted[$leg['key']] ?? null) !== $this->signature($provider, $leg['from'], $leg['to'])) {
                return true;
            }
        }

        return false;
    }

    /** Estado final de un cálculo que no pudo hacerse (caída, cuota, sin clave), con los km intactos. */
    public function markStatus(int $routeId, int $version, string $status, ?string $message): void
    {
        DB::transaction(function () use ($routeId, $version, $status, $message) {
            $route = TransportRoute::query()->whereKey($routeId)->lockForUpdate()->first();

            if ($route === null || (int) $route->version !== $version) {
                return;
            }

            $route->forceFill(['km_calc_status' => $status, 'km_calc_message' => $message, 'km_calc_finished_at' => now()])->save();
        });
    }

    /**
     * FR-011: sedes del recorrido sin ubicación confirmada, con su papel y si
     * el actor puede confirmarlas (`BranchGeolocationPolicy`). Al vuelo, no se
     * guardan.
     *
     * @param  array{points: list<array<string, mixed>>}  $plan
     * @return list<array{branch_id: int, name: string, role: string, stop_id: int|null, location_status: string, can_confirm: bool}>
     */
    public function missingLocations(array $plan, ?User $actor): array
    {
        $policy = app(BranchGeolocationPolicy::class);
        $missing = [];

        foreach ($plan['points'] as $point) {
            if ($point['role'] === 'END' || $point['branch'] === null || $point['point'] !== null) {
                continue;
            }

            /** @var Branch $branch */
            $branch = $point['branch'];
            $missing[] = [
                'branch_id' => $branch->id,
                'name' => $branch->name,
                'role' => $point['role'],
                'stop_id' => $point['stop']?->id,
                'location_status' => $branch->location_status ?? Branch::LOCATION_NONE,
                'can_confirm' => $actor !== null && $policy->canConfirm($actor, $branch),
            ];
        }

        return $missing;
    }

    /**
     * DONE si no falta ningún tramo; si no, PARTIAL (faltan coordenadas, un
     * punto sin vía o un MANUAL vacío).
     *
     * Revisión 2026-11-10: mismo criterio que `km_is_partial`
     * (`CollectionRouteLoadCalculator`). Un tramo sin km es un faltante,
     * también si es MANUAL; el regreso sin km solo lo es con la base
     * confirmada o si es MANUAL (`returnLegMissing()`).
     */
    public function finalStatus(array $plan): string
    {
        foreach ($plan['legs'] as $leg) {
            $missing = $leg['key'] === 'return'
                ? CollectionRouteLoadCalculator::returnLegMissing($leg['km'], $leg['source'], $leg['to'] !== null)
                : $leg['km'] === null;

            if ($missing) {
                return TransportRoute::KM_PARTIAL;
            }
        }

        return TransportRoute::KM_DONE;
    }

    /** @return array<string, mixed> */
    private static function clearedLeg(string $key): array
    {
        $prefix = $key === 'return' ? 'return_leg' : 'leg';
        $columns = [$prefix.'_km' => null, $prefix.'_km_source' => null];

        foreach (self::CALC_COLUMNS as $suffix) {
            $columns[$prefix.$suffix] = null;
        }

        return $columns;
    }

    /**
     * @param  Collection<int, TransportRouteStop>  $stopsById
     * @param  array<string, mixed>  $attributes
     */
    private function writeLeg(TransportRoute $route, Collection $stopsById, string $key, array $attributes): void
    {
        if ($key === 'return') {
            $route->forceFill($attributes)->save();

            return;
        }

        $stopsById->get((int) substr($key, 5))?->forceFill($attributes)->save();
    }
}
