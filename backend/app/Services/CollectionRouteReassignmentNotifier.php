<?php

namespace App\Services;

use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportSchedule;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Notifications\CollectionScheduleNotification;
use App\Notifications\CrewAssignmentChangedNotification;
use App\Notifications\UnloadRequestResourcesChangedNotification;
use App\Policies\CollectionRoutePolicy;
use App\Policies\UnloadRequestPolicy;
use App\Services\Notifications\InboxNotifier;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

/**
 * Spec 016 (US5, decisión 4, aclaraciones 10 y 13; research R8, T018,
 * SC-004): avisos de `CollectionRouteReassignment` y
 * `CollectionRouteStopTransfer`. Se llama DESPUÉS de que la transacción del
 * servicio se confirmó (si falla, no se avisa de lo que no ocurrió) y cada
 * notificación va en cola con `afterCommit`.
 *
 *   - Generadores: UN `CollectionScheduleNotification` REASSIGNED por
 *     Generador con la lista de sus servicios (aclaración 28), con `CollectionRouteLifecycle::notifyGenerator()` (los
 *     mismos destinatarios D9/D10: la organización Generadora con
 *     `service_requests.read`, sin planta ni otras paradas).
 *   - Plantas: `UnloadRequestResourcesChangedNotification` a LOGÍSTICA,
 *     ADMINISTRADOR y OPERACIONES de la organización de la sede receptora.
 *   - Tripulación: `CrewAssignmentChangedNotification` a la cuenta ligada a
 *     cada ficha que entra o sale y, si cambió su vehículo o su compañero,
 *     a quien sigue en su puesto (CHANGED, aclaración 29).
 *
 * Sin cambios, sin aviso.
 * Ningún aviso lleva el motivo (aclaraciones 10 y 19; T020, M3): queda en
 * el `WorkflowLog` y en el evento de seguridad.
 */
final class CollectionRouteReassignmentNotifier
{
    public const PLANT_ROLES = ['LOGÍSTICA', 'ADMINISTRADOR', 'OPERACIONES'];

    private const TIMEZONE = 'America/Bogota';

    /** Etiqueta del cambio de recorrido en un traspaso (no está en `GENERATOR_RELEVANT_CHANGES`). */
    public const ROUTE_CHANGE_LABEL = 'Recorrido';

    /** Ajuste de la prueba en navegador (spec 016): se quitó el auxiliar y no entró otro. */
    public const NO_ASSISTANT_LABEL = 'Sin auxiliar';

    /**
     * Etiqueta de un recurso que cambió (vehículo, conductor o auxiliar):
     * la de `GENERATOR_RELEVANT_CHANGES`, salvo el auxiliar quitado, que se
     * nombra "Sin auxiliar" en vez de solo "Auxiliar".
     */
    public static function resourceChangeLabel(string $field, mixed $newValue): string
    {
        return $field === 'assistant_personnel_id' && $newValue === null
            ? self::NO_ASSISTANT_LABEL
            : CollectionRouteLifecycle::GENERATOR_RELEVANT_CHANGES[$field];
    }

    /**
     * @param  array{vehicle_id: int|null, transport_personnel_id: int|null, assistant_personnel_id: int|null}  $before
     * @param  array{vehicle_id: int|null, transport_personnel_id: int|null, assistant_personnel_id: int|null}  $after
     * @param  list<int>  $scheduleIds  programaciones no finalizadas que tomaron los recursos nuevos
     * @param  list<int>  $unloadRequestIds  UR vigentes actualizadas
     */
    public static function afterReassign(TransportRoute $route, array $before, array $after, array $scheduleIds, array $unloadRequestIds): void
    {
        $changes = collect(CollectionRouteReassignment::RESOURCE_FIELDS)
            ->filter(fn (string $field) => $before[$field] !== $after[$field])
            ->map(fn (string $field) => self::resourceChangeLabel($field, $after[$field]))
            ->values()
            ->all();

        if ($changes === []) {
            return;
        }

        $schedules = TransportSchedule::query()->whereKey($scheduleIds)->orderBy('id')->get();
        self::notifyGenerators($schedules, $schedules->mapWithKeys(fn (TransportSchedule $schedule) => [(int) $schedule->id => $changes])->all());

        foreach ($unloadRequestIds as $unloadRequestId) {
            self::notifyPlant($unloadRequestId, UnloadRequestResourcesChangedNotification::EVENT_RESOURCES_CHANGED);
        }

        self::notifyCrew($route, $before, $after);
    }

    /**
     * @param  array<int, list<string>>  $generatorChanges  programación movida => etiquetas de lo que cambió
     * @param  list<int>  $linesRemoved  UR del origen que perdieron líneas (sin las canceladas)
     * @param  list<int>  $linesAdded  UR del destino que recibieron líneas
     * @param  list<UnloadRequest>  $cancelled  UR del origen canceladas por quedar vacías (aclaración 13)
     * @param  list<int>  $receptionCancelledScheduleIds  programaciones movidas cuya UR cancelada tenía una cita ya notificada al Generador (aclaración 28)
     * @param  list<int>  $cancelledWithAppointment  UR canceladas que tenían una cita vigente (liberada)
     */
    public static function afterTransfer(array $generatorChanges, array $linesRemoved, array $linesAdded, array $cancelled, array $receptionCancelledScheduleIds = [], array $cancelledWithAppointment = []): void
    {
        $schedules = TransportSchedule::query()->whereKey(array_keys($generatorChanges))->orderBy('id')->get();
        self::notifyGenerators($schedules, $generatorChanges, $receptionCancelledScheduleIds);

        foreach ($linesRemoved as $unloadRequestId) {
            self::notifyPlant($unloadRequestId, UnloadRequestResourcesChangedNotification::EVENT_LINES_REMOVED);
        }

        foreach ($linesAdded as $unloadRequestId) {
            self::notifyPlant($unloadRequestId, UnloadRequestResourcesChangedNotification::EVENT_LINES_ADDED);
        }

        foreach ($cancelled as $unloadRequest) {
            self::notifyPlant((int) $unloadRequest->id, UnloadRequestResourcesChangedNotification::EVENT_CANCELLED, in_array((int) $unloadRequest->id, $cancelledWithAppointment, true));
        }
    }

    /**
     * Aclaración 28: un solo `CollectionScheduleNotification` REASSIGNED por
     * Generador (organización destinataria D9/D10 de
     * `CollectionRouteLifecycle::generatorDetails()`), con la lista de sus
     * servicios afectados y, si aplica, la cita cancelada.
     *
     * @param  EloquentCollection<int, TransportSchedule>  $schedules
     * @param  array<int, list<string>>  $changesBySchedule
     * @param  list<int>  $receptionCancelledScheduleIds
     */
    private static function notifyGenerators(EloquentCollection $schedules, array $changesBySchedule, array $receptionCancelledScheduleIds = []): void
    {
        $schedules->loadMissing('assistantPersonnel.person:id,full_name');
        $byGenerator = [];

        foreach ($schedules as $schedule) {
            $resolved = CollectionRouteLifecycle::generatorDetails($schedule, CollectionScheduleNotification::EVENT_REASSIGNED, [
                'changes' => $changesBySchedule[$schedule->id] ?? [],
                'assistant' => $schedule->assistantPersonnel?->person?->full_name,
            ]);

            if ($resolved === null) {
                continue;
            }

            $organizationId = $resolved['organization_id'];
            $byGenerator[$organizationId] ??= ['carrier_name' => $resolved['details']['carrier_name'], 'services' => [], 'reception_cancelled' => false];
            $service = $resolved['details'];
            unset($service['carrier_name']);
            $byGenerator[$organizationId]['services'][] = $service;
            $byGenerator[$organizationId]['reception_cancelled'] = $byGenerator[$organizationId]['reception_cancelled']
                || in_array((int) $schedule->id, $receptionCancelledScheduleIds, true);
        }

        foreach ($byGenerator as $organizationId => $details) {
            OrganizationNotifier::notify((int) $organizationId, 'service_requests.read', new CollectionScheduleNotification(CollectionScheduleNotification::EVENT_REASSIGNED, $details));
        }
    }

    /**
     * Ajuste de la prueba en navegador: el texto del correo sigue el estado
     * real de la UR (aprobada o no) y de su cita (vigente o no). En una
     * cancelación, `$hadAppointment` dice si se liberó una cita.
     */
    private static function notifyPlant(int $unloadRequestId, string $event, ?bool $hadAppointment = null): void
    {
        $unloadRequest = UnloadRequest::query()
            ->with(['receivingBranch:id,organization_id', 'vehicle:id,plate_number', 'transportPersonnel.person:id,full_name', 'assistantPersonnel.person:id,full_name', 'unloadRequestStatus:id,code'])
            ->withExists('activeReceptionSchedule')
            ->find($unloadRequestId);
        $plantOrganizationId = $unloadRequest?->receivingBranch?->organization_id;

        if ($plantOrganizationId === null) {
            return;
        }

        $plantUsers = User::activeUsersInOrganizationWithRoles((int) $plantOrganizationId, self::PLANT_ROLES);
        $notification = new UnloadRequestResourcesChangedNotification($event, [
            'unload_request_id' => (int) $unloadRequest->id,
            'request_number' => (string) $unloadRequest->request_number,
            'plate' => $unloadRequest->vehicle?->plate_number,
            'driver' => $unloadRequest->transportPersonnel?->person?->full_name,
            'assistant' => $unloadRequest->assistantPersonnel?->person?->full_name,
            'approval' => UnloadRequestResourcesChangedNotification::approvalState($unloadRequest->unloadRequestStatus?->code),
            'has_appointment' => $hadAppointment ?? (bool) $unloadRequest->active_reception_schedule_exists,
        ]);

        // Spec 022 (FR-007; T022 H2b): la bandeja, a los mismos usuarios por rol,
        // sin el filtro de correo placeholder, con el permiso que exige ver la
        // solicitud (`UnloadRequestPolicy::view`), revisado al leer.
        InboxNotifier::deliver($notification, $plantUsers, UnloadRequestPolicy::READ_PERMISSION);

        $recipients = $plantUsers->reject(fn (User $user) => UserProvisioningService::hasPlaceholderEmail($user));

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }
    }

    /**
     * Quien no estaba (o cambia de calidad) entra; quien ya no está sale.
     *
     * @param  array<string, int|null>  $before
     * @param  array<string, int|null>  $after
     */
    private static function notifyCrew(TransportRoute $route, array $before, array $after): void
    {
        $crew = function (array $resources): array {
            $members = [];

            if (($resources['transport_personnel_id'] ?? null) !== null) {
                $members[(int) $resources['transport_personnel_id']] = CollectionRouteCrew::CAPACITY_DRIVER;
            }

            if (($resources['assistant_personnel_id'] ?? null) !== null) {
                $members[(int) $resources['assistant_personnel_id']] = CollectionRouteCrew::CAPACITY_ASSISTANT;
            }

            return $members;
        };

        $previous = $crew($before);
        $current = $crew($after);
        $route = $route->fresh() ?? $route;
        $route->loadMissing(['vehicle:id,plate_number', 'driver.person:id,full_name', 'assistant.person:id,full_name']);
        $base = [
            'route_id' => (int) $route->id,
            'route_code' => (string) $route->route_code,
            'date' => $route->departure_at === null ? null : Carbon::parse($route->departure_at)->setTimezone(self::TIMEZONE)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY, HH:mm'),
        ];
        $vehicleChanged = ($before['vehicle_id'] ?? null) !== ($after['vehicle_id'] ?? null);

        foreach ($current as $personnelId => $capacity) {
            if (($previous[$personnelId] ?? null) !== $capacity) {
                self::notifyPersonnel((int) $personnelId, fn () => new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::ENTERED, [
                    ...$base, 'plate' => $route->vehicle?->plate_number, 'capacity' => $capacity,
                ]));

                continue;
            }

            // Aclaración 29: quien sigue en su puesto sabe qué cambió para él
            // (vehículo, su compañero o que quedó sin auxiliar). Sin motivo.
            $partnerField = $capacity === CollectionRouteCrew::CAPACITY_DRIVER ? 'assistant_personnel_id' : 'transport_personnel_id';
            $changes = array_values(array_filter([
                $vehicleChanged ? CollectionRouteLifecycle::GENERATOR_RELEVANT_CHANGES['vehicle_id'] : null,
                ($before[$partnerField] ?? null) !== ($after[$partnerField] ?? null) ? self::resourceChangeLabel($partnerField, $after[$partnerField] ?? null) : null,
            ]));

            if ($changes !== []) {
                self::notifyPersonnel((int) $personnelId, fn () => new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::CHANGED, [
                    ...$base,
                    'plate' => $route->vehicle?->plate_number,
                    'capacity' => $capacity,
                    'changes' => $changes,
                    'driver' => $route->driver?->person?->full_name,
                    'assistant' => $route->assistant?->person?->full_name,
                ]));
            }
        }

        foreach ($previous as $personnelId => $capacity) {
            if (! array_key_exists($personnelId, $current)) {
                // Aclaración 27: la frase de la solo lectura, solo si la conserva.
                self::notifyPersonnel((int) $personnelId, fn (User $user) => new CrewAssignmentChangedNotification(CrewAssignmentChangedNotification::LEFT, [
                    ...$base, 'plate' => null, 'capacity' => $capacity, 'keeps_read_only' => CollectionRoutePolicy::isPastCrewOf($user, $route),
                ]));
            }
        }
    }

    /** @param  callable(User): CrewAssignmentChangedNotification  $notification */
    private static function notifyPersonnel(int $personnelId, callable $notification): void
    {
        $personnel = TransportPersonnel::withTrashed()->find($personnelId);

        if ($personnel === null || ! CollectionRouteCrew::accountReady($personnel)) {
            return;
        }

        $user = User::query()->find($personnel->user_id);

        if ($user === null) {
            return;
        }

        $built = $notification($user);
        // Spec 022 (FR-007): la bandeja, a la cuenta ligada si sigue activa.
        InboxNotifier::deliver($built, [$user]);

        if (! UserProvisioningService::hasPlaceholderEmail($user)) {
            $user->notify($built);
        }
    }
}
