<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Models\TransportRoute;
use App\Models\TransportRouteSegment;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\WorkflowLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Spec 016 (US1, US4; research R1, R2, R3, R9; contracts
 * "POST /collection-routes/{route}/reassign"): acción rápida que cambia el
 * vehículo, el conductor o el auxiliar de un recorrido sin pasar por el
 * editor completo.
 *
 *   - Confirmado (FR-001): actualiza el recorrido y las copias en sus
 *     programaciones; no abre tramo; motivo opcional.
 *   - En ruta (FR-006, FR-009): motivo obligatorio; abre un tramo `TRANSFER`
 *     si cambia el vehículo o `CREW_CHANGE` si no (hora del servidor), y un
 *     `WorkflowLog` `TRANSPORT_ROUTE_SEGMENT` (no hay transición de estado).
 *     Solo las programaciones no finalizadas toman los recursos nuevos: lo
 *     recogido conserva con qué se recogió (FR-010).
 *   - Validaciones de planificación (`CollectionRouteEditor::resourceErrors`)
 *     y cuentas de la tripulación resultante (`CollectionRouteCrew::assertReady`,
 *     spec 014). Exceso de capacidad o cruces solo advierten.
 *   - Solicitudes de Descargue (aclaración 8, R3; modifica D5 de la spec 012):
 *     solo se actualiza el encabezado de las vigentes, sin devolver la
 *     aprobación ni anular la cita. NO usa `syncForRoute`.
 *
 * Transacción con `lockForUpdate()` y `expected_version` (409).
 */
class CollectionRouteReassignment
{
    public const NOTHING_TO_CHANGE = 'NOTHING_TO_CHANGE';

    public const ROUTE_NOT_REASSIGNABLE = 'ROUTE_NOT_REASSIGNABLE';

    public const REASSIGNABLE_STATUSES = ['CONF', 'EJEC'];

    public const RESOURCE_FIELDS = ['vehicle_id', 'transport_personnel_id', 'assistant_personnel_id'];

    /** Advertencias que devuelve la reasignación (FR-002, edge case de cruce de recursos). */
    public const WARNING_CODES = ['CAPACITY_EXCEEDED_KG', 'CAPACITY_EXCEEDED_M3', 'RESOURCE_OVERLAP'];

    /**
     * @param  array<string, mixed>  $input
     * @return array{route: TransportRoute, segment: TransportRouteSegment|null, before: array<string, int|null>, after: array<string, int|null>, reason: string|null, warnings: list<array<string, mixed>>, schedule_ids: list<int>, unload_request_ids: list<int>}
     */
    public static function reassign(TransportRoute $route, array $input, User $actor): array
    {
        $data = Validator::make($input, [
            'expected_version' => ['required', 'integer'],
            'vehicle_id' => ['sometimes', 'required', 'integer'],
            'transport_personnel_id' => ['sometimes', 'required', 'integer'],
            'assistant_personnel_id' => ['sometimes', 'nullable', 'integer'],
            'reason' => ['sometimes', 'nullable', 'string', 'min:3', 'max:2000'],
        ])->validate();

        $result = DB::transaction(function () use ($route, $data, $actor) {
            // Mismo orden de bloqueo que el editor (revisión de seguridad
            // 2026-11-09, MEDIO 2): solicitudes y luego el recorrido.
            CollectionRouteEditor::lockServiceRequests($route);
            $locked = CollectionRouteEditor::lockAndCheckVersion($route, $data['expected_version']);
            $status = $locked->statusCode();

            if (! in_array($status, self::REASSIGNABLE_STATUSES, true)) {
                throw CodedUnprocessable::because(
                    self::ROUTE_NOT_REASSIGNABLE,
                    'status',
                    $status === 'BOR'
                        ? 'Un recorrido en Borrador se modifica desde el editor.'
                        : 'Solo se reasignan recorridos Confirmados o En ruta.',
                    ['status' => $status],
                );
            }

            $before = self::resources($locked);
            // Distingue "no enviado" (no cambia) de `null` (quitar el auxiliar).
            $after = array_merge($before, array_map(
                fn ($value) => $value === null ? null : (int) $value,
                array_intersect_key($data, array_flip(self::RESOURCE_FIELDS)),
            ));

            if ($after === $before) {
                throw CodedUnprocessable::because(self::NOTHING_TO_CHANGE, 'resources', 'No hay cambios: el vehículo, el conductor y el auxiliar son los mismos.');
            }

            $reason = isset($data['reason']) ? trim((string) $data['reason']) : null;
            $reason = $reason === '' ? null : $reason;

            if ($status === 'EJEC' && $reason === null) {
                throw ValidationException::withMessages(['reason' => ['Indique el motivo: el recorrido está En ruta.']]);
            }

            ['errors' => $errors] = (new CollectionRouteEditor)->resourceErrors($locked, $after, (int) $locked->organization_id);

            if ($errors !== []) {
                throw ValidationException::withMessages($errors);
            }

            $locked->forceFill([...$after, 'updated_by' => $actor->id]);
            // Spec 014 (aclaración 30): la tripulación resultante debe tener cuenta.
            CollectionRouteCrew::assertReady($locked, CollectionRouteCrew::CONTEXT_REASSIGN);
            $locked->save();
            $locked->unsetRelation('vehicle')->unsetRelation('driver')->unsetRelation('assistant');

            $scheduleIds = self::updateSchedules($locked, $after, $actor);
            $unloadRequestIds = self::updateUnloadRequests($locked, $after, $actor);

            $segment = null;

            if ($status === 'EJEC') {
                $kind = $after['vehicle_id'] !== $before['vehicle_id'] ? TransportRouteSegment::KIND_TRANSFER : TransportRouteSegment::KIND_CREW_CHANGE;
                $segment = TransportRouteSegment::openFor($locked, $kind, $actor, now(), $reason);
                self::logSegment($locked, $segment, $before, $after, $actor);
            }

            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);
            $fresh = $locked->fresh();

            return [
                'route' => $fresh,
                'segment' => $segment,
                'before' => $before,
                'after' => $after,
                'reason' => $reason,
                'warnings' => self::warnings($fresh),
                'schedule_ids' => $scheduleIds,
                'unload_request_ids' => $unloadRequestIds,
            ];
        });

        // Spec 016 (US5, decisión 4, R8): avisos, ya confirmada la transacción.
        CollectionRouteReassignmentNotifier::afterReassign($result['route'], $result['before'], $result['after'], $result['schedule_ids'], $result['unload_request_ids']);

        return $result;
    }

    /** @return array{vehicle_id: int|null, transport_personnel_id: int|null, assistant_personnel_id: int|null} */
    private static function resources(TransportRoute $route): array
    {
        return array_map(fn ($value) => $value === null ? null : (int) $value, $route->only(self::RESOURCE_FIELDS));
    }

    /**
     * Copias de los recursos en las programaciones del recorrido (R2). Las
     * finalizadas (FIN, CANC) conservan los recursos con que se ejecutaron.
     *
     * @param  array<string, int|null>  $resources
     * @return list<int> las programaciones actualizadas (avisos al Generador, R8)
     */
    private static function updateSchedules(TransportRoute $route, array $resources, User $actor): array
    {
        $query = TransportSchedule::query()
            ->whereIn('id', TransportRouteStop::query()->where('transport_route_id', $route->id)->whereNotNull('transport_schedule_id')->select('transport_schedule_id'))
            ->whereHas('transportStatus', fn ($query) => $query->whereNotIn('code', ['FIN', 'CANC']));
        $ids = (clone $query)->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

        TransportSchedule::query()->whereKey($ids)->update([...$resources, 'updated_by' => $actor->id, 'updated_at' => now()]);

        return $ids;
    }

    /**
     * Aclaración 8 (R3): encabezado de las UR vigentes del recorrido, sin
     * tocar su estado, su aprobación ni su cita.
     *
     * @param  array<string, int|null>  $resources
     * @return list<int> las UR actualizadas (aviso a la planta, R8)
     */
    private static function updateUnloadRequests(TransportRoute $route, array $resources, User $actor): array
    {
        $ids = UnloadRequest::query()
            ->where('transport_route_id', $route->id)
            ->where('is_active', true)
            ->whereHas('unloadRequestStatus', fn ($query) => $query->whereNotIn('code', UnloadRequest::CLOSED_STATUSES))
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        UnloadRequest::query()->whereKey($ids)->update([...$resources, 'updated_by' => $actor->id, 'updated_at' => now()]);

        return $ids;
    }

    /**
     * R9: en EJEC no hay transición; el tramo queda en la historia del
     * recorrido con un `WorkflowLog` directo.
     *
     * @param  array<string, int|null>  $before
     * @param  array<string, int|null>  $after
     */
    private static function logSegment(TransportRoute $route, TransportRouteSegment $segment, array $before, array $after, User $actor): void
    {
        WorkflowLog::query()->create([
            'traceability_uuid' => (string) Str::uuid(),
            'tenant_organization_id' => $route->organization_id,
            'user_id' => $actor->id,
            'process_type' => 'TRANSPORT_ROUTE',
            'process_id' => $route->id,
            'event_code' => 'TRANSPORT_ROUTE_SEGMENT',
            'event_name' => $segment->kind === TransportRouteSegment::KIND_TRANSFER ? 'Transbordo registrado' : 'Cambio de tripulación registrado',
            'description' => "Tramo {$segment->sequence} ({$segment->kind}) del recorrido '{$route->route_code}': {$segment->reason}",
            'previous_status' => 'EJEC',
            'new_status' => 'EJEC',
            'related_entity' => 'transport_route_segments',
            'related_entity_id' => $segment->id,
            'severity' => 'INFO',
            'source' => 'api',
            'metadata' => ['segment_id' => $segment->id, 'kind' => $segment->kind, 'before' => $before, 'after' => $after],
        ]);
    }

    /**
     * FR-002: capacidad (en EJEC el calculador usa lo real de lo recogido, es
     * decir lo que va a bordo; en CONF lo programado) y cruces de recursos.
     *
     * Spec 016 (US2, R4): también la usa el traspaso, solo con las de
     * capacidad del destino (`$codes`).
     *
     * @param  list<string>  $codes
     * @return list<array<string, mixed>>
     */
    public static function warnings(TransportRoute $route, array $codes = self::WARNING_CODES): array
    {
        $route->loadMissing(['vehicle', 'startBranch']);
        $stops = TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->orderBy('stop_sequence')
            ->with(['transportSchedule.items.wasteServiceRequestItem.wasteTreatmentApproval.branchTreatment', 'transportSchedule.wasteServiceRequest', 'unloadBranch'])
            ->get();

        $totals = CollectionRouteLoadCalculator::calculate(
            $route,
            $stops,
            $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityKg($route->vehicle),
            $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityM3($route->vehicle),
            $route->startBranch?->hasConfirmedLocation() ?? false,
        );

        return array_values(array_filter(
            CollectionRouteEditor::warnings($route, $stops, $totals),
            fn (array $warning) => in_array($warning['code'], $codes, true),
        ));
    }
}
