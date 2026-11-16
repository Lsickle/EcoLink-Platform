<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ManifestLoad;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadReception;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Waste;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * D-PRG-13 -- automatización DIRECTA en código de aplicación (NO un motor
 * genérico de acciones automáticas, ver punto 4 del enunciado de esta
 * tarea: ese motor fue diferido explícitamente por falta de un segundo caso
 * de uso real; construirlo solo para esto sería sobre-ingeniería).
 *
 * Disparada por `TransportScheduleController::confirm()` al alcanzar `CONF`
 * -- crea automáticamente un `unload_requests` derivado de la programación
 * recién confirmada.
 *
 * DECISIÓN de estado inicial (a decidir y documentar por esta tarea): la
 * fila nace DIRECTAMENTE en `SUBMITTED` (no `DRAFT`) -- "la programación
 * confirmada implica intención real" (razonamiento sugerido por la propia
 * tarea). Se construye vía `forceFill()` directo del estado inicial, EXACTO
 * mismo criterio que `ManifestLoadController::store()`/
 * `TransportScheduleController::store()` fijan su estado inicial (DRAFT/BOR)
 * sin pasar por el motor de transiciones -- "crear" un registro no es una
 * transición, es fijar su valor de partida; por eso NO se invoca
 * `UnloadRequestWorkflowService::transition()` aquí (evita el conflicto de
 * autorización: la transición humana DRAFT->SUBMITTED está sembrada con rol
 * LOGÍSTICA para el flujo MANUAL de `UnloadRequestController::submit()`,
 * pero la automatización no tiene "actor humano autorizando" en el sentido
 * del motor de Workflow -- el propio TransportSchedule::confirm() ya pasó
 * su propia autorización de rol antes de disparar esto).
 *
 * `manifest_load_id`: NULL en la inmensa mayoría de los casos -- en este
 * punto del flujo (justo al confirmar la programación) todavía no existe
 * ningún `manifest_loads` para ella (`ManifestLoadController::store()` se
 * invoca DESPUÉS, a mano, por el mismo actor Gestor/Logística). Se busca de
 * todos modos por completitud (defensivo, sin asumir orden estricto de
 * operaciones) -- si existiera uno ACTIVO para esta programación, se
 * vincula.
 *
 * `service_modality` (D-RCP-02/D-PRG-04): SELF_TRANSPORT si
 * `transport_schedule.organization_id` (quien programó/transporta) es la
 * MISMA organización dueña de `source_branch_id` (la Generadora real) --
 * autotransporte; COLLECTION en caso contrario.
 *
 * Ítems: derivados 1:1 de `transport_schedule_items` (fuente de verdad de
 * qué se transporta, exista o no un manifiesto de cargue todavía) --
 * `manifest_load_item_id` queda NULL (no hay manifiesto en este punto, ver
 * arriba).
 */
class UnloadRequestAutomationService
{
    /**
     * Hallazgo Medio (revisión de seguridad "Cita de Recepción en Planta
     * bilateral", 2026-07-19): el pre-chequeo de abajo (`where(...)->first()`)
     * es un check-then-act de aplicación -- da idempotencia en el caso
     * normal (secuencial), pero NO cubre la condición de carrera real (2
     * confirmaciones concurrentes de la MISMA `TransportSchedule`, doble
     * clic o reintento de red). La red de seguridad real es el índice único
     * parcial `unload_requests_active_unique` (`transport_schedule_id`
     * `WHERE deleted_at IS NULL`) + el try/catch(UniqueConstraintViolationException)
     * de abajo -- mismo patrón que `ManifestLoadController::store()`/
     * `TransportScheduleController::store()`, con una diferencia clave: esto
     * es una AUTOMATIZACIÓN interna (no una acción directa de un usuario),
     * así que el resultado de la carrera debe ser idempotencia REAL --
     * recuperar y devolver la fila ya creada por la otra invocación
     * concurrente -- en vez de un error 422 (que sí es el criterio correcto
     * para las otras 2 tablas, donde SÍ es un error del usuario intentando
     * duplicar un documento a mano).
     */
    public static function createFromConfirmedSchedule(TransportSchedule $transportSchedule, User $actor): UnloadRequest
    {
        $existing = self::findExistingForSchedule($transportSchedule->id);

        if ($existing !== null) {
            return $existing;
        }

        $transportSchedule->loadMissing(['sourceBranch', 'items.measurementUnit']);

        $carrierOrganizationId = $transportSchedule->organization_id;
        $generatorOrganizationId = $transportSchedule->sourceBranch?->organization_id;

        $serviceModality = ($generatorOrganizationId !== null && $generatorOrganizationId === $carrierOrganizationId)
            ? UnloadRequest::MODALITY_SELF_TRANSPORT
            : UnloadRequest::MODALITY_COLLECTION;

        $manifestLoadId = ManifestLoad::query()
            ->where('transport_schedule_id', $transportSchedule->id)
            ->where('is_active', true)
            ->value('id');

        $submittedStatusId = UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id');

        if ($submittedStatusId === null) {
            throw new \LogicException("Catálogo unload_request_statuses sin el valor 'SUBMITTED' sembrado.");
        }

        try {
            return DB::transaction(function () use ($transportSchedule, $actor, $carrierOrganizationId, $serviceModality, $manifestLoadId, $submittedStatusId) {
                $unloadRequest = new UnloadRequest;
                $unloadRequest->fill([
                    'request_number' => self::generateRequestNumber($carrierOrganizationId),
                    'receiving_branch_id' => $transportSchedule->destination_branch_id,
                    'origin_branch_id' => $transportSchedule->source_branch_id,
                    'vehicle_id' => $transportSchedule->vehicle_id,
                    'transport_personnel_id' => $transportSchedule->transport_personnel_id,
                    // Spec 012 (T027): `planned_arrival_at` no existe en
                    // `transport_schedules` (quedaba siempre NULL); la ETA
                    // es el fin de la franja o, sin ella, la hora programada.
                    'estimated_arrival_at' => $transportSchedule->pickup_window_end ?? $transportSchedule->scheduled_pickup_at,
                    'priority' => $transportSchedule->priority,
                    'is_active' => true,
                ]);
                // Spec 009 (T044e): estos campos salieron de $fillable de
                // `UnloadRequest`; se asignan igual que antes (FR-026).
                $unloadRequest->forceFill([
                    'tenant_organization_id' => $carrierOrganizationId,
                    'manifest_load_id' => $manifestLoadId,
                    'transport_schedule_id' => $transportSchedule->id,
                    'carrier_organization_id' => $carrierOrganizationId,
                    'service_modality' => $serviceModality,
                    'unload_request_status_id' => $submittedStatusId,
                    'submitted_at' => now(),
                    'created_by' => $actor->id,
                    'updated_by' => $actor->id,
                ]);
                $unloadRequest->save();

                foreach ($transportSchedule->items as $scheduleItem) {
                    UnloadRequestItem::query()->create([
                        'tenant_organization_id' => $unloadRequest->tenant_organization_id,
                        'unload_request_id' => $unloadRequest->id,
                        'manifest_load_item_id' => null,
                        'waste_id' => $scheduleItem->waste_id,
                        'requested_quantity' => $scheduleItem->scheduled_quantity,
                        'unit_of_measure' => $scheduleItem->measurementUnit?->code ?? 'KG',
                        'packaging_type' => $scheduleItem->packaging_type,
                        'is_active' => true,
                    ]);
                }

                return $unloadRequest;
            });
        } catch (UniqueConstraintViolationException) {
            // Idempotencia REAL (no un 422): la condición de carrera real (2
            // confirmaciones concurrentes) -- la otra transacción concurrente
            // ya insertó la fila y commiteó antes que esta; se recupera y
            // devuelve, en vez de propagar el error al actor (esto es una
            // automatización interna, no una acción directa del usuario que
            // esté duplicando algo por error).
            $existing = self::findExistingForSchedule($transportSchedule->id);

            if ($existing === null) {
                throw new \LogicException(
                    "Violación de unicidad en unload_requests.transport_schedule_id={$transportSchedule->id} sin fila existente recuperable."
                );
            }

            return $existing;
        }
    }

    /**
     * Spec 012 (FR-022, FR-023, SC-006, research R5/R16/R17, D4/D5, T048): las
     * Solicitudes de Descargue de un recorrido, UNA POR PLANTA visitada, con
     * una línea por residuo programado que baja allí.
     *
     *   - planta nueva -> UR `SUBMITTED` (la planta la agenda en su Calendario
     *     de Recepciones, spec 010);
     *   - planta que sigue y cambió lo que lleva (líneas, cantidades, ETA,
     *     vehículo, conductor o auxiliar) -> se actualiza; si ya estaba
     *     `INTERMEDIARY_APPROVED`/`APPROVED`, vuelve a `SUBMITTED` (D5) y su
     *     cita se anula; si sigue `SUBMITTED`, solo se actualiza;
     *   - planta que sale (o sin nada que bajar) -> `CANCELLED` y su cita
     *     se anula;
     *   - una UR `REJECTED` no se toca (fuera de la decisión D5).
     *
     * Cada línea guarda `transport_schedule_item_id`, `origin_branch_id` y
     * `generator_organization_id` (inmutables): deciden qué ve cada Generador.
     * Corre dentro de la transacción del llamador; los correos de las citas
     * anuladas salen después del commit.
     *
     * @return array{created: list<UnloadRequest>, reset: list<UnloadRequest>, cancelled: list<UnloadRequest>}
     */
    public static function syncForRoute(TransportRoute $route, User $actor, bool $authorizeActor = true): array
    {
        $result = ['created' => [], 'reset' => [], 'cancelled' => []];
        $route->refresh();

        $stops = TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->orderBy('stop_sequence')
            ->with(['transportSchedule.transportStatus', 'transportSchedule.sourceBranch:id,organization_id', 'transportSchedule.items.measurementUnit:id,code', 'transportSchedule.wasteServiceRequest.serviceStatus'])
            ->get();

        $unloadStops = $stops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->keyBy('id');
        $plants = [];

        foreach ($stops as $stop) {
            if (! $stop->isPickup() || $stop->unload_stop_id === null
                || in_array($stop->execution_status, [TransportRouteStop::STATUS_NOT_COLLECTED, TransportRouteStop::STATUS_CANCELLED], true)
                || $stop->transportSchedule?->transportStatus?->code === 'CANC'
                // Revisión de seguridad 2026-11-09 (MEDIO 2): se revalida sobre
                // la solicitud ya bloqueada por el llamador; una que el
                // Generador canceló a la vez no baja a la planta. Segunda
                // pasada (BAJO 4): solo salen las Canceladas y Rechazadas (y
                // sin estado, falla cerrado); Programada o En ejecución siguen.
                || in_array($stop->transportSchedule?->wasteServiceRequest?->serviceStatus?->code, [null, 'CANCELLED', 'REJECTED'], true)) {
                continue;
            }

            $branchId = (int) $unloadStops->get($stop->unload_stop_id)?->unload_branch_id;
            $plants[$branchId][] = $stop;
        }

        // Spec 016 (aclaración 22): una planta puede tener en el recorrido una
        // UR cerrada (Rechazada, Recibida, Cerrada externa) y otra abierta
        // (la que abrió un traspaso); se trabaja sobre la abierta.
        $active = UnloadRequest::query()
            ->where('transport_route_id', $route->id)
            ->where('is_active', true)
            ->with(['unloadRequestStatus', 'items'])
            ->orderBy('id')
            ->get();
        $existing = self::preferOpenPerPlant($active);

        foreach ($plants as $branchId => $pickups) {
            $plantUnloadStops = $unloadStops->where('unload_branch_id', $branchId);
            $desired = self::desiredForPlant($route, $branchId, $pickups, $plantUnloadStops->first());
            $unloadRequest = $existing->get($branchId);

            $external = self::isExternalPlant($branchId);

            // Spec 016 (aclaraciones 24 y 25): las UR cerradas de la planta
            // conservan sus líneas; la abierta solo lleva lo que no está en
            // una línea activa de una cerrada.
            $closedForPlant = $active
                ->where('receiving_branch_id', $branchId)
                ->filter(fn (UnloadRequest $candidate) => $candidate->isClosed());

            if ($closedForPlant->isNotEmpty()) {
                $inClosed = $closedForPlant->flatMap(fn (UnloadRequest $candidate) => $candidate->items->where('is_active', true)->pluck('transport_schedule_item_id'))
                    ->map(fn ($id) => (int) $id)->all();
                $desired['lines'] = array_values(array_filter($desired['lines'], fn (array $line) => ! in_array((int) $line['transport_schedule_item_id'], $inClosed, true)));
                $onlyClosed = $unloadRequest === null || $unloadRequest->isClosed();

                // Aclaración 24: sin nada propio que bajar, la abierta se
                // cancela (como una planta que sale) y los descargues vuelven
                // a la cerrada.
                if ($desired['lines'] === [] && ! $onlyClosed) {
                    $result['cancelled'][] = self::cancelUnloadRequest($unloadRequest, $actor, 'La planta no tiene recolecciones fuera de la Solicitud de Descargue cerrada.', $authorizeActor);
                    TransportRouteStop::query()->whereIn('id', $plantUnloadStops->keys())->where(fn ($query) => $query->whereNull('execution_status')->orWhere('execution_status', TransportRouteStop::STATUS_PENDING))->update(['unload_request_id' => $closedForPlant->first()->id]);

                    continue;
                }

                // Aclaración 25: si la única UR de la planta está cerrada y
                // queda algo fuera de ella, se abre una nueva (como un
                // remanente, aclaración 22); si no queda nada, no se abre.
                if ($desired['lines'] !== [] && $onlyClosed) {
                    $unloadRequest = null;
                }
            }

            if ($unloadRequest === null) {
                $unloadRequest = self::createForPlant($route, $desired, $actor, $external);
                $result['created'][] = $unloadRequest;
            } elseif (! $unloadRequest->isClosed() && self::signature($unloadRequest) !== self::desiredSignature($desired)) {
                if (in_array($unloadRequest->unloadRequestStatus?->code, ['APPROVED', 'INTERMEDIARY_APPROVED'], true)) {
                    // D5 (R17): la planta vuelve a revisar y reagendar.
                    $unloadRequest = UnloadRequestWorkflowService::transition($unloadRequest, $actor, 'SUBMITTED', attributes: [
                        'decided_by' => null, 'decided_at' => null,
                        'intermediary_decided_by' => null, 'intermediary_decided_at' => null,
                        'rejection_reason' => null,
                    ], authorizeActor: $authorizeActor);
                    PlantReceptionScheduleService::voidForUnloadRequestReset($unloadRequest, $actor, 'El transportador reprogramó el recorrido; la planta volverá a agendar la recepción.');
                    $result['reset'][] = $unloadRequest;
                }

                self::applyDesired($unloadRequest, $desired, $actor);
            }

            $unloadRequest = self::syncExternalStatus($unloadRequest, $external, $actor, $authorizeActor);

            // Revisión de seguridad N2: solo se vuelven a ligar los descargues
            // PENDING (o sin estado, que cuenta como pendiente); uno ya
            // ejecutado conserva la UR contra la que se hizo.
            TransportRouteStop::query()->whereIn('id', $plantUnloadStops->keys())->where(fn ($query) => $query->whereNull('execution_status')->orWhere('execution_status', TransportRouteStop::STATUS_PENDING))->update(['unload_request_id' => $unloadRequest->id]);
        }

        foreach ($existing as $branchId => $unloadRequest) {
            if (! isset($plants[$branchId]) && ! $unloadRequest->isClosed()) {
                $result['cancelled'][] = self::cancelUnloadRequest($unloadRequest, $actor, 'La planta salió del recorrido de recolección.', $authorizeActor);
            }
        }

        return $result;
    }

    /** FR-024 (D5): recorrido cancelado -> sus Solicitudes de Descargue activas se cancelan, con sus citas. */
    public static function cancelForRoute(TransportRoute $route, User $actor, string $reason): void
    {
        UnloadRequest::query()
            ->where('transport_route_id', $route->id)
            ->where('is_active', true)
            ->with('unloadRequestStatus')
            ->get()
            ->reject(fn (UnloadRequest $unloadRequest) => $unloadRequest->isClosed())
            ->each(fn (UnloadRequest $unloadRequest) => self::cancelUnloadRequest($unloadRequest, $actor, $reason));
    }

    /**
     * FR-029 (R5): al marcar Descargado, la UR de esa planta toma las
     * cantidades reales de lo recogido (para el manifiesto de descargue); las
     * líneas de recolecciones No recogidas o canceladas se desactivan.
     */
    public static function applyActualsForUnload(TransportRouteStop $unloadStop): void
    {
        if ($unloadStop->unload_request_id === null) {
            return;
        }

        $pickups = TransportRouteStop::query()
            ->where('unload_stop_id', $unloadStop->id)
            ->with('transportSchedule.items')
            ->get();

        // /code-review 2026-11-09 (rendimiento): las líneas de la UR en una
        // sola consulta, por `transport_schedule_item_id`.
        $lines = UnloadRequestItem::query()
            ->where('unload_request_id', $unloadStop->unload_request_id)
            ->whereIn('transport_schedule_item_id', $pickups->flatMap(fn (TransportRouteStop $pickup) => $pickup->transportSchedule?->items->pluck('id') ?? [])->all())
            ->get()
            ->keyBy('transport_schedule_item_id');

        // Spec 014 (T047, decisión del usuario): un residuo ACTIVO de las
        // recolecciones de este descargue sin línea en su UR ya no se salta en
        // silencio (su peso real se perdería, FR-034): 422 y no se descarga.
        $missing = $pickups->flatMap(fn (TransportRouteStop $pickup) => ($pickup->transportSchedule?->items ?? collect())
            ->filter(fn ($scheduleItem) => $scheduleItem->is_active && ! $lines->has($scheduleItem->id)))
            ->values();

        if ($missing->isNotEmpty()) {
            $names = Waste::withTrashed()->whereIn('id', $missing->pluck('waste_id')->unique()->all())->pluck('name')->implode(', ');

            throw ValidationException::withMessages([
                'stop' => ["La Solicitud de Descargue de esta planta no tiene la línea de: {$names}. Recargue el recorrido; si persiste, comuníquese con soporte antes de marcar Descargado."],
            ]);
        }

        foreach ($pickups as $pickup) {
            foreach ($pickup->transportSchedule?->items ?? [] as $scheduleItem) {
                $line = $lines->get($scheduleItem->id);

                if ($line === null) {
                    continue;
                }

                if ($pickup->execution_status === TransportRouteStop::STATUS_COLLECTED) {
                    $line->forceFill(['requested_quantity' => $scheduleItem->actual_quantity ?? $scheduleItem->scheduled_quantity])->save();
                } else {
                    $line->forceFill(['is_active' => false])->save();
                }
            }
        }
    }

    /**
     * Spec 012 (US6): una recolección No recogida ya no baja: sus líneas se
     * desactivan. Spec 016 (aclaraciones 22 y 24, revisión de código): solo
     * en UR abiertas; las cerradas (`UnloadRequest::CLOSED_STATUSES`) no se
     * modifican.
     */
    public static function deactivateLinesForSchedule(TransportSchedule $schedule): void
    {
        UnloadRequestItem::query()
            ->whereIn('transport_schedule_item_id', $schedule->items()->withTrashed()->select('id'))
            ->whereHas('unloadRequest', fn ($query) => $query
                ->where('is_active', true)
                ->whereHas('unloadRequestStatus', fn ($query) => $query->whereNotIn('code', UnloadRequest::CLOSED_STATUSES)))
            ->update(['is_active' => false]);
    }

    /**
     * Spec 016 (aclaración 13): las Solicitudes de Descargue activas del
     * recorrido que se quedaron sin líneas activas se cancelan por el camino
     * normal (`cancelUnloadRequest()`, que libera su cita). No toca las
     * Rechazadas, Cerradas externas ni Recibidas. Corre dentro de la
     * transacción del llamador.
     *
     * T020 (revisión de seguridad, B2): solo entre `$unloadRequestIds`, las UR
     * de las que el llamador (el traspaso) acaba de quitar líneas; otra UR
     * vacía del recorrido no es efecto de esta acción y no se cancela.
     *
     * Aclaración 28: `$silencedGeneratorsByUnloadRequest` (UR => Generadores)
     * pasa a `voidForUnloadRequestReset()` los Generadores que ya reciben la
     * cita cancelada en el correo del traspaso.
     *
     * @param  list<int>  $unloadRequestIds
     * @param  array<int, list<int>>  $silencedGeneratorsByUnloadRequest
     * @return list<UnloadRequest> las canceladas (para el aviso a la planta, T017-T018)
     */
    public static function cancelEmptyForRoute(TransportRoute $route, array $unloadRequestIds, User $actor, string $reason, bool $authorizeActor = true, array $silencedGeneratorsByUnloadRequest = []): array
    {
        if ($unloadRequestIds === []) {
            return [];
        }

        return UnloadRequest::query()
            ->whereKey($unloadRequestIds)
            ->where('transport_route_id', $route->id)
            ->where('is_active', true)
            ->whereDoesntHave('items', fn ($query) => $query->where('is_active', true))
            ->with('unloadRequestStatus')
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->reject(fn (UnloadRequest $unloadRequest) => $unloadRequest->isClosed())
            ->map(fn (UnloadRequest $unloadRequest) => self::cancelUnloadRequest($unloadRequest, $actor, $reason, $authorizeActor, $silencedGeneratorsByUnloadRequest[(int) $unloadRequest->id] ?? []))
            ->values()
            ->all();
    }

    /** @param  list<int>  $silencedGeneratorOrganizationIds  ver `PlantReceptionScheduleService::voidForUnloadRequestReset()` */
    public static function cancelUnloadRequest(UnloadRequest $unloadRequest, User $actor, string $reason, bool $authorizeActor = true, array $silencedGeneratorOrganizationIds = []): UnloadRequest
    {
        $cancelled = UnloadRequestWorkflowService::transition($unloadRequest, $actor, 'CANCELLED', attributes: ['is_active' => false], authorizeActor: $authorizeActor);
        PlantReceptionScheduleService::voidForUnloadRequestReset($cancelled, $actor, $reason, $silencedGeneratorOrganizationIds);

        return $cancelled;
    }

    /**
     * @param  list<TransportRouteStop>  $pickups
     * @return array{header: array<string, mixed>, lines: list<array<string, mixed>>}
     */
    private static function desiredForPlant(TransportRoute $route, int $branchId, array $pickups, ?TransportRouteStop $firstUnload): array
    {
        $lines = [];

        foreach ($pickups as $pickup) {
            $schedule = $pickup->transportSchedule;

            foreach ($schedule->items->where('is_active', true) as $scheduleItem) {
                $lines[] = [
                    'transport_schedule_item_id' => $scheduleItem->id,
                    'waste_id' => $scheduleItem->waste_id,
                    'requested_quantity' => (float) ($scheduleItem->actual_quantity ?? $scheduleItem->scheduled_quantity),
                    'unit_of_measure' => $scheduleItem->measurementUnit?->code ?? 'KG',
                    'packaging_type' => $scheduleItem->packaging_type,
                    'origin_branch_id' => $schedule->source_branch_id,
                    'generator_organization_id' => $schedule->sourceBranch?->organization_id,
                ];
            }
        }

        return [
            'header' => [
                'receiving_branch_id' => $branchId,
                // Revisión de seguridad 2026-11-09 (ALTO 1, D9/D10): la sede de
                // origen va SOLO en las líneas. En la cabecera daría al
                // Generador el camino viejo (spec 010, decisión 16) a la vista
                // completa, con la planta, cuando sus líneas quedan inactivas.
                'origin_branch_id' => null,
                'vehicle_id' => $route->vehicle_id,
                'transport_personnel_id' => $route->transport_personnel_id,
                'assistant_personnel_id' => $route->assistant_personnel_id,
                // R5 + hallazgo de navegador 2026-11-09: sin llegada estimada
                // al descargue, el fin estimado del recorrido (la llegada es
                // anterior) y, si tampoco hay, la salida (siempre presente y
                // del mismo día). Así la UR nunca queda sin fecha.
                'estimated_arrival_at' => $firstUnload?->planned_arrival_at ?? $route->planned_end_at ?? $route->departure_at,
            ],
            'lines' => $lines,
        ];
    }

    private static function createForPlant(TransportRoute $route, array $desired, User $actor, bool $external = false): UnloadRequest
    {
        $unloadRequest = new UnloadRequest;
        $unloadRequest->fill([
            ...$desired['header'],
            'request_number' => self::generateRequestNumber($route->organization_id),
            'priority' => 'NORMAL',
            'is_active' => true,
        ]);
        $unloadRequest->forceFill([
            'tenant_organization_id' => $route->organization_id,
            'carrier_organization_id' => $route->organization_id,
            'transport_route_id' => $route->id,
            'transport_schedule_id' => null,
            'service_modality' => UnloadRequest::MODALITY_COLLECTION,
            'unload_request_status_id' => $external ? self::statusIdFor(self::STATUS_EXTERNAL) : self::submittedStatusId(),
            'submitted_at' => now(),
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ])->save();

        self::syncLines($unloadRequest, $desired['lines'], $actor);

        return $unloadRequest->fresh();
    }

    private static function applyDesired(UnloadRequest $unloadRequest, array $desired, User $actor): void
    {
        $unloadRequest->fill(collect($desired['header'])->except('receiving_branch_id')->all());
        $unloadRequest->forceFill(['updated_by' => $actor->id])->save();

        self::syncLines($unloadRequest, $desired['lines'], $actor);
    }

    /**
     * Las líneas se ligan por `transport_schedule_item_id`; `origin_branch_id`
     * y `generator_organization_id` solo se fijan al crearlas.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function syncLines(UnloadRequest $unloadRequest, array $lines, User $actor): void
    {
        $current = $unloadRequest->items()->where('is_active', true)->get()->keyBy('transport_schedule_item_id');
        $wanted = collect($lines)->keyBy('transport_schedule_item_id');

        foreach ($current as $scheduleItemId => $line) {
            if (! $wanted->has($scheduleItemId)) {
                $line->forceFill(['is_active' => false, 'updated_by' => $actor->id])->save();
                $line->delete();
            }
        }

        $lineNumber = 0;

        foreach ($wanted as $scheduleItemId => $line) {
            $lineNumber++;
            $item = $current->get($scheduleItemId) ?? new UnloadRequestItem;

            if (! $item->exists) {
                $item->forceFill([
                    'tenant_organization_id' => $unloadRequest->tenant_organization_id,
                    'unload_request_id' => $unloadRequest->id,
                    'transport_schedule_item_id' => $scheduleItemId,
                    'origin_branch_id' => $line['origin_branch_id'],
                    'generator_organization_id' => $line['generator_organization_id'],
                    'waste_id' => $line['waste_id'],
                    'is_active' => true,
                    'created_by' => $actor->id,
                ]);
            }

            $item->forceFill([
                'requested_quantity' => $line['requested_quantity'],
                'unit_of_measure' => $line['unit_of_measure'],
                'packaging_type' => $line['packaging_type'],
                'line_number' => $lineNumber,
                'updated_by' => $actor->id,
            ])->save();
        }
    }

    /** Lo que la planta revisa de la UR: si cambia, se actualiza (y vuelve a Enviada si ya la había aprobado, D5). */
    private static function signature(UnloadRequest $unloadRequest): string
    {
        $lines = $unloadRequest->items()->where('is_active', true)->get()
            ->map(fn (UnloadRequestItem $line) => [(int) $line->transport_schedule_item_id, round((float) $line->requested_quantity, 3)])
            ->sortBy(fn (array $line) => $line[0])->values()->all();

        return json_encode([
            $unloadRequest->vehicle_id, $unloadRequest->transport_personnel_id, $unloadRequest->assistant_personnel_id,
            $unloadRequest->estimated_arrival_at?->toIso8601ZuluString(), $lines,
        ]);
    }

    private static function desiredSignature(array $desired): string
    {
        $header = $desired['header'];
        $lines = collect($desired['lines'])
            ->map(fn (array $line) => [(int) $line['transport_schedule_item_id'], round((float) $line['requested_quantity'], 3)])
            ->sortBy(fn (array $line) => $line[0])->values()->all();

        return json_encode([
            $header['vehicle_id'], $header['transport_personnel_id'], $header['assistant_personnel_id'],
            $header['estimated_arrival_at'] === null ? null : Carbon::parse($header['estimated_arrival_at'])->toIso8601ZuluString(), $lines,
        ]);
    }

    /**
     * Spec 015 (T028a, aclaración 11): la planta es de un gestor externo (de
     * referencia) -- mismo criterio que `UnloadReceptionService::modeFor()`,
     * para que la UR y la recepción coincidan.
     */
    public static function isExternalPlant(int $branchId): bool
    {
        $organization = Branch::query()->with('organization')->find($branchId)?->organization;

        return $organization !== null && UnloadReceptionService::modeFor($organization) === UnloadReception::MODE_EXTERNAL;
    }

    /**
     * Spec 015 (T028a, aclaración 11): una UR Enviada de una planta externa
     * pasa a EXTERNAL (nadie la decide: el gestor no tiene usuarios y la
     * recepción no exige UR aprobada, R8); si la receptora vuelve a operar en
     * EcoLink, la EXTERNAL vuelve a Enviada para que la planta la decida.
     */
    private static function syncExternalStatus(UnloadRequest $unloadRequest, bool $external, User $actor, bool $authorizeActor): UnloadRequest
    {
        $unloadRequest->loadMissing('unloadRequestStatus');
        $code = $unloadRequest->unloadRequestStatus?->code;

        if ($external && $code === 'SUBMITTED') {
            return UnloadRequestWorkflowService::transition($unloadRequest, $actor, self::STATUS_EXTERNAL, authorizeActor: $authorizeActor);
        }

        if (! $external && $code === self::STATUS_EXTERNAL) {
            return UnloadRequestWorkflowService::transition($unloadRequest, $actor, 'SUBMITTED', authorizeActor: $authorizeActor);
        }

        return $unloadRequest;
    }

    /**
     * Spec 015 (T028a, aclaración 11): al cerrar una recepción externa, la UR
     * de esa planta pasa a EXTERNAL_CLOSED cuando ya no le queda ningún
     * descargue pendiente en el recorrido (dos descargues en la misma planta
     * comparten UR). Una UR Enviada de antes de marcar al gestor como de
     * referencia pasa primero a EXTERNAL. Efecto automático del cierre (sin
     * rol: la cierra la tripulación).
     */
    public static function closeExternalForStop(TransportRouteStop $unloadStop, User $actor): void
    {
        $unloadRequest = $unloadStop->unload_request_id === null ? null : UnloadRequest::query()->with('unloadRequestStatus')->find($unloadStop->unload_request_id);

        if ($unloadRequest === null || ! in_array($unloadRequest->unloadRequestStatus?->code, ['SUBMITTED', self::STATUS_EXTERNAL], true)) {
            return;
        }

        $pendingElsewhere = TransportRouteStop::query()
            ->where('unload_request_id', $unloadRequest->id)
            ->where('stop_type', TransportRouteStop::TYPE_UNLOAD)
            ->whereKeyNot($unloadStop->id)
            ->where('execution_status', TransportRouteStop::STATUS_PENDING)
            ->exists();

        if ($pendingElsewhere) {
            return;
        }

        if ($unloadRequest->unloadRequestStatus->code === 'SUBMITTED') {
            $unloadRequest = UnloadRequestWorkflowService::transition($unloadRequest, $actor, self::STATUS_EXTERNAL, authorizeActor: false);
        }

        UnloadRequestWorkflowService::transition($unloadRequest, $actor, self::STATUS_EXTERNAL_CLOSED, authorizeActor: false);
    }

    /**
     * Spec 015 (T038a, B1, aclaración 18): el descargue U no tiene
     * recolecciones propias pero recibe un remanente de un parcial anterior
     * (`UnloadReceptionBuilder::offerableRemainders()`). Se asegura la UR de
     * esa planta y recorrido como la crearía `syncForRoute()` (mismo número,
     * cabecera y estado inicial: EXTERNAL si la planta es de un gestor de
     * referencia, si no SUBMITTED) o, si ya existe (índice único por planta y
     * recorrido), se reutiliza; en las dos se agregan las líneas del
     * remanente que falten (en kg, lo pendiente) y la parada queda ligada.
     * Sin remanente no hace nada. Corre dentro de la transacción del llamador
     * (`UnloadReceptionService::open()`, con el recorrido bloqueado).
     */
    public static function ensureForRemainder(TransportRoute $route, TransportRouteStop $unloadStop, User $actor): ?UnloadRequest
    {
        $remainders = UnloadReceptionBuilder::offerableRemainders($unloadStop);

        if ($remainders === []) {
            return null;
        }

        // Spec 016 (aclaración 22): con una UR cerrada y otra abierta de la
        // planta, la abierta (la de la parada primero); si solo hay cerradas,
        // se reutiliza la más antigua, como en la 015.
        $candidates = UnloadRequest::query()
            ->where('transport_route_id', $route->id)
            ->where('receiving_branch_id', $unloadStop->unload_branch_id)
            ->where('is_active', true)
            ->with('unloadRequestStatus')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $open = $candidates->reject(fn (UnloadRequest $candidate) => $candidate->isClosed());
        $unloadRequest = $open->firstWhere('id', $unloadStop->unload_request_id) ?? $open->first() ?? $candidates->first();

        $lines = self::remainderLines($remainders);

        if ($unloadRequest === null) {
            $desired = self::desiredForPlant($route, (int) $unloadStop->unload_branch_id, [], $unloadStop);
            $unloadRequest = self::createForPlant($route, [...$desired, 'lines' => $lines], $actor, self::isExternalPlant((int) $unloadStop->unload_branch_id));
        } else {
            self::appendLines($unloadRequest, $lines, $actor);
        }

        TransportRouteStop::query()->whereKey($unloadStop->id)->update(['unload_request_id' => $unloadRequest->id]);
        $unloadStop->unload_request_id = $unloadRequest->id;

        return $unloadRequest;
    }

    /**
     * Spec 016 (US2, research R3 y R4, aclaración 8): una recolección
     * traspasada a este recorrido (Confirmado o En ruta) entra a la UR de la
     * planta de su descargue: si hay una vigente, se le agregan sus líneas
     * (`appendLines()`), sin devolver la aprobación ni anular la cita; si
     * falta, se crea como la crearía `syncForRoute()` (`createForPlant()`).
     * Corre dentro de la transacción del llamador, con los dos recorridos
     * bloqueados.
     *
     * T020 (revisión de seguridad, M4): la UR se elige de forma determinista
     * -- primero la de la parada de descargue elegida (`unload_request_id`),
     * si sigue vigente, es de este recorrido y planta y no está Rechazada,
     * Cerrada externa ni Recibida; si no, la activa más antigua de la planta
     * fuera de esos estados. Aclaración 22: si no hay ninguna abierta (la de
     * la planta está en uno de esos estados), se abre una UR nueva para la
     * planta en este recorrido, como un remanente; la cerrada no se toca
     * (la unicidad por planta y recorrido cuenta solo las abiertas,
     * migración `2026_11_15_000004`). Solo se vuelve a ligar la parada de
     * descargue elegida.
     */
    public static function appendPickupToRoute(TransportRoute $route, TransportRouteStop $pickup, TransportRouteStop $unloadStop, User $actor): UnloadRequest
    {
        $pickup->load(['transportSchedule.sourceBranch:id,organization_id', 'transportSchedule.items.measurementUnit:id,code']);
        $branchId = (int) $unloadStop->unload_branch_id;
        $desired = self::desiredForPlant($route, $branchId, [$pickup], $unloadStop);

        $candidates = UnloadRequest::query()
            ->where('transport_route_id', $route->id)
            ->where('receiving_branch_id', $branchId)
            ->where('is_active', true)
            ->with('unloadRequestStatus')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $open = $candidates->reject(fn (UnloadRequest $unloadRequest) => $unloadRequest->isClosed());
        $unloadRequest = $open->firstWhere('id', $unloadStop->unload_request_id) ?? $open->first();

        if ($unloadRequest === null) {
            $unloadRequest = self::createForPlant($route, $desired, $actor, self::isExternalPlant($branchId));
        } else {
            self::appendLines($unloadRequest, $desired['lines'], $actor);
        }

        TransportRouteStop::query()->whereKey($unloadStop->id)->update(['unload_request_id' => $unloadRequest->id]);
        // El traspaso reutiliza la instancia de la parada en su bucle.
        $unloadStop->unload_request_id = $unloadRequest->id;
        $unloadStop->syncOriginalAttribute('unload_request_id');

        return $unloadRequest;
    }

    /**
     * Líneas del remanente con los datos del ítem de la programación (residuo,
     * embalaje, sede y Generador de origen); la cantidad es lo pendiente en kg.
     *
     * @param  array<int, string>  $remainders
     * @return list<array<string, mixed>>
     */
    private static function remainderLines(array $remainders): array
    {
        return TransportScheduleItem::query()
            ->whereKey(array_keys($remainders))
            ->with('transportSchedule.sourceBranch:id,organization_id')
            ->orderBy('id')
            ->get()
            ->map(fn ($scheduleItem) => [
                'transport_schedule_item_id' => $scheduleItem->id,
                'waste_id' => $scheduleItem->waste_id,
                'requested_quantity' => (float) $remainders[$scheduleItem->id],
                'unit_of_measure' => 'KG',
                'packaging_type' => $scheduleItem->packaging_type,
                'origin_branch_id' => $scheduleItem->transportSchedule?->source_branch_id,
                'generator_organization_id' => $scheduleItem->transportSchedule?->sourceBranch?->organization_id,
            ])
            ->all();
    }

    /**
     * Agrega a una UR existente las líneas que no tenga activas (por
     * `transport_schedule_item_id`), sin tocar ni desactivar las demás.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function appendLines(UnloadRequest $unloadRequest, array $lines, User $actor): void
    {
        $present = $unloadRequest->items()->where('is_active', true)->pluck('transport_schedule_item_id')->map(fn ($id) => (int) $id)->all();
        $lineNumber = (int) $unloadRequest->items()->max('line_number');

        foreach ($lines as $line) {
            if (in_array((int) $line['transport_schedule_item_id'], $present, true)) {
                continue;
            }

            (new UnloadRequestItem)->forceFill([
                'tenant_organization_id' => $unloadRequest->tenant_organization_id,
                'unload_request_id' => $unloadRequest->id,
                'transport_schedule_item_id' => $line['transport_schedule_item_id'],
                'origin_branch_id' => $line['origin_branch_id'],
                'generator_organization_id' => $line['generator_organization_id'],
                'waste_id' => $line['waste_id'],
                'requested_quantity' => $line['requested_quantity'],
                'unit_of_measure' => $line['unit_of_measure'],
                'packaging_type' => $line['packaging_type'],
                'line_number' => ++$lineNumber,
                'is_active' => true,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ])->save();
        }
    }

    /**
     * Spec 015 (T038a, aclaración 17): al cerrar una recepción en una planta
     * que opera en EcoLink, la UR de esa planta pasa a RECEIVED ("Recibida")
     * cuando ya no le queda ningún descargue pendiente en el recorrido (dos
     * descargues en la misma planta comparten UR), sin exigir que la planta
     * la haya aprobado. Efecto automático de la última firma del MDE.
     */
    public static function closeReceivedForStop(TransportRouteStop $unloadStop, User $actor): void
    {
        self::receiveWhenSettled($unloadStop, $actor);
    }

    /**
     * Spec 015 (T038a, aclaración 17, caso borde): la UR pasa a RECEIVED
     * cuando no le queda ningún descargue PENDING en el recorrido y al menos
     * uno se cerró (UNLOADED). Se re-evalúa también cuando un descargue queda
     * SKIPPED (p. ej. su recolección no se recogió o se canceló) después de
     * cerrarse los demás. Si ninguno se cerró (todos saltados) no pasa a
     * RECEIVED: queda en su estado (en la práctica se cancela al quedarse sin
     * líneas activas, `CollectionRouteExecution::skipUnloadWithoutCollections`).
     * Solo aplica a estados recibibles; la UR externa tiene su propio cierre.
     */
    public static function receiveWhenSettled(TransportRouteStop $unloadStop, User $actor): void
    {
        $unloadRequest = $unloadStop->unload_request_id === null ? null : UnloadRequest::query()->with('unloadRequestStatus')->find($unloadStop->unload_request_id);

        if ($unloadRequest === null || ! $unloadRequest->is_active || ! in_array($unloadRequest->unloadRequestStatus?->code, self::RECEIVABLE_STATUSES, true)) {
            return;
        }

        $unloadStops = TransportRouteStop::query()
            ->where('unload_request_id', $unloadRequest->id)
            ->where('stop_type', TransportRouteStop::TYPE_UNLOAD);

        $pending = (clone $unloadStops)->where('execution_status', TransportRouteStop::STATUS_PENDING)->exists();
        $unloaded = (clone $unloadStops)->where('execution_status', TransportRouteStop::STATUS_UNLOADED)->exists();

        if (! $pending && $unloaded) {
            UnloadRequestWorkflowService::transition($unloadRequest, $actor, self::STATUS_RECEIVED, authorizeActor: false);
        }
    }

    /** Spec 015 (T038a, aclaración 17). */
    public const STATUS_RECEIVED = 'RECEIVED';

    private const RECEIVABLE_STATUSES = ['SUBMITTED', 'INTERMEDIARY_APPROVED', 'APPROVED'];

    /** Spec 015 (T028a, aclaración 11). */
    public const STATUS_EXTERNAL = 'EXTERNAL';

    public const STATUS_EXTERNAL_CLOSED = 'EXTERNAL_CLOSED';

    /**
     * Spec 016 (aclaración 22): una UR por planta -- la abierta más antigua
     * si hay; si no, la cerrada más antigua. Espera las UR ordenadas por id.
     *
     * @param  Collection<int, UnloadRequest>  $unloadRequests
     * @return Collection<int, UnloadRequest>
     */
    private static function preferOpenPerPlant(Collection $unloadRequests): Collection
    {
        return $unloadRequests
            ->groupBy('receiving_branch_id')
            ->map(fn (Collection $forPlant) => $forPlant->first(fn (UnloadRequest $unloadRequest) => ! $unloadRequest->isClosed()) ?? $forPlant->first());
    }

    private static function statusIdFor(string $code): int
    {
        return UnloadRequestStatus::query()->where('code', $code)->value('id')
            ?? throw new \LogicException("Catálogo unload_request_statuses sin el valor '{$code}' sembrado.");
    }

    private static function submittedStatusId(): int
    {
        return UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id')
            ?? throw new \LogicException("Catálogo unload_request_statuses sin el valor 'SUBMITTED' sembrado.");
    }

    private static function findExistingForSchedule(int $transportScheduleId): ?UnloadRequest
    {
        return UnloadRequest::query()->where('transport_schedule_id', $transportScheduleId)->first();
    }

    private static function generateRequestNumber(int $carrierOrganizationId): string
    {
        do {
            $code = sprintf('SOL-%d-%s', $carrierOrganizationId, Str::upper(Str::random(8)));
        } while (UnloadRequest::withTrashed()->where('tenant_organization_id', $carrierOrganizationId)->where('request_number', $code)->exists());

        return $code;
    }
}
