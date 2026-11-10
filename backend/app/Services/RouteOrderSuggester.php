<?php

namespace App\Services;

use App\Http\Resources\CollectionRouteResource;
use App\Models\Branch;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Data\GeoPoint;
use App\Services\Geo\Data\OptimizationProblem;
use App\Services\Geo\Data\OptimizationShipment;
use App\Services\Geo\Exceptions\GeoRequestRejected;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Spec 012b (US4, FR-016 a FR-018, research R1.4/R9): "Sugerir orden". NO
 * guarda nada: arma el problema (VROOM `shipments`: recogida en la sede,
 * entrega en la planta de su descargue asignado), llama al optimizador y
 * devuelve la propuesta en el formato del `PUT`, que el front acepta o
 * descarta. Aceptarla en Confirmado es reprogramar (FR-019, la 012).
 *
 *   - incluibles: sede confirmada, con descargue asignado y planta
 *     confirmada; las demás al final, marcadas (FR-018). P2: el descargue en
 *     una planta sin ubicación y sus recolecciones quedan fuera, detrás de
 *     ellas;
 *   - P4: la propuesta puede agregar o juntar visitas a una planta
 *     (`unload_changes`), y los descargues nuevos traen `id: null`;
 *   - VROOM no explica lo que no cumple: la propuesta se evalúa aquí (ETA con
 *     la `arrival` de cada paso del optimizador, franjas y carga a bordo) y
 *     lo informa en `issues` (US4-4);
 *   - revisión 2026-11-10: no llama al servicio de rutas. km propuesto =
 *     resumen de VROOM; km actual = km guardados del recorrido si están
 *     completos y cubren las mismas paradas; si no, "sin dato"
 *     (`km_comparison`);
 *   - `beforeOptimize`: el controlador verifica el optimizador y cobra el
 *     cupo diario recién con la propuesta elegible;
 *   - P7: sin la base confirmada no se propone; P8: el límite sale de
 *     `ORS_MAX_OPTIMIZATION_STOPS`.
 *
 * Solo coordenadas, tiempos y cantidades van al proveedor (FR-025).
 */
class RouteOrderSuggester
{
    public function __construct(private readonly RouteOptimizer $optimizer) {}

    /**
     * @return array<string, mixed>
     */
    public function suggest(TransportRoute $route, int $expectedVersion, bool $excludeMissingLocations = true, ?Closure $beforeOptimize = null): array
    {
        if ($expectedVersion !== (int) $route->version) {
            throw new CollectionRouteVersionConflict($route);
        }

        $route->loadMissing(['vehicle', 'startBranch', 'transportStatus']);

        if (! in_array($route->statusCode(), ['BOR', 'CONF'], true)) {
            throw new SuggestOrderRejected('STATUS', 'status', 'Sugerir orden solo aplica a recorridos en Borrador o Confirmado.');
        }

        $stops = TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->orderBy('stop_sequence')
            ->with(['transportSchedule.sourceBranch', 'transportSchedule.wasteServiceRequest:id,is_exclusive_service', 'transportSchedule.items', 'unloadBranch'])
            ->get();

        if (CollectionRouteResource::isExclusive($stops)) {
            throw new SuggestOrderRejected('EXCLUSIVE_SERVICE', 'stops', 'Un servicio exclusivo tiene un orden fijo: no aplica Sugerir orden.');
        }

        $base = $route->startBranch?->confirmedPoint();

        if ($base === null) {
            throw new SuggestOrderRejected('BASE_WITHOUT_LOCATION', 'start_branch_id', 'Confirme la ubicación de la base para sugerir un orden.');
        }

        $unloadsById = $stops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->keyBy('id');
        [$included, $excluded] = $this->classify($stops, $unloadsById);

        if ($excluded !== [] && ! $excludeMissingLocations) {
            throw new SuggestOrderRejected('MISSING_LOCATIONS', 'stops', 'Hay paradas sin ubicación confirmada.', [
                'missing_locations' => array_map(fn (array $entry) => ['stop_id' => $entry['stop']->id, 'code' => $entry['code']], $excluded),
            ]);
        }

        $max = $this->optimizer->maxTasks();

        if (count($included) > $max) {
            throw $this->tooManyStops($max, count($included));
        }

        if (count($included) < 2) {
            throw new SuggestOrderRejected('NOTHING_TO_OPTIMIZE', 'stops', 'Hacen falta al menos 2 recolecciones con ubicación confirmada.');
        }

        $capacityKg = $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityKg($route->vehicle);
        $capacityM3 = $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityM3($route->vehicle);
        $departure = ($route->departure_at ?? now())->copy();
        $end = $route->planned_end_at ?? $departure->copy()->addDay();

        if ($beforeOptimize !== null) {
            $beforeOptimize();
        }

        try {
            $result = $this->optimizer->optimize($this->problem($included, $base, $departure, $end, $capacityKg, $capacityM3));
        } catch (GeoRequestRejected $rejected) {
            if ($rejected->reason === GeoRequestRejected::TOO_MANY_STOPS) {
                throw $this->tooManyStops($max, count($included));
            }

            throw $rejected;
        }

        $proposal = $this->buildOrder($included, $excluded, $result->steps, $result->unassigned, $unloadsById);
        $evaluated = collect($proposal)->reject(fn (array $entry) => $entry['excluded'])->values();

        // Revisión 2026-11-10: sin llamadas extra al servicio de rutas (no
        // contaban en la cuota ni respetaban su disponibilidad). El propuesto
        // sale del resumen de VROOM; el actual, de los km GUARDADOS.
        [$kmProposed, $durationProposed] = $result->unassigned === [] && $result->distanceMeters !== null
            ? [round($result->distanceMeters / 1000, 2), $result->durationSeconds]
            : [null, null];
        $comparison = $this->comparison($route, $excluded, $result->unassigned, $kmProposed);
        $kmCurrent = $comparison['available'] ? round((float) $route->total_km, 2) : null;
        $durationCurrent = $comparison['available'] ? $route->total_duration_seconds : null;

        $issues = [
            ...$this->evaluate($evaluated, $capacityKg, $capacityM3),
            ...array_map(fn (int $index) => [
                'code' => 'UNASSIGNED_BY_OPTIMIZER',
                'transport_schedule_id' => $included[$index]['stop']->transport_schedule_id,
                'stop_id' => $included[$index]['stop']->id,
                'message' => 'El optimizador no pudo ubicarla cumpliendo franjas y capacidad; queda al final, seguida de su descargue.',
            ], $result->unassigned),
            ...array_map(fn (array $entry) => [
                'code' => $entry['code'],
                'transport_schedule_id' => $entry['stop']->transport_schedule_id,
                'stop_id' => $entry['stop']->id,
                'branch_id' => $entry['branch']?->id,
                'message' => self::exclusionMessage($entry['code']),
            ], $excluded),
        ];

        return [
            'based_on_version' => (int) $route->version,
            'stops' => array_map(fn (array $entry) => $entry['payload'], $proposal),
            'km_current' => $kmCurrent,
            'km_proposed' => $kmProposed,
            'km_difference' => $kmCurrent === null || $kmProposed === null ? null : round($kmProposed - $kmCurrent, 2),
            'duration_current_seconds' => $durationCurrent,
            'duration_proposed_seconds' => $durationProposed,
            'km_comparison' => $comparison,
            'compared_stops_count' => $evaluated->count(),
            'issues' => array_values($issues),
            'unload_changes' => $this->unloadChanges($stops, $proposal),
            'attribution' => $this->optimizer->attribution(),
        ];
    }

    /**
     * Revisión 2026-11-10: la comparación de km solo vale sobre el mismo
     * conjunto de paradas. Se omite ("sin dato") si los km guardados del
     * recorrido no están completos, si hay paradas excluidas o no asignadas,
     * o si el optimizador no devolvió distancia.
     *
     * @param  list<array<string, mixed>>  $excluded
     * @param  list<int>  $unassigned
     * @return array{available: bool, message: string|null}
     */
    private function comparison(TransportRoute $route, array $excluded, array $unassigned, ?float $kmProposed): array
    {
        $reason = match (true) {
            $route->total_km === null || (bool) $route->km_is_partial => 'Sin dato: los km guardados del recorrido no están completos.',
            $excluded !== [] || $unassigned !== [] => 'Sin dato: la propuesta no cubre las mismas paradas que el recorrido guardado.',
            $kmProposed === null => 'Sin dato: el optimizador no devolvió la distancia de la propuesta.',
            default => null,
        };

        return ['available' => $reason === null, 'message' => $reason];
    }

    /**
     * @param  Collection<int, TransportRouteStop>  $unloadsById
     * @return array{0: list<array{stop: TransportRouteStop, unload: TransportRouteStop, point: GeoPoint, plant: GeoPoint}>, 1: list<array{stop: TransportRouteStop, code: string, branch: Branch|null}>}
     */
    private function classify(Collection $stops, Collection $unloadsById): array
    {
        $included = [];
        $excluded = [];

        foreach ($stops as $stop) {
            if (! $stop->isPickup()) {
                continue;
            }

            $branch = $stop->transportSchedule?->sourceBranch;
            $point = $branch?->confirmedPoint();
            $unload = $stop->unload_stop_id === null ? null : $unloadsById->get($stop->unload_stop_id);
            $plant = $unload?->unloadBranch?->confirmedPoint();

            $code = match (true) {
                $point === null => 'EXCLUDED_PICKUP_WITHOUT_LOCATION',
                $unload === null => 'EXCLUDED_NO_UNLOAD_ASSIGNED',
                $plant === null => 'EXCLUDED_PLANT_WITHOUT_LOCATION',
                default => null,
            };

            if ($code === null) {
                $included[] = ['stop' => $stop, 'unload' => $unload, 'point' => $point, 'plant' => $plant];
            } else {
                $excluded[] = ['stop' => $stop, 'code' => $code, 'branch' => $code === 'EXCLUDED_PLANT_WITHOUT_LOCATION' ? $unload?->unloadBranch : $branch];
            }
        }

        return [$included, $excluded];
    }

    /**
     * @param  list<array{stop: TransportRouteStop, point: GeoPoint, plant: GeoPoint}>  $included
     */
    private function problem(array $included, GeoPoint $base, Carbon $departure, Carbon $end, ?float $capacityKg, ?float $capacityM3): OptimizationProblem
    {
        $dimensions = array_values(array_filter(['kg' => $capacityKg, 'm3' => $capacityM3], fn ($value) => $value !== null));
        $useKg = $capacityKg !== null;
        $useM3 = $capacityM3 !== null;
        $capacity = $dimensions === [] ? null : array_values(array_filter([
            $useKg ? (int) ceil($capacityKg) : null,
            $useM3 ? (int) ceil($capacityM3 * 1000) : null,
        ], fn ($value) => $value !== null));

        $service = (int) config('services.geo.pickup_service_minutes', 20) * 60;
        $setup = (int) config('services.geo.unload_service_minutes', 20) * 60;

        $shipments = array_map(function (array $entry) use ($capacity, $useKg, $useM3, $service, $setup, $departure, $end) {
            $load = self::load($entry['stop']);
            $amount = $capacity === null ? null : array_values(array_filter([
                $useKg ? (int) ceil($load['kg']) : null,
                $useM3 ? (int) ceil($load['m3'] * 1000) : null,
            ], fn ($value) => $value !== null));

            return new OptimizationShipment($entry['point'], $entry['plant'], $amount, $service, $setup, self::window($entry['stop'], $departure, $end));
        }, $included);

        return new OptimizationProblem($base, $base, [$departure->getTimestamp(), $end->getTimestamp()], $capacity, $shipments);
    }

    /**
     * Orden final: el del optimizador (entregas consecutivas en la misma
     * planta = un descargue), las no asignadas cada una con su descargue y,
     * al final, las excluidas (P2).
     *
     * @return list<array{payload: array<string, mixed>, point: GeoPoint|null, excluded: bool, type: string, stop: TransportRouteStop|null, plant_id: int|null, schedule_ids: list<int>}>
     */
    private function buildOrder(array $included, array $excluded, array $steps, array $unassigned, Collection $unloadsById): array
    {
        $used = [];
        $order = [];
        $pendingDeliveries = [];

        $unloadEntry = function (int $plantId, GeoPoint $point, bool $excluded, array $scheduleIds, ?int $arrival = null) use (&$used, $unloadsById): array {
            $existing = $unloadsById->first(fn (TransportRouteStop $stop) => (int) $stop->unload_branch_id === $plantId && ! isset($used[$stop->id]));

            if ($existing !== null) {
                $used[$existing->id] = true;
            }

            $payload = ['stop_type' => TransportRouteStop::TYPE_UNLOAD, 'id' => $existing?->id, 'unload_branch_id' => $plantId];

            if ($existing === null) {
                $payload['is_new'] = true;
            }

            if ($excluded) {
                $payload['excluded'] = true;
            }

            return ['payload' => $payload, 'point' => $point, 'excluded' => $excluded, 'type' => TransportRouteStop::TYPE_UNLOAD, 'stop' => $existing, 'plant_id' => $plantId, 'schedule_ids' => $scheduleIds, 'arrival' => $arrival];
        };

        $pickupEntry = fn (TransportRouteStop $stop, ?GeoPoint $point, bool $excluded, ?int $arrival = null) => [
            'payload' => [
                'stop_type' => TransportRouteStop::TYPE_PICKUP,
                'transport_schedule_id' => $stop->transport_schedule_id,
                'stop_id' => $stop->id,
                ...($excluded ? ['excluded' => true] : []),
            ],
            'point' => $point, 'excluded' => $excluded, 'type' => TransportRouteStop::TYPE_PICKUP, 'stop' => $stop, 'plant_id' => null, 'schedule_ids' => [], 'arrival' => $arrival,
        ];

        $flush = function () use (&$pendingDeliveries, &$order, $unloadEntry) {
            if ($pendingDeliveries === []) {
                return;
            }

            $first = $pendingDeliveries[0];
            $order[] = $unloadEntry((int) $first['unload']->unload_branch_id, $first['plant'], false, array_map(fn (array $entry) => (int) $entry['stop']->transport_schedule_id, $pendingDeliveries), $first['arrival'] ?? null);
            $pendingDeliveries = [];
        };

        foreach ($steps as $step) {
            if ($step['shipment'] === null || ! isset($included[$step['shipment']])) {
                continue;
            }

            $entry = $included[$step['shipment']];

            if ($step['type'] === 'pickup') {
                $flush();
                $order[] = $pickupEntry($entry['stop'], $entry['point'], false, $step['arrival'] ?? null);

                continue;
            }

            if ($pendingDeliveries !== [] && (int) $pendingDeliveries[0]['unload']->unload_branch_id !== (int) $entry['unload']->unload_branch_id) {
                $flush();
            }

            $pendingDeliveries[] = [...$entry, 'arrival' => $step['arrival'] ?? null];
        }

        $flush();

        foreach ($unassigned as $index) {
            $entry = $included[$index] ?? null;

            if ($entry !== null) {
                $order[] = $pickupEntry($entry['stop'], $entry['point'], false);
                $order[] = $unloadEntry((int) $entry['unload']->unload_branch_id, $entry['plant'], false, [(int) $entry['stop']->transport_schedule_id]);
            }
        }

        // FR-018/P2: las excluidas al final, agrupadas por su descargue.
        $byUnload = collect($excluded)->groupBy(fn (array $entry) => $entry['stop']->unload_stop_id ?? 0);

        foreach ($byUnload as $unloadId => $entries) {
            foreach ($entries as $entry) {
                $order[] = $pickupEntry($entry['stop'], $entry['stop']->transportSchedule?->sourceBranch?->confirmedPoint(), true);
            }

            $unload = $unloadId === 0 ? null : $unloadsById->get((int) $unloadId);

            if ($unload !== null) {
                $order[] = $unloadEntry((int) $unload->unload_branch_id, $unload->unloadBranch?->confirmedPoint() ?? new GeoPoint(0, 0), true, $entries->map(fn (array $entry) => (int) $entry['stop']->transport_schedule_id)->all());
            }
        }

        // Descargues en plantas sin ubicación que quedaron sin recolecciones.
        foreach ($unloadsById as $unload) {
            if (! isset($used[$unload->id]) && ! $unload->unloadBranch?->hasConfirmedLocation()) {
                $order[] = $unloadEntry((int) $unload->unload_branch_id, new GeoPoint(0, 0), true, []);
            }
        }

        return $order;
    }

    /**
     * ETA por parada (franjas) y carga a bordo (capacidad), sobre el orden
     * propuesto, con la misma lógica de `CollectionRouteLoadCalculator`: cada
     * recolección baja en el siguiente descargue que la incluye.
     *
     * Revisión 2026-11-10: la ETA es la `arrival` que devuelve el optimizador
     * para cada paso (sin llamar al servicio de rutas). Las no asignadas no
     * tienen ETA: ya se informan como UNASSIGNED_BY_OPTIMIZER.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function evaluate(Collection $entries, ?float $capacityKg, ?float $capacityM3): array
    {
        $issues = [];
        $onboard = [];

        foreach ($entries as $entry) {
            if ($entry['type'] === TransportRouteStop::TYPE_UNLOAD) {
                foreach ($entry['schedule_ids'] as $scheduleId) {
                    unset($onboard[$scheduleId]);
                }

                continue;
            }

            /** @var TransportRouteStop $stop */
            $stop = $entry['stop'];
            $arrival = $entry['arrival'];
            $windowEnd = $stop->transportSchedule?->pickup_window_end?->getTimestamp();

            if ($arrival !== null && $windowEnd !== null && $arrival > $windowEnd) {
                $issues[] = [
                    'code' => 'WINDOW_LATE',
                    'transport_schedule_id' => $stop->transport_schedule_id,
                    'stop_id' => $stop->id,
                    'eta' => Carbon::createFromTimestamp($arrival)->toJSON(),
                    'window_end' => Carbon::createFromTimestamp($windowEnd)->toJSON(),
                    'message' => sprintf('Llegaría a las %s, después de su franja (hasta las %s).', self::bogotaTime($arrival), self::bogotaTime($windowEnd)),
                ];
            }

            $load = self::load($stop);
            $onboard[(int) $stop->transport_schedule_id] = $load;

            foreach ([['kg', $capacityKg, 'KG', 'missing_weight', 'peso', 'kg'], ['m3', $capacityM3, 'M3', 'missing_volume', 'volumen', 'm³']] as [$key, $capacity, $suffix, $missingKey, $label, $unit]) {
                if ($capacity === null) {
                    continue;
                }

                if ($load[$missingKey]) {
                    $issues[] = ['code' => "CAPACITY_NOT_VERIFIED_{$suffix}", 'transport_schedule_id' => $stop->transport_schedule_id, 'stop_id' => $stop->id, 'message' => "Sin dato de {$label}: no se verificó la capacidad en {$unit}."];
                }

                $total = array_sum(array_column($onboard, $key));

                if ($total > $capacity) {
                    $issues[] = ['code' => "CAPACITY_EXCEEDED_{$suffix}", 'transport_schedule_id' => $stop->transport_schedule_id, 'stop_id' => $stop->id, 'message' => sprintf('La carga a bordo supera la capacidad en %s (%s de %s).', $unit, round($total, 3), round($capacity, 3))];
                }
            }
        }

        return $issues;
    }

    /**
     * @param  Collection<int, TransportRouteStop>  $stops
     * @param  list<array<string, mixed>>  $proposal
     * @return list<array{unload_branch_id: int, visits_current: int, visits_proposed: int}>
     */
    private function unloadChanges(Collection $stops, array $proposal): array
    {
        $current = $stops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->countBy(fn (TransportRouteStop $stop) => (int) $stop->unload_branch_id);
        $proposed = collect($proposal)->where('type', TransportRouteStop::TYPE_UNLOAD)->countBy(fn (array $entry) => (int) $entry['plant_id']);
        $changes = [];

        foreach ($current->keys()->merge($proposed->keys())->unique()->sort()->values() as $plantId) {
            if ($current->get($plantId, 0) !== $proposed->get($plantId, 0)) {
                $changes[] = ['unload_branch_id' => (int) $plantId, 'visits_current' => $current->get($plantId, 0), 'visits_proposed' => $proposed->get($plantId, 0)];
            }
        }

        return $changes;
    }

    /** @return array{kg: float, m3: float, missing_weight: bool, missing_volume: bool} */
    private static function load(TransportRouteStop $stop): array
    {
        $items = $stop->transportSchedule?->items ?? collect();

        return [
            'kg' => (float) $items->sum(fn (TransportScheduleItem $item) => (float) ($item->estimated_weight_kg ?? 0)),
            'm3' => (float) $items->sum(fn (TransportScheduleItem $item) => (float) ($item->estimated_volume_m3 ?? 0)),
            'missing_weight' => $items->contains(fn (TransportScheduleItem $item) => $item->estimated_weight_kg === null),
            'missing_volume' => $items->contains(fn (TransportScheduleItem $item) => $item->estimated_volume_m3 === null),
        ];
    }

    /** @return list<array{0: int, 1: int}> franja de la 012; sin franja, sin restricción (supuesto de la spec) */
    private static function window(TransportRouteStop $stop, Carbon $departure, Carbon $end): array
    {
        $start = $stop->transportSchedule?->pickup_window_start;
        $finish = $stop->transportSchedule?->pickup_window_end;

        if ($start === null && $finish === null) {
            return [];
        }

        return [[($start ?? $departure)->getTimestamp(), ($finish ?? $end)->getTimestamp()]];
    }

    private function tooManyStops(int $max, int $count): SuggestOrderRejected
    {
        return new SuggestOrderRejected('TOO_MANY_STOPS', 'stops', "Sugerir orden admite hasta {$max} recolecciones con ubicación (este recorrido tiene {$count}).");
    }

    private static function exclusionMessage(string $code): string
    {
        return match ($code) {
            'EXCLUDED_PICKUP_WITHOUT_LOCATION' => 'La sede no tiene ubicación confirmada; queda al final.',
            'EXCLUDED_NO_UNLOAD_ASSIGNED' => 'La recolección no tiene un descargue posterior asignado; queda al final.',
            default => 'La planta de su descargue no tiene ubicación confirmada; queda al final con su descargue.',
        };
    }

    private static function bogotaTime(int $timestamp): string
    {
        return Carbon::createFromTimestamp($timestamp)->setTimezone('America/Bogota')->format('H:i');
    }
}
