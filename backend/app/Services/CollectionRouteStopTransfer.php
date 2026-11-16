<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Models\ManifestLoad;
use App\Models\PlantReceptionSchedule;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReceptionGroupItem;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Spec 016 (US2, decisión 1, aclaraciones 6 y 8; FR-004, FR-012b; research
 * R3, R4, R9; contracts "POST /collection-routes/{route}/transfer-stops"):
 * pasa recolecciones pendientes de un recorrido Confirmado o En ruta a otro
 * recorrido de la MISMA organización en Borrador, Confirmado o En ruta.
 *
 *   - Elegibles: paradas PICKUP del origen en PENDING, sin ninguna marca (ni
 *     anulada), sin `executed_by` ni resultado, sin manifiesto (ni anulado) y
 *     sin recepción ni línea de descargue declarada. Si no: 422
 *     `STOP_NOT_TRANSFERABLE` con `stop_ids` (también las que no son del
 *     origen: así no se filtra si existen, IDOR).
 *   - Destino no disponible (no existe, es el mismo, otra organización, no es
 *     gestionable por el actor, FIN o CANC): 422 `TARGET_NOT_AVAILABLE`, con
 *     la misma respuesta en todos los casos para no filtrar si el recorrido
 *     existe (mismo criterio que `UNAVAILABLE_SERVICE_REQUEST_MESSAGE`).
 *   - La fila de la parada se MUEVE (UPDATE de `transport_route_id`); nunca
 *     se borra ni se recrea.
 *       - Destino BOR o CONF: al final de las recolecciones del destino (antes
 *         de sus descargues finales) y su descargue lo asigna
 *         `CollectionRouteEditor::assignUnloads()`. En CONF, sin descargue
 *         compatible, 422 `NO_PENDING_COMPATIBLE_UNLOAD` (FR-020).
 *       - Destino EJEC: justo antes del primer descargue PENDING compatible
 *         (`CollectionRouteEditor::chooseUnload()`); si no hay, 422
 *         `NO_PENDING_COMPATIBLE_UNLOAD`. Planta de otro gestor: 422
 *         `PLANT_NOT_TREATMENT_BRANCH` (aclaración 16 de la 015).
 *   - Programación: recursos del destino y su estado, por el workflow.
 *   - Solicitudes de Descargue (aclaración 8, R3): en el origen se desactivan
 *     las líneas de la programación; en el destino (CONF o EJEC) se agregan
 *     (`UnloadRequestAutomationService::appendPickupToRoute()`). Ni se
 *     devuelve la aprobación ni se anula la cita. NO usa `syncForRoute`.
 *   - Renumera, recalcula totales y km (012b, en segundo plano) y sube la
 *     versión de los dos recorridos. Un origen vacío conserva su estado.
 *
 * Concurrencia (R4): dentro de la transacción se bloquean primero las
 * solicitudes de los dos recorridos (mismo orden que el editor y la
 * cancelación del Generador) y luego los DOS recorridos en orden de id
 * ascendente, sea cual sea el origen. Dos traspasos cruzados (A->B y B->A)
 * piden los candados en el mismo orden: el segundo espera, no hay deadlock.
 * Un deadlock residual lo traduce el controlador a 409.
 */
class CollectionRouteStopTransfer
{
    public const STOP_NOT_TRANSFERABLE = 'STOP_NOT_TRANSFERABLE';

    public const TARGET_NOT_AVAILABLE = 'TARGET_NOT_AVAILABLE';

    public const NO_PENDING_COMPATIBLE_UNLOAD = 'NO_PENDING_COMPATIBLE_UNLOAD';

    public const PICKUP_WINDOW_DATE_MISMATCH = 'PICKUP_WINDOW_DATE_MISMATCH';

    /** T020 (B1): el workflow de la organización no tiene la transición al estado del destino. */
    public const SCHEDULE_TRANSITION_NOT_CONFIGURED = 'SCHEDULE_TRANSITION_NOT_CONFIGURED';

    /** Aclaración 13: motivo con que se cancela la UR del origen que queda vacía. */
    public const EMPTY_UNLOAD_REQUEST_REASON = 'Las recolecciones de esta planta se traspasaron a otro recorrido.';

    public const SOURCE_STATUSES = ['CONF', 'EJEC'];

    public const TARGET_STATUSES = ['BOR', 'CONF', 'EJEC'];

    /** Advertencias del traspaso: capacidad del destino. */
    public const WARNING_CODES = ['CAPACITY_EXCEEDED_KG', 'CAPACITY_EXCEEDED_M3'];

    public const INPUT_FIELDS = ['expected_version', 'target_route_id', 'target_expected_version', 'stop_ids', 'reason'];

    /** Columnas del tramo que llega a la parada: cambia de recorrido, se recalcula (012b). */
    private const LEG_RESET = [
        'leg_km' => null, 'leg_km_source' => null, 'leg_duration_seconds' => null, 'leg_geometry' => null,
        'leg_km_signature' => null, 'leg_km_provider' => null, 'leg_calculated_at' => null,
    ];

    /**
     * @param  array<string, mixed>  $input
     * @return array{source: TransportRoute, target: TransportRoute, stop_ids: list<int>, schedule_ids: list<int>, source_status: string, target_status: string, reason: string, warnings: list<array<string, mixed>>, cancelled_unload_requests: list<UnloadRequest>, generator_changes: array<int, list<string>>, unload_requests_lines_removed: list<int>, unload_requests_lines_added: list<int>}
     */
    public static function transfer(TransportRoute $source, array $input, User $actor): array
    {
        $data = Validator::make($input, [
            'expected_version' => ['required', 'integer'],
            'target_route_id' => ['required', 'integer'],
            'target_expected_version' => ['required', 'integer'],
            'stop_ids' => ['required', 'array', 'min:1', 'max:'.CollectionRouteEditor::MAX_STOPS],
            'stop_ids.*' => ['required', 'integer', 'distinct'],
            'reason' => ['required', 'string', 'min:3', 'max:2000'],
        ], [
            'reason.required' => 'Indique el motivo del traspaso.',
        ])->validate();

        $stopIds = array_map('intval', $data['stop_ids']);
        $reason = trim((string) $data['reason']);
        $target = self::availableTarget($source, (int) $data['target_route_id'], $actor);

        $result = DB::transaction(function () use ($source, $target, $data, $stopIds, $reason, $actor) {
            CollectionRouteEditor::lockServiceRequests(null, self::serviceRequestIds([$source->id, $target->id]));

            $versions = [$source->id => $data['expected_version'], $target->id => $data['target_expected_version']];
            ksort($versions);
            $locked = [];

            foreach ($versions as $routeId => $version) {
                $locked[$routeId] = CollectionRouteEditor::lockAndCheckVersion($routeId === $source->id ? $source : $target, $version);
            }

            $lockedSource = $locked[$source->id];
            $lockedTarget = $locked[$target->id];
            $sourceStatus = $lockedSource->statusCode();
            $targetStatus = $lockedTarget->statusCode();

            if (! in_array($sourceStatus, self::SOURCE_STATUSES, true)) {
                throw CodedUnprocessable::because(
                    CollectionRouteReassignment::ROUTE_NOT_REASSIGNABLE,
                    'status',
                    'Solo se traspasan recolecciones de un recorrido Confirmado o En ruta.',
                    ['status' => $sourceStatus],
                );
            }

            if (! in_array($targetStatus, self::TARGET_STATUSES, true)) {
                throw self::targetNotAvailable();
            }

            $moving = self::transferableStops($lockedSource, $stopIds);
            self::assertPickupWindowDate($moving, $lockedTarget);
            $targetStops = TransportRouteStop::query()->where('transport_route_id', $lockedTarget->id)->orderBy('stop_sequence')->get();

            self::assertExclusive($targetStops, $moving);

            $ordered = $targetStatus === 'EJEC'
                ? self::placeInRoute($lockedTarget, $targetStops, $moving)
                : self::placeAfterLastPickup($targetStops, $moving);

            foreach ($moving as $stop) {
                $stop->forceFill([
                    ...self::LEG_RESET,
                    'transport_route_id' => $lockedTarget->id,
                    'tenant_organization_id' => $lockedTarget->organization_id,
                    'unload_stop_id' => $targetStatus === 'EJEC' ? $stop->unload_stop_id : null,
                ])->save();
            }

            self::renumber($ordered);
            self::renumber(TransportRouteStop::query()->where('transport_route_id', $lockedSource->id)->orderBy('stop_sequence')->get()->all());

            if ($targetStatus !== 'EJEC') {
                self::assignUnloads($lockedTarget, $targetStatus, $moving);
            }

            // Revisión de código (consultas): los descargues del destino ya
            // están cargados; solo se consulta uno si no estuviera.
            $targetUnloads = $targetStops->filter(fn (TransportRouteStop $stop) => ! $stop->isPickup())->keyBy('id');

            // Spec 016 (US5, R8): qué cambia para cada Generador y qué UR de
            // cada planta pierde o recibe líneas, para los avisos.
            $generatorChanges = [];
            $linesRemoved = [];
            $linesAdded = [];
            // Aclaración 28: UR del origen de cada programación movida y su Generador.
            $scheduleUnloadRequests = [];
            $scheduleGenerators = [];

            foreach ($moving as $stop) {
                // La programación (con su estado) ya viene cargada de
                // `transferableStops()`; `assignUnloads()` deja el descargue
                // en la misma instancia de la parada.
                $schedule = $stop->transportSchedule;
                $previous = $schedule->only([...CollectionRouteReassignment::RESOURCE_FIELDS, 'scheduled_pickup_at']);
                $scheduleUnloadRequests[(int) $schedule->id] = self::activeUnloadRequestIds($schedule);
                $scheduleGenerators[(int) $schedule->id] = (int) $schedule->wasteServiceRequest?->organization_id;
                $linesRemoved = [...$linesRemoved, ...$scheduleUnloadRequests[(int) $schedule->id]];
                self::moveSchedule($schedule, $lockedTarget, $targetStatus, $stop, $actor);
                // Aclaración 16 (T020): con destino Borrador no se avisa ahora;
                // el Generador recibe el aviso normal al confirmarse el destino.
                if ($targetStatus !== 'BOR') {
                    $generatorChanges[(int) $schedule->id] = self::generatorChanges($previous, $schedule);
                }

                // Aclaración 8 (R3): salen del origen y entran al destino sin
                // devolver la aprobación ni anular la cita.
                UnloadRequestAutomationService::deactivateLinesForSchedule($schedule);

                if ($targetStatus !== 'BOR' && $stop->unload_stop_id !== null) {
                    $unloadStop = $targetUnloads->get((int) $stop->unload_stop_id) ?? TransportRouteStop::query()->findOrFail($stop->unload_stop_id);
                    $linesAdded[] = (int) UnloadRequestAutomationService::appendPickupToRoute($lockedTarget, $stop, $unloadStop, $actor)->id;
                }
            }

            // Aclaración 13: la UR del origen que quedó sin líneas activas
            // (T020, B2: solo de las que este traspaso quitó líneas) se
            // cancela por el camino normal (`cancelUnloadRequest()`), que
            // también libera su cita. El traspaso ya autorizó al actor
            // (`CollectionRoutePolicy::manage`), como la cancelación de una
            // recolección en `CollectionRouteLifecycle`.
            //
            // Aclaración 28: el Generador que recibe el aviso del traspaso
            // (destino no Borrador, aclaración 16) lee ahí que se canceló la
            // cita ya notificada (Programada); no recibe además el correo
            // aparte de la cita cancelada. Los demás destinatarios, igual.
            $candidateIds = array_values(array_unique($linesRemoved));
            $appointments = PlantReceptionSchedule::query()
                ->whereIn('unload_request_id', $candidateIds)
                ->where('is_active', true)
                ->get(['id', 'unload_request_id', 'status'])
                ->keyBy('unload_request_id');
            $notifiedAppointmentIds = $appointments->filter(fn (PlantReceptionSchedule $appointment) => $appointment->status === PlantReceptionSchedule::STATUS_SCHEDULED)->keys()->map(fn ($id) => (int) $id)->all();
            $silenced = [];

            foreach (array_keys($generatorChanges) as $scheduleId) {
                foreach (array_intersect($scheduleUnloadRequests[$scheduleId], $notifiedAppointmentIds) as $unloadRequestId) {
                    $silenced[$unloadRequestId][] = $scheduleGenerators[$scheduleId];
                }
            }

            $cancelledUnloadRequests = UnloadRequestAutomationService::cancelEmptyForRoute($lockedSource, $candidateIds, $actor, self::EMPTY_UNLOAD_REQUEST_REASON, authorizeActor: false, silencedGeneratorsByUnloadRequest: array_map(fn (array $ids) => array_values(array_unique($ids)), $silenced));
            $cancelledIds = array_map(fn (UnloadRequest $unloadRequest) => (int) $unloadRequest->id, $cancelledUnloadRequests);
            $receptionCancelledScheduleIds = array_values(array_filter(
                array_keys($generatorChanges),
                fn (int $scheduleId) => array_intersect($scheduleUnloadRequests[$scheduleId], $cancelledIds, $notifiedAppointmentIds) !== [],
            ));

            $km = app(RouteKmService::class);

            foreach ([$lockedSource, $lockedTarget] as $route) {
                $pendingLegs = $km->invalidate($route);
                CollectionRouteEditor::refreshTotals($route, $actor, bumpVersion: true);
                $km->schedule($route, $pendingLegs);
            }

            $freshTarget = $lockedTarget->fresh();

            return [
                'source' => $lockedSource->fresh(),
                'target' => $freshTarget,
                'stop_ids' => $moving->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
                'schedule_ids' => $moving->pluck('transport_schedule_id')->map(fn ($id) => (int) $id)->values()->all(),
                'source_status' => $sourceStatus,
                'target_status' => $targetStatus,
                'reason' => $reason,
                'warnings' => CollectionRouteReassignment::warnings($freshTarget, self::WARNING_CODES),
                // Aclaración 13: avisada a la planta como cancelada (T017-T018).
                'cancelled_unload_requests' => $cancelledUnloadRequests,
                // Aclaración 28: de las canceladas, las que liberaron una cita (para la planta)...
                'cancelled_with_appointment' => array_values(array_intersect($cancelledIds, $appointments->keys()->map(fn ($id) => (int) $id)->all())),
                // ... y qué programaciones movidas llevan la cita cancelada en el correo del Generador.
                'reception_cancelled_schedule_ids' => $receptionCancelledScheduleIds,
                'generator_changes' => $generatorChanges,
                // La cancelada se avisa como tal, no además como "perdió líneas".
                'unload_requests_lines_removed' => array_values(array_diff(array_unique($linesRemoved), array_map(fn (UnloadRequest $unloadRequest) => (int) $unloadRequest->id, $cancelledUnloadRequests))),
                'unload_requests_lines_added' => array_values(array_unique($linesAdded)),
            ];
        });

        // Spec 016 (US5, decisión 4, R8): avisos, ya confirmada la transacción.
        CollectionRouteReassignmentNotifier::afterTransfer($result['generator_changes'], $result['unload_requests_lines_removed'], $result['unload_requests_lines_added'], $result['cancelled_unload_requests'], $result['reception_cancelled_schedule_ids'], $result['cancelled_with_appointment']);

        return $result;
    }

    /**
     * R8: UR vigentes (de los estados que el traspaso toca) con líneas
     * activas de la programación, antes de desactivarlas.
     *
     * @return list<int>
     */
    private static function activeUnloadRequestIds(TransportSchedule $schedule): array
    {
        return UnloadRequest::query()
            ->where('is_active', true)
            ->whereHas('unloadRequestStatus', fn ($query) => $query->whereNotIn('code', UnloadRequest::CLOSED_STATUSES))
            ->whereHas('items', fn ($query) => $query->where('is_active', true)->whereIn('transport_schedule_item_id', $schedule->items()->withTrashed()->select('id')))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * R8: etiquetas de lo que cambió para el Generador (decisión 4): siempre
     * el recorrido y, si cambian, la fecha, el vehículo, el conductor o el
     * auxiliar (`CollectionRouteLifecycle::GENERATOR_RELEVANT_CHANGES`).
     *
     * @param  array<string, mixed>  $previous
     * @return list<string>
     */
    private static function generatorChanges(array $previous, TransportSchedule $moved): array
    {
        $changes = [CollectionRouteReassignmentNotifier::ROUTE_CHANGE_LABEL];
        $previousPickup = $previous['scheduled_pickup_at'] ?? null;

        if (($previousPickup?->toJSON()) !== $moved->scheduled_pickup_at?->toJSON()) {
            $changes[] = CollectionRouteLifecycle::GENERATOR_RELEVANT_CHANGES['scheduled_pickup_at'];
        }

        foreach (CollectionRouteReassignment::RESOURCE_FIELDS as $field) {
            if ((int) ($previous[$field] ?? 0) !== (int) ($moved->{$field} ?? 0)) {
                $changes[] = CollectionRouteReassignmentNotifier::resourceChangeLabel($field, $moved->{$field});
            }
        }

        return $changes;
    }

    /**
     * Destino: un recorrido (TRIP) de la misma organización que el origen,
     * distinto de él y que el actor puede gestionar. Mismo 422 en todos los
     * casos (no se filtra si existe en otra organización).
     */
    private static function availableTarget(TransportRoute $source, int $targetId, User $actor): TransportRoute
    {
        $target = TransportRoute::query()->trips()->find($targetId);

        if ($target === null
            || (int) $target->id === (int) $source->id
            || (int) $target->organization_id !== (int) $source->organization_id
            || ! app(CollectionRoutePolicy::class)->manage($actor, $target)) {
            throw self::targetNotAvailable();
        }

        return $target;
    }

    private static function targetNotAvailable(): CodedUnprocessable
    {
        return CodedUnprocessable::because(
            self::TARGET_NOT_AVAILABLE,
            'target_route_id',
            'El recorrido destino no está disponible: debe ser otro recorrido de su organización en Borrador, Confirmado o En ruta.',
        );
    }

    /**
     * @param  list<int>  $routeIds
     * @return list<int>
     */
    private static function serviceRequestIds(array $routeIds): array
    {
        return TransportSchedule::withTrashed()
            ->whereIn('id', TransportRouteStop::query()->whereIn('transport_route_id', $routeIds)->whereNotNull('transport_schedule_id')->select('transport_schedule_id'))
            ->pluck('waste_service_request_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * R4: las paradas pedidas, releídas con el origen ya bloqueado y en su
     * orden en el origen. 422 `STOP_NOT_TRANSFERABLE` con las que no cumplen
     * (en el orden en que se pidieron).
     *
     * @param  list<int>  $stopIds
     * @return Collection<int, TransportRouteStop>
     */
    private static function transferableStops(TransportRoute $source, array $stopIds): Collection
    {
        $stops = TransportRouteStop::query()
            ->where('transport_route_id', $source->id)
            ->whereIn('id', $stopIds)
            ->with(['transportSchedule.transportStatus', 'transportSchedule.wasteServiceRequest', 'transportSchedule.items'])
            ->orderBy('stop_sequence')
            ->get();

        $eligible = array_flip(self::eligibleStopIds($stops));

        $blocked = array_values(array_filter($stopIds, fn (int $id) => ! isset($eligible[$id])));

        if ($blocked !== []) {
            throw CodedUnprocessable::because(
                self::STOP_NOT_TRANSFERABLE,
                'stop_ids',
                'Solo se traspasan recolecciones pendientes de este recorrido, sin marcas de llegada o salida, resultado, manifiesto ni recepción.',
                ['stop_ids' => $blocked],
            );
        }

        return $stops->values();
    }

    /**
     * R4 (contracts "POST /collection-routes/{route}/transfer-stops"): de las
     * paradas dadas, las que se pueden traspasar. Regla ÚNICA: la usan
     * `transferableStops()` y el campo `transferable` de
     * `CollectionRouteResource`. Recolección PENDING, sin `executed_by`,
     * `executed_at` ni resultado, con programación en BOR/CONF/EJEC, sin
     * ninguna marca (ni anulada), sin manifiesto (ni anulado ni borrado) y
     * sin recepción ni línea de grupo de recepción. No mira el estado del
     * recorrido (ver `SOURCE_STATUSES`). Consultas acotadas: una por tipo de
     * evidencia, sin importar cuántas paradas lleguen.
     *
     * @param  EloquentCollection<int, TransportRouteStop>  $stops
     * @return list<int>
     */
    public static function eligibleStopIds(EloquentCollection $stops): array
    {
        $pickups = $stops->filter(fn (TransportRouteStop $stop) => $stop->isPickup()
            && ($stop->execution_status ?? TransportRouteStop::STATUS_PENDING) === TransportRouteStop::STATUS_PENDING
            && $stop->executed_by === null
            && $stop->executed_at === null
            && $stop->not_collected_reason === null);

        if ($pickups->isEmpty()) {
            return [];
        }

        $pickups->loadMissing('transportSchedule.transportStatus:id,code');
        $candidateIds = $pickups->pluck('id')->all();
        $scheduleIds = $pickups->pluck('transport_schedule_id')->filter()->all();

        $withCheckpoint = TransportRouteCheckpoint::query()->whereIn('transport_route_stop_id', $candidateIds)->pluck('transport_route_stop_id')->map(fn ($id) => (int) $id)->all();
        $manifests = ManifestLoad::withTrashed()
            ->where(fn ($query) => $query->whereIn('transport_route_stop_id', $candidateIds)->orWhereIn('transport_schedule_id', $scheduleIds))
            ->get(['transport_route_stop_id', 'transport_schedule_id']);
        $manifestedStops = $manifests->pluck('transport_route_stop_id')->filter()->map(fn ($id) => (int) $id)->all();
        $manifestedSchedules = $manifests->pluck('transport_schedule_id')->filter()->map(fn ($id) => (int) $id)->all();
        $receivedSchedules = TransportScheduleItem::withTrashed()
            ->whereIn('transport_schedule_id', $scheduleIds)
            ->whereIn('id', UnloadReceptionGroupItem::query()->select('transport_schedule_item_id'))
            ->pluck('transport_schedule_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $pickups->filter(fn (TransportRouteStop $stop) => in_array($stop->transportSchedule?->transportStatus?->code, ['BOR', 'CONF', 'EJEC'], true)
            && ! in_array((int) $stop->id, $withCheckpoint, true)
            && ! in_array((int) $stop->id, $manifestedStops, true)
            && ! in_array((int) $stop->transport_schedule_id, $manifestedSchedules, true)
            && ! in_array((int) $stop->transport_schedule_id, $receivedSchedules, true))
            ->map(fn (TransportRouteStop $stop) => (int) $stop->id)
            ->values()
            ->all();
    }

    /**
     * Aclaración 14 (2026-11-15): una recolección con franja propia pactada
     * (`pickup_window_start`) solo va a un recorrido del mismo día. El día se
     * mide en America/Bogota (`CollectionRouteEditor::bogotaDate()`, el mismo
     * criterio de `route_date`): fecha de la franja contra fecha de salida
     * del destino. Si no, 422 `PICKUP_WINDOW_DATE_MISMATCH` con las paradas.
     *
     * @param  Collection<int, TransportRouteStop>  $moving
     */
    private static function assertPickupWindowDate(Collection $moving, TransportRoute $target): void
    {
        $targetDate = CollectionRouteEditor::bogotaDate($target->departure_at);
        $mismatched = $moving
            ->filter(fn (TransportRouteStop $stop) => $stop->transportSchedule?->pickup_window_start !== null
                && CollectionRouteEditor::bogotaDate($stop->transportSchedule->pickup_window_start) !== $targetDate)
            ->map(fn (TransportRouteStop $stop) => (int) $stop->id)
            ->values()
            ->all();

        if ($mismatched !== []) {
            throw CodedUnprocessable::because(
                self::PICKUP_WINDOW_DATE_MISMATCH,
                'stop_ids',
                'Una recolección con franja propia pactada solo se traspasa a un recorrido del mismo día.',
                ['stop_ids' => $mismatched],
            );
        }
    }

    /**
     * FR-031 (spec 012, US7): con una solicitud exclusiva el recorrido lleva
     * solo esa recolección, seguida directamente de su descargue (mismo
     * criterio que `CollectionRouteEditor::exclusiveErrors()`).
     *
     * @param  Collection<int, TransportRouteStop>  $targetStops
     * @param  Collection<int, TransportRouteStop>  $moving
     */
    private static function assertExclusive(Collection $targetStops, Collection $moving): void
    {
        $targetPickups = $targetStops->filter(fn (TransportRouteStop $stop) => $stop->isPickup())->load('transportSchedule.wasteServiceRequest.organization:id,legal_name');
        $pickups = $targetPickups->concat($moving);
        $exclusive = $pickups->first(fn (TransportRouteStop $stop) => (bool) $stop->transportSchedule?->wasteServiceRequest?->is_exclusive_service);

        if ($exclusive === null) {
            return;
        }

        $unloads = $targetStops->count() - $targetPickups->count();

        if ($pickups->count() !== 1 || $unloads > 1) {
            // Ajuste de la prueba en navegador: el mensaje dice cuál es la
            // recolección exclusiva (código de servicio y Generador). Ambos
            // son del recorrido del actor (origen o destino ya autorizados).
            $serviceRequest = $exclusive->transportSchedule->wasteServiceRequest;
            $serviceRequest->loadMissing('organization:id,legal_name');
            $generator = $serviceRequest->organization?->legal_name;
            $label = $serviceRequest->request_code.($generator === null ? '' : " ({$generator})");

            throw ValidationException::withMessages([
                'stop_ids' => ["La recolección {$label} es un servicio exclusivo: va sola en el recorrido, una única recolección seguida directamente de su descargue, sin otras paradas."],
            ]);
        }
    }

    /**
     * R4 (BOR o CONF): al final de las recolecciones del destino, antes de
     * sus descargues finales, en el orden que tenían en el origen.
     *
     * @param  Collection<int, TransportRouteStop>  $targetStops
     * @param  Collection<int, TransportRouteStop>  $moving
     * @return list<TransportRouteStop>
     */
    private static function placeAfterLastPickup(Collection $targetStops, Collection $moving): array
    {
        $ordered = $targetStops->values()->all();
        $position = 0;

        foreach ($ordered as $index => $stop) {
            if ($stop->isPickup()) {
                $position = $index + 1;
            }
        }

        array_splice($ordered, $position, 0, $moving->all());

        return $ordered;
    }

    /**
     * R4 (EJEC, aclaración 6): cada recolección va justo antes del primer
     * descargue PENDING compatible (`CollectionRouteEditor::chooseUnload()`,
     * el mismo criterio que al planificar) y queda asignada a él.
     *
     * @param  Collection<int, TransportRouteStop>  $targetStops
     * @param  Collection<int, TransportRouteStop>  $moving
     * @return list<TransportRouteStop>
     */
    private static function placeInRoute(TransportRoute $target, Collection $targetStops, Collection $moving): array
    {
        $plants = CollectionRouteEditor::plantsFor($targetStops);
        $treatingOrganizationIds = UnloadTolerance::treatingOrganizationIds($plants->pluck('organization_id'));
        $pendingUnloads = $targetStops
            ->filter(fn (TransportRouteStop $stop) => ! $stop->isPickup() && $stop->execution_status === TransportRouteStop::STATUS_PENDING)
            ->values()
            ->map(fn (TransportRouteStop $stop) => ['stop' => $stop]);
        $ordered = $targetStops->values()->all();

        foreach ($moving as $stop) {
            $serviceRequest = $stop->transportSchedule?->wasteServiceRequest;
            $itemIds = $stop->transportSchedule?->items->where('is_active', true)->pluck('waste_service_request_item_id')->map(fn ($id) => (int) $id)->values()->all() ?? [];
            $scope = CollectionRouteEditor::unloadScope((int) $target->organization_id, [$serviceRequest], $serviceRequest === null ? [] : [$serviceRequest->id => $itemIds]);
            ['unload' => $unload, 'other_gestor' => $isOtherGestor] = CollectionRouteEditor::chooseUnload($target, $stop, $serviceRequest, $scope, $pendingUnloads, $plants, $treatingOrganizationIds);

            if ($unload === null) {
                throw self::noCompatibleUnload([$stop->id]);
            }

            if ($isOtherGestor) {
                throw CodedUnprocessable::because(CollectionRouteEditor::PLANT_NOT_TREATMENT_BRANCH, 'stop_ids', CollectionRouteEditor::PLANT_OF_OTHER_GESTOR_MESSAGE, ['stop_ids' => [(int) $stop->id]]);
            }

            $unloadStop = $unload['stop'];
            $stop->unload_stop_id = $unloadStop->id;
            $position = collect($ordered)->search(fn (TransportRouteStop $candidate) => $candidate->is($unloadStop));
            array_splice($ordered, $position, 0, [$stop]);
        }

        return $ordered;
    }

    /**
     * R4 (BOR o CONF): el descargue de las recolecciones del destino lo
     * reasigna `CollectionRouteEditor::assignUnloads()` (FR-004), como al
     * guardar el recorrido. En CONF cada recolección traspasada debe quedar
     * con descargue (FR-020).
     *
     * @param  Collection<int, TransportRouteStop>  $moving
     */
    private static function assignUnloads(TransportRoute $target, string $targetStatus, Collection $moving): void
    {
        $stops = TransportRouteStop::query()
            ->where('transport_route_id', $target->id)
            ->orderBy('stop_sequence')
            ->with(['transportSchedule.wasteServiceRequest', 'transportSchedule.items'])
            ->get();

        $persisted = $stops->values()->map(fn (TransportRouteStop $stop, int $index) => [
            'stop' => $stop,
            'schedule' => $stop->transportSchedule,
            'service_request' => $stop->transportSchedule?->wasteServiceRequest,
            'data' => ['items' => $stop->transportSchedule?->items->where('is_active', true)
                ->map(fn (TransportScheduleItem $item) => ['waste_service_request_item_id' => $item->waste_service_request_item_id])->values()->all() ?? []],
            'index' => $index,
        ])->all();

        $editor = new CollectionRouteEditor;

        try {
            $editor->assignUnloads($target, $persisted);
        } catch (CodedUnprocessable $exception) {
            // Revisión de código: el 422 del editor trae claves
            // `stops.{index}.unload_branch_id` del destino; el traspaso
            // responde como en EJEC, con `stop_ids` de las paradas traspasadas.
            if ($exception->apiCode !== CollectionRouteEditor::PLANT_NOT_TREATMENT_BRANCH) {
                throw $exception;
            }

            $movingIds = $moving->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $blocked = array_values(array_intersect($movingIds, $editor->otherGestorPickupIds));

            throw CodedUnprocessable::because(CollectionRouteEditor::PLANT_NOT_TREATMENT_BRANCH, 'stop_ids', CollectionRouteEditor::PLANT_OF_OTHER_GESTOR_MESSAGE, ['stop_ids' => $blocked === [] ? $movingIds : $blocked]);
        }

        // La parada que se mueve es otra instancia: toma el descargue asignado.
        $assigned = $stops->keyBy('id');

        foreach ($moving as $stop) {
            $stop->unload_stop_id = $assigned->get($stop->id)?->unload_stop_id;
            $stop->syncOriginalAttribute('unload_stop_id');
        }

        if ($targetStatus !== 'CONF') {
            return;
        }

        $withoutUnload = $moving->filter(fn (TransportRouteStop $stop) => $stop->unload_stop_id === null)->pluck('id')->all();

        if ($withoutUnload !== []) {
            throw self::noCompatibleUnload($withoutUnload);
        }
    }

    /** @param  list<int>  $stopIds */
    private static function noCompatibleUnload(array $stopIds): CodedUnprocessable
    {
        return CodedUnprocessable::because(
            self::NO_PENDING_COMPATIBLE_UNLOAD,
            'stop_ids',
            'El recorrido destino no tiene un descargue pendiente compatible con la recolección.',
            ['stop_ids' => array_map('intval', $stopIds)],
        );
    }

    /**
     * Programación: toma el vehículo y la tripulación del destino, la fecha
     * (si no tiene franja propia, la salida del destino, como el editor) y su
     * estado por el workflow (BOR, CONF o EJEC). En EJEC, el descargue lo fijó
     * `placeInRoute()`; en BOR o CONF, `assignUnloads()`.
     */
    private static function moveSchedule(TransportSchedule $schedule, TransportRoute $target, string $targetStatus, TransportRouteStop $stop, User $actor): void
    {
        $attributes = [
            'vehicle_id' => $target->vehicle_id,
            'transport_personnel_id' => $target->transport_personnel_id,
            'assistant_personnel_id' => $target->assistant_personnel_id,
            'scheduled_pickup_at' => $schedule->pickup_window_start ?? $target->departure_at,
            'updated_by' => $actor->id,
        ];

        if ($targetStatus === 'EJEC') {
            $attributes['destination_branch_id'] = TransportRouteStop::query()->whereKey($stop->unload_stop_id)->value('unload_branch_id');
        }

        $schedule->forceFill($attributes)->save();
        $schedule->loadMissing('transportStatus');
        $fromStatus = $schedule->transportStatus?->code;

        // T020 (revisión de seguridad, B1): un workflow de la organización
        // (p. ej. un clon anterior a la 016) sin la arista -> 422 claro.
        if ($fromStatus !== $targetStatus && TransportScheduleWorkflowService::findTransition($schedule, $targetStatus) === null) {
            throw CodedUnprocessable::because(
                self::SCHEDULE_TRANSITION_NOT_CONFIGURED,
                'stop_ids',
                "El flujo de programación de su organización no permite pasar la recolección de {$fromStatus} a {$targetStatus}, el estado del recorrido destino. Pida al administrador que agregue esa transición automática al workflow.",
                ['stop_ids' => [(int) $stop->id], 'from' => $fromStatus, 'to' => $targetStatus],
            );
        }

        // Aclaración 11: el traspaso es el único llamador que pide las transiciones automáticas.
        TransportScheduleWorkflowService::transition($schedule, $actor, $targetStatus, automatic: true);
    }

    /**
     * `stop_sequence` 1..n en el orden dado (la restricción única es
     * DEFERRABLE INITIALLY DEFERRED).
     *
     * @param  list<TransportRouteStop>  $stops
     */
    private static function renumber(array $stops): void
    {
        foreach (array_values($stops) as $index => $stop) {
            if ((int) $stop->stop_sequence !== $index + 1) {
                TransportRouteStop::query()->whereKey($stop->id)->update(['stop_sequence' => $index + 1, 'updated_at' => now()]);
                $stop->stop_sequence = $index + 1;
            }
        }
    }
}
