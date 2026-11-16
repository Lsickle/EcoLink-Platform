<?php

namespace App\Services;

use App\Http\Controllers\Concerns\AssertsTransportPersonnelIsAssignable;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\SubgestorGestorRelationship;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Notifications\CollectionScheduleNotification;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012 (US5, FR-020 a FR-025, research R5/R7/R13/R17, T050): confirmar,
 * reprogramar y cancelar un recorrido.
 *
 *   - todo en una transacción con `lockForUpdate()` y `expected_version`
 *     (409, R8); las Solicitudes de Descargue se sincronizan en la MISMA
 *     transacción (`UnloadRequestAutomationService::syncForRoute()`);
 *   - los correos a los Generadores salen DESPUÉS del commit (en cola), por
 *     `OrganizationNotifier` con `service_requests.read`: si algo falla no se
 *     avisa de lo que no ocurrió;
 *   - el Gestor de la cadena no recibe estos correos (R13).
 */
class CollectionRouteLifecycle
{
    use AssertsTransportPersonnelIsAssignable;

    /**
     * Cambios de una recolección que le importan al Generador (R13). Spec 016
     * (R8): también los etiquetan los avisos `REASSIGNED`.
     */
    public const GENERATOR_RELEVANT_CHANGES = [
        'scheduled_pickup_at' => 'Fecha y hora de recolección',
        'pickup_window_start' => 'Franja de recolección',
        'pickup_window_end' => 'Franja de recolección',
        'vehicle_id' => 'Vehículo',
        'transport_personnel_id' => 'Conductor',
        'assistant_personnel_id' => 'Auxiliar',
        'items' => 'Residuos o cantidades',
    ];

    /**
     * FR-020/FR-021/FR-022: Borrador -> Confirmado. Una Solicitud de Descargue
     * por planta y un correo a cada Generador.
     *
     * @return array{route: TransportRoute, unload_requests: list<array{id: int, request_number: string, receiving_branch_id: int}>}
     */
    public static function confirm(TransportRoute $route, int $expectedVersion, User $actor): array
    {
        [$confirmed, $sync] = DB::transaction(function () use ($route, $expectedVersion, $actor) {
            // Revisión de seguridad 2026-11-09 (MEDIO 2): solicitudes y luego recorrido.
            CollectionRouteEditor::lockServiceRequests($route);
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);

            if ($locked->statusCode() !== 'BOR') {
                throw ValidationException::withMessages(['status' => ['Solo se puede confirmar un recorrido en Borrador.']]);
            }

            $stops = self::orderedStops($locked);
            $errors = [...self::confirmStopErrors($stops, (int) $locked->organization_id), ...(new self)->resourceErrors($locked)];

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            // Spec 014 (US6, T066, aclaración 30): tripulación con cuenta activa ligada.
            CollectionRouteCrew::assertReady($locked);

            TransportRouteWorkflowService::transition($locked, $actor, 'CONF', [
                'confirmed_at' => now(),
                'confirmed_by' => $actor->id,
                'version' => $locked->version + 1,
                // Decisión 2026-11-10: la dueña confirma = vio el aviso de ubicación.
                ...(CollectionRouteEditor::isOwnerOrganization($locked, $actor) ? ['branch_location_changed_at' => null] : []),
            ]);

            foreach ($stops->where('stop_type', TransportRouteStop::TYPE_PICKUP) as $stop) {
                TransportScheduleWorkflowService::transition($stop->transportSchedule, $actor, 'CONF');
            }

            $sync = UnloadRequestAutomationService::syncForRoute($locked, $actor);

            // Spec 012b (FR-009, SC-004): al confirmar se piden los km después
            // del commit; la confirmación nunca espera ni falla por el servicio.
            $locked->refresh();
            $km = app(RouteKmService::class);
            $pendingLegs = $km->invalidate($locked);
            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: false);
            $km->schedule($locked, $pendingLegs);

            return [$locked, $sync];
        });

        foreach (self::pickupSchedules($confirmed) as $schedule) {
            self::notifyGenerator($schedule, CollectionScheduleNotification::EVENT_CONFIRMED);
        }

        return [
            'route' => $confirmed->fresh(),
            'unload_requests' => collect($sync['created'])->map(fn (UnloadRequest $unloadRequest) => [
                'id' => $unloadRequest->id,
                'request_number' => $unloadRequest->request_number,
                'receiving_branch_id' => $unloadRequest->receiving_branch_id,
            ])->values()->all(),
        ];
    }

    /**
     * US1/US5 (FR-023, FR-025): guarda el recorrido; en Confirmado además
     * sincroniza las Solicitudes de Descargue (vuelta a Enviada D5, planta
     * que sale, planta nueva) y avisa solo a los Generadores afectados.
     *
     * @return array{route: TransportRoute, notified_generators: list<int>, unload_requests_reset: list<array{id: int, request_number: string}>, unload_requests_cancelled: list<array{id: int, request_number: string}>}
     */
    public static function reschedule(TransportRoute $route, array $input, User $actor): array
    {
        $result = (new CollectionRouteEditor)->save(
            $route,
            $input,
            $actor,
            (int) $route->organization_id,
            function (TransportRoute $locked) use ($actor): ?array {
                if ($locked->statusCode() !== 'CONF') {
                    return null;
                }

                // /code-review 2026-11-09 (ALTO 1): un Confirmado guardado debe
                // seguir cumpliendo FR-020 por parada (descargue asignado,
                // solicitud vigente, vínculos y cartera); si no, `syncForRoute()`
                // omitiría la recolección. 422 y se revierte la transacción.
                $errors = self::confirmStopErrors(self::orderedStops($locked), (int) $locked->organization_id);

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }

                return UnloadRequestAutomationService::syncForRoute($locked, $actor);
            },
        );

        $saved = $result['route'];
        $sync = $result['extra'];
        $notified = [];

        if ($sync !== null) {
            $changes = $result['changes'];

            foreach ($changes['added'] as $scheduleId) {
                $notified[] = self::notifyGenerator(TransportSchedule::query()->find($scheduleId), CollectionScheduleNotification::EVENT_CONFIRMED);
            }

            foreach ($changes['removed'] as $removed) {
                $notified[] = self::notifyGenerator(TransportSchedule::withTrashed()->find($removed['schedule_id']), CollectionScheduleNotification::EVENT_REMOVED);
            }

            foreach ($changes['updated'] as $scheduleId => $fields) {
                $labels = collect($fields)->map(fn (string $field) => self::GENERATOR_RELEVANT_CHANGES[$field] ?? null)->filter()->unique()->values()->all();

                if ($labels !== [] && ! in_array($scheduleId, $changes['added'], true)) {
                    $notified[] = self::notifyGenerator(TransportSchedule::query()->find($scheduleId), CollectionScheduleNotification::EVENT_UPDATED, ['changes' => $labels]);
                }
            }
        }

        $present = fn (UnloadRequest $unloadRequest) => ['id' => $unloadRequest->id, 'request_number' => $unloadRequest->request_number];

        return [
            'route' => $saved,
            'notified_generators' => array_values(array_unique(array_filter($notified))),
            'unload_requests_reset' => collect($sync['reset'] ?? [])->map($present)->values()->all(),
            'unload_requests_cancelled' => collect($sync['cancelled'] ?? [])->map($present)->values()->all(),
        ];
    }

    /**
     * FR-024: Borrador o Confirmado -> Cancelado, con motivo. Los residuos
     * vuelven a pendientes, las Solicitudes de Descargue se cancelan (con sus
     * citas, D5) y, si estaba Confirmado, se avisa a los Generadores.
     */
    public static function cancel(TransportRoute $route, int $expectedVersion, string $reason, User $actor): TransportRoute
    {
        [$cancelled, $wasConfirmed] = DB::transaction(function () use ($route, $expectedVersion, $reason, $actor) {
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);
            $fromCode = $locked->statusCode();

            if (! in_array($fromCode, ['BOR', 'CONF'], true)) {
                throw ValidationException::withMessages(['status' => ['Solo se puede cancelar un recorrido en Borrador o Confirmado; uno En ruta se termina marcando sus paradas.']]);
            }

            foreach (self::orderedStops($locked)->where('stop_type', TransportRouteStop::TYPE_PICKUP) as $stop) {
                TransportScheduleWorkflowService::transition($stop->transportSchedule, $actor, 'CANC');
                $stop->forceFill(['execution_status' => TransportRouteStop::STATUS_CANCELLED])->save();
            }

            TransportRouteWorkflowService::transition($locked, $actor, 'CANC', [
                'cancelled_at' => now(),
                'cancelled_by' => $actor->id,
                'cancellation_reason' => $reason,
                'version' => $locked->version + 1,
            ]);

            UnloadRequestAutomationService::cancelForRoute($locked, $actor, 'Se canceló el recorrido de recolección.');

            return [$locked, $fromCode === 'CONF'];
        });

        if ($wasConfirmed) {
            foreach (self::pickupSchedules($cancelled, withTrashed: true) as $schedule) {
                self::notifyGenerator($schedule, CollectionScheduleNotification::EVENT_CANCELLED, ['reason' => $reason]);
            }
        }

        return $cancelled->fresh();
    }

    /**
     * Spec 012 (edge case, contracts/api.md "POST /service-requests/{id}/cancel",
     * T055): el Generador canceló una solicitud que ya está en recorridos.
     *   - recorrido Borrador o Confirmado: la recolección se quita (programación
     *     `CANC`) y, en Confirmado, se actualizan sus Solicitudes de Descargue;
     *   - recorrido En ruta: la parada queda `CANCELLED` (programación `CANC`).
     * Versión +1. Corre en la transacción de la cancelación; es un efecto
     * automático de una acción ya autorizada, así que no exige al Generador los
     * roles del workflow de transporte. Devuelve los avisos para Logística de
     * la organización que programa, que se envían después del commit.
     *
     * @return list<array{organization_id: int, details: array<string, mixed>}>
     */
    public static function removeCancelledServiceRequest(WasteServiceRequest $serviceRequest, User $actor): array
    {
        $stops = TransportRouteStop::query()
            ->where('stop_type', TransportRouteStop::TYPE_PICKUP)
            ->whereHas('transportRoute', fn ($query) => $query->trips())
            ->whereHas('transportSchedule', fn ($query) => $query
                ->where('waste_service_request_id', $serviceRequest->id)
                ->whereHas('transportStatus', fn ($query) => $query->whereNotIn('code', ['CANC', 'FIN'])))
            // Revisión de seguridad 2026-11-09, segunda pasada (BAJO 2): los
            // recorridos se bloquean siempre en el mismo orden para no
            // provocar deadlocks entre dos cancelaciones simultáneas.
            ->orderBy('transport_route_id')
            ->orderBy('id')
            ->get(['id', 'transport_route_id']);

        $notices = [];

        foreach ($stops as $candidate) {
            $route = TransportRoute::query()->whereKey($candidate->transport_route_id)->lockForUpdate()->firstOrFail();
            // BAJO 3: la parada se vuelve a leer con el recorrido ya bloqueado;
            // si Logística la quitó (o la movió) entre tanto, se salta.
            $stop = TransportRouteStop::query()
                ->whereKey($candidate->id)
                ->where('transport_route_id', $route->id)
                ->with('transportSchedule.transportStatus')
                ->first();
            $routeStatus = $route->statusCode();

            if ($stop === null || ! in_array($routeStatus, ['BOR', 'CONF', 'EJEC'], true) || $stop->isResolved()
                || in_array($stop->transportSchedule?->transportStatus?->code, [null, 'CANC', 'FIN'], true)
                || (int) $stop->transportSchedule->waste_service_request_id !== (int) $serviceRequest->id) {
                continue;
            }

            $schedule = $stop->transportSchedule;
            TransportScheduleWorkflowService::transition($schedule, $actor, 'CANC', authorizeActor: false);
            UnloadRequestAutomationService::deactivateLinesForSchedule($schedule);

            if ($routeStatus === 'EJEC') {
                $stop->forceFill(['execution_status' => TransportRouteStop::STATUS_CANCELLED, 'executed_at' => now(), 'executed_by' => $actor->id])->save();
                CollectionRouteExecution::skipUnloadWithoutCollections($stop, $actor, authorizeActor: false);
            } else {
                $stop->delete();

                if ($routeStatus === 'CONF') {
                    UnloadRequestAutomationService::syncForRoute($route, $actor, authorizeActor: false);
                }
            }

            CollectionRouteEditor::refreshTotals($route, $actor, bumpVersion: true);

            $notices[] = ['organization_id' => (int) $route->organization_id, 'details' => [
                'route_id' => $route->id,
                'route_code' => $route->route_code,
                'request_code' => $serviceRequest->request_code,
                'generator_name' => $serviceRequest->organization?->legal_name ?? '',
                'in_route' => $routeStatus === 'EJEC',
            ]];
        }

        return $notices;
    }

    /**
     * FR-020 (R7): al menos una recolección, todas con descargue y su
     * solicitud todavía vigente (aprobada, a cargo de la organización,
     * vínculos activos, cartera no bloqueada). Un error por parada para que
     * Logística quite lo inválido (edge case de vínculo/cartera).
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     * @return array<string, list<string>>
     */
    public static function confirmStopErrors(Collection $stops, int $organizationId): array
    {
        $pickups = $stops->where('stop_type', TransportRouteStop::TYPE_PICKUP);

        if ($pickups->isEmpty()) {
            return ['stops' => ['El recorrido debe tener al menos una recolección para confirmarse.']];
        }

        $errors = [];
        // Revisión spec 015 (hallazgo 6): quién trata residuos, una sola vez.
        $treatingOrganizationIds = UnloadTolerance::treatingOrganizationIds($stops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->map(fn (TransportRouteStop $stop) => $stop->unloadBranch?->organization_id));

        foreach ($stops->values() as $index => $stop) {
            if (! $stop->isPickup()) {
                continue;
            }

            if ($stop->unload_stop_id === null) {
                $errors["stops.{$index}.unload_stop_id"] = ['Esta recolección no tiene un descargue posterior en una planta que le corresponda.'];
            } elseif (CollectionRouteEditor::isPlantOfOtherGestor(
                $stops->firstWhere('id', $stop->unload_stop_id)?->unloadBranch,
                CollectionRouteEditor::treatmentGestorIds((int) $stop->transport_schedule_id),
                $stop->transportSchedule?->wasteServiceRequest,
                $organizationId,
                $treatingOrganizationIds,
            )) {
                // Spec 015 (T029, aclaración 16): se revalida al confirmar.
                $errors["stops.{$index}.unload_stop_id"] = [CollectionRouteEditor::PLANT_OF_OTHER_GESTOR_MESSAGE];
            }

            $problem = self::serviceRequestProblem($stop->transportSchedule?->wasteServiceRequest, $organizationId);

            if ($problem !== null) {
                $errors["stops.{$index}.service_request_id"] = [$problem];
            }
        }

        return $errors;
    }

    /** NULL si la solicitud sigue vigente para programarse (FR-020, R7). */
    public static function serviceRequestProblem(?WasteServiceRequest $serviceRequest, int $organizationId): ?string
    {
        if ($serviceRequest === null) {
            return CollectionRouteEditor::UNAVAILABLE_SERVICE_REQUEST_MESSAGE;
        }

        $serviceRequest->loadMissing('serviceStatus');

        if ($serviceRequest->serviceStatus?->code !== 'APPROVED' || ! SchedulingAuthorization::canSchedule($serviceRequest, $organizationId)) {
            return 'La solicitud ya no está aprobada o ya no le corresponde programarla: quítela del recorrido.';
        }

        if ($serviceRequest->counterparty_organization_id === null) {
            return null;
        }

        $generatorId = (int) $serviceRequest->organization_id;
        $counterpartyId = (int) $serviceRequest->counterparty_organization_id;
        $flowType = $serviceRequest->effectiveFlowType();

        $generatorLinkActive = $flowType === WasteServiceRequest::FLOW_DIRECT
            ? GeneratorGestorRelationship::query()->where('generator_organization_id', $generatorId)->where('gestor_organization_id', $counterpartyId)->where('is_active', true)->exists()
            : GeneratorSubgestorRelationship::query()->where('generator_organization_id', $generatorId)->where('subgestor_organization_id', $counterpartyId)->where('is_active', true)->exists();

        if (! $generatorLinkActive) {
            return 'El vínculo comercial con el Generador ya no está activo: quite esta recolección del recorrido.';
        }

        if ($flowType === WasteServiceRequest::FLOW_CHAIN && ! SubgestorGestorRelationship::isActiveBetween($counterpartyId, $serviceRequest->gestor_organization_id)) {
            return 'El vínculo entre el Subgestor y el Gestor ya no está activo: quite esta recolección del recorrido.';
        }

        if ((new WasteEligibilityService)->carteraBlocks($generatorId, $counterpartyId)) {
            return 'La cartera del Generador bloquea nuevas recolecciones: quite esta recolección del recorrido.';
        }

        return null;
    }

    /**
     * FR-020/FR-025/FR-027: el vehículo y el personal siguen vigentes.
     *
     * @return array<string, list<string>>
     */
    public function resourceErrors(TransportRoute $route): array
    {
        $errors = [];
        $route->loadMissing('vehicle');

        if ($route->vehicle === null || ($problem = CollectionRouteEditor::vehicleProblem($route->vehicle)) !== null) {
            $errors['vehicle_id'] = ['El vehículo '.($problem ?? 'no existe').': reasígnelo antes de continuar.'];
        }

        foreach (['transport_personnel_id', 'assistant_personnel_id'] as $field) {
            if ($route->{$field} === null) {
                continue;
            }

            try {
                $this->assertAssignedTransportPersonnelIsStillAssignable((int) $route->{$field}, (int) $route->organization_id, $field);
            } catch (ValidationException $exception) {
                $errors = [...$errors, ...$exception->errors()];
            }
        }

        return $errors;
    }

    /** @return Collection<int, TransportRouteStop> */
    public static function orderedStops(TransportRoute $route): Collection
    {
        return TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->orderBy('stop_sequence')
            ->with(['transportSchedule.transportStatus', 'transportSchedule.wasteServiceRequest.serviceStatus', 'transportSchedule.items'])
            ->get();
    }

    /** @return iterable<int, TransportSchedule> */
    private static function pickupSchedules(TransportRoute $route, bool $withTrashed = false): iterable
    {
        $scheduleIds = TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->where('stop_type', TransportRouteStop::TYPE_PICKUP)
            ->pluck('transport_schedule_id');

        return TransportSchedule::query()->when($withTrashed, fn ($query) => $query->withTrashed())->whereIn('id', $scheduleIds)->get();
    }

    /**
     * R13: correo al Generador de la recolección, después del commit.
     * Devuelve el id de la organización avisada.
     */
    public static function notifyGenerator(?TransportSchedule $schedule, string $event, array $extra = []): ?int
    {
        $resolved = self::generatorDetails($schedule, $event, $extra);

        if ($resolved === null) {
            return null;
        }

        OrganizationNotifier::notify($resolved['organization_id'], 'service_requests.read', new CollectionScheduleNotification($event, $resolved['details']));

        return $resolved['organization_id'];
    }

    /**
     * Datos del aviso al Generador de una programación, sin enviarlo: la
     * organización destinataria (D9/D10) y el detalle ya resuelto. Spec 016
     * (aclaración 28): `CollectionRouteReassignmentNotifier` los agrupa por
     * Generador en un solo correo.
     *
     * @param  array<string, mixed>  $extra
     * @return array{organization_id: int, details: array<string, mixed>}|null
     */
    public static function generatorDetails(?TransportSchedule $schedule, string $event, array $extra = []): ?array
    {
        if ($schedule === null) {
            return null;
        }

        $schedule->loadMissing([
            'wasteServiceRequest:id,request_code,organization_id',
            'organization:id,legal_name',
            'vehicle:id,plate_number',
            'transportPersonnel.person:id,full_name',
            'items' => fn ($query) => $query->withTrashed(),
            'items.waste:id,name',
            'items.measurementUnit:id,code',
        ]);

        $serviceRequest = $schedule->wasteServiceRequest;

        if ($serviceRequest === null) {
            return null;
        }

        $timezone = 'America/Bogota';
        $start = $schedule->pickup_window_start ?? $schedule->scheduled_pickup_at;
        $end = $schedule->pickup_window_end;
        $items = $schedule->items
            ->filter(fn (TransportScheduleItem $item) => ! in_array($event, [CollectionScheduleNotification::EVENT_CONFIRMED, CollectionScheduleNotification::EVENT_UPDATED, CollectionScheduleNotification::EVENT_REASSIGNED], true)
                || ($item->is_active && $item->deleted_at === null))
            ->map(fn (TransportScheduleItem $item) => sprintf('%s: %s %s', $item->waste?->name ?? 'Residuo', rtrim(rtrim(number_format((float) $item->scheduled_quantity, 3, ',', '.'), '0'), ','), $item->measurementUnit?->code ?? ''))
            ->values()
            ->all();

        return ['organization_id' => (int) $serviceRequest->organization_id, 'details' => [
            'service_request_id' => $serviceRequest->id,
            'request_code' => $serviceRequest->request_code,
            'carrier_name' => $schedule->organization?->legal_name ?? '',
            'date' => $start === null ? null : Carbon::parse($start)->setTimezone($timezone)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY'),
            'window' => $start === null ? null : Carbon::parse($start)->setTimezone($timezone)->format('H:i').($end === null ? '' : ' a '.Carbon::parse($end)->setTimezone($timezone)->format('H:i')),
            'plate' => $schedule->vehicle?->plate_number,
            'driver' => $schedule->transportPersonnel?->person?->full_name,
            'items' => $items,
            ...$extra,
        ]];
    }
}
