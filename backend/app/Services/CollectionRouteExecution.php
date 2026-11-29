<?php

namespace App\Services;

use App\Models\ManifestLoad;
use App\Models\TransportRoute;
use App\Models\TransportRouteSegment;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Notifications\CollectionScheduleNotification;
use App\Services\Quantities\WasteQuantityLedger;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012 (US6, FR-027 a FR-030, research R6, T064): ejecución desde la web
 * mientras no exista la app móvil. La hace Logística o Administrador en
 * nombre del conductor (sin firma, spec 013).
 *
 *   Confirmado --start--> En ruta: recolecciones a EJEC;
 *   recolección: Recogido (cantidad real, programación FIN; los residuos
 *     siguen consumidos) o No recogido (motivo, programación CANC: los
 *     residuos vuelven a pendientes y se avisa al Generador);
 *   descargue: Descargado cuando sus recolecciones están resueltas (la UR
 *     de la planta toma lo real) o SKIPPED si nada se recogió para ella;
 *   --finish--> Finalizado: todas las paradas resueltas; ya no se edita.
 *
 * Spec 014 (US1, research R3/R4): `start` es la salida del punto de inicio
 * (crea la marca y `started_at` toma su hora); Recogido, No recogido y
 * Descargado exigen la llegada vigente (FR-006); el recorrido ya no se
 * finaliza a mano: lo hace la salida del último punto
 * ({@see CollectionRouteCheckpoints::depart()} -> `completeRoute`, FR-010).
 *
 * Cada acción: transacción, `lockForUpdate()` y `expected_version` (409).
 */
class CollectionRouteExecution
{
    public const UNAUTHORIZED_MESSAGE = 'Su organización ya no está autorizada para atender esta solicitud (por ejemplo, se revocó la autorización del Gestor como transportador).';

    public static function start(TransportRoute $route, int $expectedVersion, User $actor): TransportRoute
    {
        return DB::transaction(function () use ($route, $expectedVersion, $actor) {
            // Spec 014 (FR-018, US4): ya En ruta con la salida del inicio anulada,
            // solo se vuelve a registrar la marca (422 ALREADY_RECORDED si sigue vigente).
            // T061a (I1): ese caso no mira la versión (pestaña desactualizada).
            $locked = CollectionRouteCheckpoints::lockIgnoringVersion($route);

            if ($locked->statusCode() === 'EJEC') {
                return CollectionRouteCheckpoints::reRecordStartDeparture($locked, $actor);
            }

            // Poner En ruta un Confirmado sí exige la versión vigente: el
            // recorrido pudo cambiar (reprogramación) desde que se cargó.
            $locked = CollectionRouteEditor::lockAndCheckVersion($locked, $expectedVersion);

            self::assertStatus($locked, 'CONF', 'Solo se puede poner En ruta un recorrido Confirmado.');

            // /code-review 2026-11-09 (rendimiento): las paradas se cargan una
            // sola vez, con su programación, estado y solicitud.
            $stops = CollectionRouteLifecycle::orderedStops($locked);
            self::assertHasActiveCollections($stops);
            $errors = [
                ...(new CollectionRouteLifecycle)->resourceErrors($locked),
                ...self::authorizationErrors($locked, $stops),
                ...self::missingUnloadErrors($stops),
            ];

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            // Spec 014 (US6, T066, aclaración 30): tripulación con cuenta activa ligada.
            CollectionRouteCrew::assertReady($locked);

            foreach ($stops->where('stop_type', TransportRouteStop::TYPE_PICKUP) as $stop) {
                if ($stop->transportSchedule?->transportStatus?->code === 'CONF') {
                    TransportScheduleWorkflowService::transition($stop->transportSchedule, $actor, 'EJEC');
                }
            }

            // Spec 014 (FR-001, CU-035.5): la salida del inicio, en la misma transacción.
            $departure = CollectionRouteCheckpoints::recordStartDeparture($locked, $actor);

            TransportRouteWorkflowService::transition($locked, $actor, 'EJEC', [
                'started_at' => $departure->recorded_at, 'started_by' => $actor->id, 'version' => $locked->version + 1,
            ]);

            // Spec 016 (R1, FR-011, T005): primer tramo, con los recursos
            // vigentes y la hora de la salida, en la misma transacción. Volver
            // a registrar la salida anulada (arriba) no abre otro.
            TransportRouteSegment::openFor($locked, TransportRouteSegment::KIND_START, $actor, $departure->recorded_at);

            return $locked->fresh();
        });
    }

    /**
     * @param  list<array{transport_schedule_item_id: int, actual_quantity: float|int|string}>  $items
     */
    public static function collect(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, array $items, User $actor): TransportRoute
    {
        return DB::transaction(function () use ($route, $stop, $expectedVersion, $items, $actor) {
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);
            $stop = self::pendingStop($locked, $stop, TransportRouteStop::TYPE_PICKUP);
            // Spec 014 (FR-006): primero la llegada.
            CollectionRouteCheckpoints::assertArrived($stop);
            self::assertStillAuthorized($locked, $stop);
            $schedule = $stop->transportSchedule;

            self::applyActualQuantities($schedule, $items);
            // Spec 028 (FR-021): la cargada de cada residuo, en la misma transacción.
            WasteQuantityLedger::onCollected($schedule->items()->pluck('waste_service_request_item_id')->map(fn ($id) => (int) $id)->all(), $actor, ['transport_schedule_id' => $schedule->id]);

            TransportScheduleWorkflowService::transition($schedule, $actor, 'FIN');
            self::markStop($stop, TransportRouteStop::STATUS_COLLECTED, $actor);
            // Spec 013 (FR-001, R2.1): el manifiesto nace aquí, con lo real y en
            // la misma transacción; si todo vino en 0, 422 y se revierte.
            ManifestLoadIssuer::issueForCollection($schedule, $stop->fresh(), $actor);
            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);

            return $locked->fresh();
        });
    }

    /**
     * Spec 013 (US4, FR-011, FR-013, RN-195, research R2.4, P2–P4): corrige
     * las cantidades reales de una recolección Recogida. Solo con el
     * recorrido En ruta y antes de "Descargado" (P4). Anula SIEMPRE el
     * manifiesto vigente y genera uno nuevo (P3); si ya tenía al menos una
     * firma, exige `confirm_void` (422 `CONFIRM_VOID_REQUIRED`).
     *
     * @param  list<array{transport_schedule_item_id: int, actual_quantity: float|int|string}>  $items
     * @return array{route: TransportRoute, voided: ManifestLoad, manifest: ManifestLoad}
     */
    public static function correctQuantities(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, array $items, string $reason, bool $confirmVoid, User $actor): array
    {
        return DB::transaction(function () use ($route, $stop, $expectedVersion, $items, $reason, $confirmVoid, $actor) {
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);
            self::assertStatus($locked, 'EJEC', 'Solo se corrigen cantidades con el recorrido En ruta.');

            $stop = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $locked->id)->lockForUpdate()->first();
            abort_if($stop === null, 404);

            $unloadStop = $stop->unload_stop_id === null ? null : TransportRouteStop::query()->find($stop->unload_stop_id);

            if (! $stop->isPickup() || $stop->execution_status !== TransportRouteStop::STATUS_COLLECTED
                || $unloadStop === null || $unloadStop->execution_status !== TransportRouteStop::STATUS_PENDING) {
                throw ValidationException::withMessages([
                    'stop' => ['Solo se corrigen las cantidades de una recolección Recogida cuyo descargue todavía no se marcó Descargado.'],
                ]);
            }

            // Spec 015 (US2, T015, hallazgo de US1): declarado el descargue, sus
            // grupos ya no se recalculan; corregir aquí los desfasaría.
            $reception = UnloadReception::query()->where('transport_route_stop_id', $unloadStop->id)->first();

            if ($reception !== null && $reception->status !== UnloadReception::STATUS_OPEN) {
                throw CollectionRouteCheckpointRejected::because(
                    CollectionRouteCheckpointRejected::RECEPTION_DECLARED,
                    'stop',
                    'Ya se declaró lo que se descarga de esta recolección; sus cantidades no se pueden corregir.',
                    ['reception_status' => $reception->status],
                );
            }

            $schedule = $stop->transportSchedule()->firstOrFail();
            $manifest = ManifestLoad::query()->where('transport_schedule_id', $schedule->id)->where('is_active', true)->lockForUpdate()->first();

            if ($manifest === null) {
                throw ValidationException::withMessages(['stop' => ['Esta recolección no tiene un manifiesto vigente.']]);
            }

            if (! $confirmVoid && $manifest->signatures()->exists()) {
                $exception = ValidationException::withMessages([
                    'confirm_void' => ["Se anulará el manifiesto {$manifest->manifest_number} ({$manifest->manifestStatus?->name}) y habrá que firmar uno nuevo."],
                ]);
                $exception->errorBag = 'CONFIRM_VOID_REQUIRED';

                throw $exception;
            }

            self::applyActualQuantities($schedule, $items);
            // Spec 028 (FR-021): la cargada de cada residuo, en la misma transacción.
            WasteQuantityLedger::onCollected($schedule->items()->pluck('waste_service_request_item_id')->map(fn ($id) => (int) $id)->all(), $actor, ['transport_schedule_id' => $schedule->id]);
            [$voided, $replacement] = ManifestLoadIssuer::voidAndReplace($manifest, $schedule, $stop, $reason, $actor);
            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);

            return ['route' => $locked->fresh(), 'voided' => $voided, 'manifest' => $replacement];
        });
    }

    /**
     * Spec 013, quinta ronda: una recolección marcada "Recogido" antes de la
     * spec 013 no tiene manifiesto y su descargue quedaría bloqueado por
     * RN-193. Se genera con las cantidades reales que ya tiene, con la misma
     * autorización que "Recogido". Idempotente: con un manifiesto activo,
     * `ManifestLoadVersionConflict` (409) con el existente.
     *
     * @return array{route: TransportRoute, manifest: ManifestLoad}
     */
    public static function issueMissingManifest(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, User $actor): array
    {
        return DB::transaction(function () use ($route, $stop, $expectedVersion, $actor) {
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);
            self::assertStatus($locked, 'EJEC', 'Solo se genera el manifiesto con el recorrido En ruta.');

            $stop = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $locked->id)->lockForUpdate()->first();
            abort_if($stop === null, 404);

            if (! $stop->isPickup() || $stop->execution_status !== TransportRouteStop::STATUS_COLLECTED) {
                throw ValidationException::withMessages(['stop' => ['Solo se genera el manifiesto de una recolección Recogida.']]);
            }

            $existing = ManifestLoad::query()->where('transport_schedule_id', $stop->transport_schedule_id)->where('is_active', true)->lockForUpdate()->first();

            if ($existing !== null) {
                throw new ManifestLoadVersionConflict($existing, 'Esta recolección ya tiene un manifiesto vigente.');
            }

            $manifest = ManifestLoadIssuer::issueForCollection($stop->transportSchedule()->firstOrFail(), $stop, $actor);
            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);

            return ['route' => $locked->fresh(), 'manifest' => $manifest];
        });
    }

    /** Spec 013, quinta ronda: la parada Recogida no tiene manifiesto vigente. */
    public static function canGenerateManifest(TransportRoute $route, TransportRouteStop $stop): bool
    {
        return $route->statusCode() === 'EJEC'
            && $stop->isPickup()
            && $stop->execution_status === TransportRouteStop::STATUS_COLLECTED
            && $stop->transportSchedule !== null
            && $stop->transportSchedule->activeManifestLoad === null;
    }

    /**
     * FR-028 (spec 012): cantidad real de TODOS los ítems activos, convertida
     * a kg y m³ con `LoadMeasurementService`. La usan "Recogido" y la
     * corrección de la spec 013.
     *
     * @param  list<array{transport_schedule_item_id: int, actual_quantity: float|int|string}>  $items
     */
    private static function applyActualQuantities(TransportSchedule $schedule, array $items): void
    {
        $scheduleItems = $schedule->items()->where('is_active', true)->with('measurementUnit:id,code')->get()->keyBy('id');
        $given = collect($items)->keyBy(fn (array $item) => (int) $item['transport_schedule_item_id']);

        if ($given->keys()->sort()->values()->all() !== $scheduleItems->keys()->sort()->values()->all()) {
            throw ValidationException::withMessages([
                'items' => ['Indique la cantidad real de TODOS los residuos de esta recolección (y solo de ellos).'],
            ]);
        }

        foreach ($scheduleItems as $id => $scheduleItem) {
            /** @var TransportScheduleItem $scheduleItem */
            $actual = (float) $given->get($id)['actual_quantity'];
            $load = LoadMeasurementService::actual(
                $scheduleItem->measurementUnit?->code,
                $actual,
                (float) $scheduleItem->scheduled_quantity,
                $scheduleItem->estimated_weight_kg === null ? null : (float) $scheduleItem->estimated_weight_kg,
                $scheduleItem->estimated_volume_m3 === null ? null : (float) $scheduleItem->estimated_volume_m3,
            );

            $scheduleItem->forceFill([
                'actual_quantity' => $actual,
                'actual_weight_kg' => $load['kg'],
                'actual_volume_m3' => $load['m3'],
            ])->save();
        }
    }

    public static function notCollected(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, string $reason, User $actor): TransportRoute
    {
        [$updated, $schedule] = DB::transaction(function () use ($route, $stop, $expectedVersion, $reason, $actor) {
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);
            $stop = self::pendingStop($locked, $stop, TransportRouteStop::TYPE_PICKUP);
            // Spec 014 (FR-006): primero la llegada.
            CollectionRouteCheckpoints::assertArrived($stop);
            // Revisión de seguridad 2026-11-09, segunda pasada (BAJO 6): "No
            // recogido" no exige la autorización vigente; si no, con la
            // Modalidad 3 revocada el recorrido quedaría En ruta para siempre.
            // Iniciar y "Recogido" siguen bloqueados.
            $schedule = $stop->transportSchedule;

            // R6: CANC apaga los ítems -> libera el índice y los residuos vuelven a pendientes.
            TransportScheduleWorkflowService::transition($schedule, $actor, 'CANC');
            UnloadRequestAutomationService::deactivateLinesForSchedule($schedule);
            self::markStop($stop, TransportRouteStop::STATUS_NOT_COLLECTED, $actor, ['not_collected_reason' => $reason]);
            self::skipUnloadWithoutCollections($stop, $actor);
            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);

            return [$locked->fresh(), $schedule];
        });

        CollectionRouteLifecycle::notifyGenerator($schedule->fresh(), CollectionScheduleNotification::EVENT_NOT_COLLECTED, ['reason' => $reason]);

        return $updated;
    }

    /**
     * Spec 015 (FR-016, research R8): las exigencias del "Descargado" de la
     * 012/014, que ahora valida la apertura de la recepción del punto
     * (`UnloadReceptionService::open()`): las recolecciones asignadas a este
     * descargue están resueltas.
     */
    public static function assertCollectionsResolved(TransportRouteStop $unloadStop): void
    {
        $unresolved = TransportRouteStop::query()
            ->where('unload_stop_id', $unloadStop->id)
            ->orderBy('stop_sequence')
            ->get()
            ->reject(fn (TransportRouteStop $pickup) => $pickup->isResolved());

        if ($unresolved->isNotEmpty()) {
            throw ValidationException::withMessages([
                'stops' => ['Faltan por resolver las recolecciones de las paradas '.$unresolved->pluck('stop_sequence')->implode(', ').' antes de descargar en este punto.'],
            ]);
        }
    }

    /**
     * Spec 012 (FR-030) con spec 014 (FR-010, research R3): paso a Finalizado,
     * ya sin endpoint propio -- lo llama la salida del último punto, en su
     * misma transacción y con el recorrido bloqueado. Conserva la validación
     * de la 012: todas las paradas resueltas. `finished_at` = hora de esa salida.
     */
    public static function completeRoute(TransportRoute $locked, User $actor, CarbonInterface $finishedAt): void
    {
        self::assertStatus($locked, 'EJEC', 'Solo se puede finalizar un recorrido En ruta.');

        $unresolved = TransportRouteStop::query()
            ->where('transport_route_id', $locked->id)
            ->orderBy('stop_sequence')
            ->get()
            ->reject(fn (TransportRouteStop $stop) => $stop->isResolved());

        if ($unresolved->isNotEmpty()) {
            throw ValidationException::withMessages([
                'stops' => ['Faltan por resolver las paradas '.$unresolved->pluck('stop_sequence')->implode(', ').'.'],
            ]);
        }

        TransportRouteWorkflowService::transition($locked, $actor, 'FIN', [
            'finished_at' => $finishedAt, 'finished_by' => $actor->id, 'version' => $locked->version + 1,
        ]);

        // Spec 015 (US4, T027, aclaración 7): remanente sin descargar -> pendiente de descargue.
        UnloadReceptionService::markPendingUnload($locked);
    }

    /**
     * Revisión de seguridad 2026-11-09 (BAJO 4): la organización que programa
     * sigue autorizada para cada solicitud -- en la Modalidad 3, su
     * `GestorCarrierAuthorization` sigue vigente (`SchedulingAuthorization`).
     * Solo la autorización: el resto de `serviceRequestProblem()` (vínculos,
     * cartera) se revalida al confirmar, no en plena ruta.
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     * @return array<string, list<string>>
     */
    private static function authorizationErrors(TransportRoute $route, Collection $stops): array
    {
        $errors = [];

        foreach ($stops->values() as $index => $stop) {
            if ($stop->isPickup() && ! self::organizationStillSchedules($route, $stop)) {
                $errors["stops.{$index}.service_request_id"] = [self::UNAUTHORIZED_MESSAGE];
            }
        }

        return $errors;
    }

    /**
     * FR-027 (spec 012, hallazgo 2026-11-09): sin al menos una recolección
     * activa (programación no cancelada) no sale En ruta -- p. ej. el
     * Generador canceló la única que tenía. El recorrido sigue Confirmado
     * (no se cancela solo); Logística ya recibió el aviso de la cancelación.
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     */
    private static function assertHasActiveCollections(Collection $stops): void
    {
        $hasActive = $stops->contains(fn (TransportRouteStop $stop) => $stop->isPickup()
            && $stop->transportSchedule !== null
            && $stop->transportSchedule->transportStatus?->code !== 'CANC');

        if (! $hasActive) {
            throw ValidationException::withMessages([
                'stops' => ['El recorrido no tiene recolecciones. Agregue una o cancele el recorrido.'],
            ]);
        }
    }

    /**
     * FR-020/FR-027 (/code-review 2026-11-09, ALTO 1): cada recolección
     * tiene que llevar un descargue asignado para salir En ruta.
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     * @return array<string, list<string>>
     */
    private static function missingUnloadErrors(Collection $stops): array
    {
        $errors = [];

        foreach ($stops->values() as $index => $stop) {
            if ($stop->isPickup() && $stop->unload_stop_id === null) {
                $errors["stops.{$index}.unload_stop_id"] = ['Esta recolección no tiene un descargue posterior en una planta que le corresponda.'];
            }
        }

        return $errors;
    }

    /**
     * Spec 013 (US2, FR-014, RN-193, research R4, P11): cada recolección
     * Recogida de este descargue tiene su manifiesto vigente Firmado (o En
     * tránsito). No se exige a las No recogidas ni a las canceladas (US2-3).
     */
    public static function assertManifestsSigned(TransportRouteStop $unloadStop): void
    {
        $collected = TransportRouteStop::query()
            ->where('unload_stop_id', $unloadStop->id)
            ->where('execution_status', TransportRouteStop::STATUS_COLLECTED)
            ->with([
                'transportSchedule:id,source_branch_id',
                'transportSchedule.sourceBranch:id,name,organization_id',
                'transportSchedule.sourceBranch.organization:id,legal_name',
                'transportSchedule.activeManifestLoad:id,transport_schedule_id,manifest_number,manifest_status_id,is_active',
                'transportSchedule.activeManifestLoad.manifestStatus:id,code,name',
            ])
            ->orderBy('stop_sequence')
            ->get();

        $missing = $collected
            ->reject(fn (TransportRouteStop $pickup) => $pickup->transportSchedule?->activeManifestLoad?->isSignedForTransport() ?? false)
            ->values()
            ->map(function (TransportRouteStop $pickup) {
                $manifest = $pickup->transportSchedule?->activeManifestLoad;
                $branch = $pickup->transportSchedule?->sourceBranch;

                return [
                    'stop_id' => $pickup->id,
                    'stop_sequence' => $pickup->stop_sequence,
                    'generator' => $branch?->organization?->legal_name,
                    'branch' => $branch?->name,
                    'manifest_load_id' => $manifest?->id,
                    'manifest_number' => $manifest?->manifest_number,
                    'status' => $manifest?->manifestStatus?->only(['code', 'name']),
                ];
            })
            ->all();

        if ($missing === []) {
            return;
        }

        $parts = array_map(fn (array $item) => "parada {$item['stop_sequence']} ("
            .implode(' · ', array_filter([$item['generator'], $item['branch']]))
            .($item['manifest_load_id'] === null ? ' · sin manifiesto' : " · {$item['manifest_number']}, {$item['status']['name']}")
            .')', $missing);

        throw CollectionRouteMissingManifests::for($missing, 'Falta el manifiesto firmado de: '.implode('; ', $parts).'.');
    }

    private static function assertStillAuthorized(TransportRoute $route, TransportRouteStop $stop): void
    {
        if (! self::organizationStillSchedules($route, $stop)) {
            throw ValidationException::withMessages(['stop' => [self::UNAUTHORIZED_MESSAGE]]);
        }
    }

    /**
     * Spec 014 (T049, revisión de seguridad T048 H2): la organización que
     * programa el recorrido sigue autorizada para la solicitud del punto (en
     * la Modalidad 3, su `GestorCarrierAuthorization` sigue vigente). La usan
     * `assertStillAuthorized()` (Recogido) y el residuo adicional en el punto.
     */
    public static function organizationStillSchedules(TransportRoute $route, TransportRouteStop $stop): bool
    {
        $schedule = $stop->transportSchedule;
        $serviceRequest = $schedule === null ? null : ($schedule->relationLoaded('wasteServiceRequest') ? $schedule->wasteServiceRequest : $schedule->wasteServiceRequest()->first());

        return $serviceRequest !== null && SchedulingAuthorization::canSchedule($serviceRequest, (int) $route->organization_id);
    }

    private static function assertStatus(TransportRoute $route, string $code, string $message): void
    {
        if ($route->statusCode() !== $code) {
            throw ValidationException::withMessages(['status' => [$message]]);
        }
    }

    /** La parada es de ESTE recorrido, del tipo esperado y está pendiente; el recorrido está En ruta. */
    private static function pendingStop(TransportRoute $route, TransportRouteStop $stop, string $type): TransportRouteStop
    {
        self::assertStatus($route, 'EJEC', 'El recorrido debe estar En ruta para marcar sus paradas.');

        $locked = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $route->id)->lockForUpdate()->first();

        abort_if($locked === null, 404);

        if ($locked->stop_type !== $type || $locked->execution_status !== TransportRouteStop::STATUS_PENDING) {
            throw ValidationException::withMessages([
                'stop' => [$type === TransportRouteStop::TYPE_PICKUP ? 'Esta parada no es una recolección pendiente.' : 'Esta parada no es un descargue pendiente.'],
            ]);
        }

        return $locked->load('transportSchedule');
    }

    public static function markStop(TransportRouteStop $stop, string $status, User $actor, array $extra = []): void
    {
        $stop->forceFill([...$extra, 'execution_status' => $status, 'executed_at' => now(), 'executed_by' => $actor->id])->save();
    }

    /**
     * R6: si al descargue asignado ya no le llega nada recogido o por
     * recoger, queda SKIPPED; si su UR se queda sin líneas activas, se cancela.
     * Spec 015 (aclaración 12): no se salta si tiene remanente ofrecible.
     */
    public static function skipUnloadWithoutCollections(TransportRouteStop $pickup, User $actor, bool $authorizeActor = true): void
    {
        $unloadStop = $pickup->unload_stop_id === null ? null : TransportRouteStop::query()->find($pickup->unload_stop_id);

        if ($unloadStop === null || $unloadStop->execution_status !== TransportRouteStop::STATUS_PENDING) {
            return;
        }

        $stillComing = TransportRouteStop::query()
            ->where('unload_stop_id', $unloadStop->id)
            ->whereIn('execution_status', [TransportRouteStop::STATUS_PENDING, TransportRouteStop::STATUS_COLLECTED])
            ->exists();

        // Spec 015 (T028a, aclaración 12): un remanente a bordo de un parcial
        // anterior para la misma receptora se ofrece aquí (aclaración 7).
        if ($stillComing || UnloadReceptionBuilder::hasOfferableRemainder($unloadStop)) {
            return;
        }

        self::markStop($unloadStop, TransportRouteStop::STATUS_SKIPPED, $actor);

        $unloadRequest = $unloadStop->unload_request_id === null ? null : UnloadRequest::query()->with('unloadRequestStatus')->find($unloadStop->unload_request_id);

        if ($unloadRequest !== null && $unloadRequest->is_active
            && ! in_array($unloadRequest->unloadRequestStatus?->code, ['REJECTED', UnloadRequestAutomationService::STATUS_EXTERNAL_CLOSED, UnloadRequestAutomationService::STATUS_RECEIVED], true)
            && ! $unloadRequest->items()->where('is_active', true)->exists()) {
            UnloadRequestAutomationService::cancelUnloadRequest($unloadRequest, $actor, 'No se recogió nada para esta planta.', $authorizeActor);

            return;
        }

        // Spec 015 (T038a, aclaración 17, caso borde): si este era el último
        // descargue pendiente de la UR y otro ya se cerró, queda Recibida.
        UnloadRequestAutomationService::receiveWhenSettled($unloadStop, $actor);
    }
}
