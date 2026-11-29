<?php

namespace App\Services;

use App\Models\MeasurementUnit;
use App\Models\ServiceItemStatus;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Notifications\AdditionalWasteAddedNotification;
use App\Policies\UnloadRequestPolicy;
use App\Services\Notifications\InboxNotifier;
use App\Services\Quantities\WasteQuantityLedger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use LogicException;

/**
 * Spec 014 (US5, FR-028 a FR-035, research R10/R11, contracts §3): residuo
 * adicional del Generador agregado por Logística en un punto de recolección
 * de un recorrido En ruta, antes de marcar Recogido (aclaraciones 16–20).
 *
 *   - `eligible()`: lo que se puede agregar (`WasteEligibilityService::
 *     eligibleApprovals()` con el Generador, la contraparte y la sede del
 *     punto, menos lo ya activo en el punto y lo vencido) y en qué descargue;
 *   - `add()`: en UNA transacción, ítem de la solicitud (ACEPTADO, con sus
 *     instantáneas y la marca `added_on_site_*`), ítem de la programación y
 *     línea en la Solicitud de Descargue del descargue elegido. La línea se
 *     inserta directo, SIN `UnloadRequestAutomationService::syncForRoute()`:
 *     una UR Aprobada sigue Aprobada con su cita (FR-032) y, después del
 *     commit, se avisa a la planta (R11);
 *   - `withdraw()`: retiro con motivo (FR-035); el ítem de la programación y
 *     la línea de descargue se desactivan sin borrarse.
 *
 * Toda escritura: locks (solicitudes, recorrido, parada) y `expected_version`
 * (409), como el resto de acciones del recorrido.
 *
 * Descargue elegible (FR-031): un descargue pendiente, posterior al punto,
 * dentro de `CollectionRouteEditor::unloadScope()` y con su Solicitud de
 * Descargue vigente. Si la recolección ya tiene descargue asignado (siempre,
 * desde la salida del inicio), solo ese: el modelo es UNA recolección -> UN
 * descargue (`unload_stop_id`), del que dependen la carga a bordo, el
 * bloqueo por manifiestos y `applyActualsForUnload()`.
 */
class CollectionStopAdditionalWaste
{
    public const PLANT_WARNING = 'PLANT_NOT_TREATMENT_BRANCH';

    /** Spec 014 (FR-027): "hoy" para la vigencia de la evaluación. */
    private const TIMEZONE = 'America/Bogota';

    /**
     * GET `…/additional-wastes` (contracts §3).
     *
     * @return array{eligible: list<array<string, mixed>>, unload_stops: list<array<string, mixed>>}
     */
    public static function eligible(TransportRoute $route, TransportRouteStop $stop): array
    {
        $route = $route->fresh();
        $stop = self::assertAddable($route, TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $route->id)->first());
        $unloadStops = self::unloadStopsFor($route, $stop);
        $routePlantIds = TransportRouteStop::query()->where('transport_route_id', $route->id)->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->pluck('unload_branch_id')->map(fn ($id) => (int) $id)->all();
        // D9/D10 (P1): la planta del tratamiento solo en el flujo directo.
        $plantVisible = ManifestLoadIssuer::flowIsDirect($stop->transportSchedule?->wasteServiceRequest);

        $serviceRequest = $stop->transportSchedule?->wasteServiceRequest;

        return [
            'eligible' => self::eligibleApprovals($stop)->map(function (WasteTreatmentApproval $approval) use ($plantVisible, $routePlantIds, $route, $serviceRequest, $unloadStops) {
                $plant = $approval->branchTreatment?->branch;

                return [
                    'waste_treatment_approval_id' => $approval->id,
                    'waste' => ['id' => $approval->waste->id, 'name' => $approval->waste->name, 'code' => $approval->waste->code],
                    'treatment' => ['name' => $approval->branchTreatment?->treatment?->name],
                    'treatment_plant' => $plantVisible && $plant !== null ? ['id' => $plant->id, 'name' => $plant->name] : null,
                    'plant_in_route' => $plant !== null && in_array((int) $plant->id, $routePlantIds, true),
                    // Spec 015 (aclaración 16): descargues de `unload_stops` válidos para ESTE residuo (sin la planta de otro gestor).
                    'unload_stop_ids' => $unloadStops
                        ->reject(fn (TransportRouteStop $unload) => self::isPlantOfOtherGestor($route, $serviceRequest, $approval, $unload))
                        ->pluck('id')->values()->all(),
                ];
            })->values()->all(),
            'unload_stops' => $unloadStops->map(fn (TransportRouteStop $unload) => [
                'id' => $unload->id,
                'stop_sequence' => $unload->stop_sequence,
                'branch' => ['id' => $unload->unloadBranch->id, 'name' => $unload->unloadBranch->name],
            ])->values()->all(),
        ];
    }

    /**
     * POST `…/additional-wastes` (FR-030 a FR-032).
     *
     * @return array{route: TransportRoute, item: WasteServiceRequestItem, warnings: list<array<string, mixed>>}
     */
    public static function add(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, int $approvalId, int $unloadStopId, User $actor): array
    {
        [$result, $notify] = DB::transaction(function () use ($route, $stop, $expectedVersion, $approvalId, $unloadStopId, $actor) {
            [$locked, $stop] = self::lockForWrite($route, $stop, $expectedVersion);
            $schedule = $stop->transportSchedule;
            $serviceRequest = $schedule->wasteServiceRequest;

            $approval = WasteTreatmentApproval::query()->with(['waste', 'branchTreatment.treatment'])->find($approvalId);

            if ($approval !== null && self::activeWasteIds($schedule)->contains((int) $approval->waste_id)) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::ALREADY_IN_STOP, 'waste_treatment_approval_id', 'Este residuo ya está en la carga de este punto.');
            }

            if ($approval === null || ! self::eligibleApprovals($stop)->contains(fn (WasteTreatmentApproval $eligible) => $eligible->id === $approval->id)) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::NOT_ELIGIBLE, 'waste_treatment_approval_id', 'El residuo no se puede agregar: debe ser del Generador del punto, estar Aprobado, con la evaluación técnica completa y vigente con la contraparte del servicio, y no estar excluido de la sede.');
            }

            $unloadStop = self::unloadStopsFor($locked, $stop)->firstWhere('id', $unloadStopId);

            if ($unloadStop === null) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::INVALID_UNLOAD_STOP, 'unload_stop_id', 'El punto de descargue indicado no es válido para esta recolección.');
            }

            // Spec 015 (aclaración 16): la planta de otro gestor bloquea; el resto de diferencias sigue como advertencia.
            if (self::isPlantOfOtherGestor($locked, $serviceRequest, $approval, $unloadStop)) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteEditor::PLANT_NOT_TREATMENT_BRANCH, 'unload_stop_id', CollectionRouteEditor::PLANT_OF_OTHER_GESTOR_MESSAGE);
            }

            $unloadRequest = UnloadRequest::query()->whereKey($unloadStop->unload_request_id)->lockForUpdate()->firstOrFail();
            $unloadRequest->load('unloadRequestStatus');
            $plantWarning = self::plantMismatch($locked, $serviceRequest, $approval, $unloadStop);

            $item = self::createRequestItem($serviceRequest, $approval, $stop, $plantWarning, $actor);
            $scheduleItem = self::createScheduleItem($locked, $schedule, $item);
            self::createUnloadLine($unloadRequest, $schedule, $scheduleItem, $actor);

            if ($stop->unload_stop_id === null) {
                $stop->forceFill(['unload_stop_id' => $unloadStop->id])->save();
            }

            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);

            $warnings = $plantWarning
                ? [['code' => self::PLANT_WARNING, 'stop_id' => $stop->id, 'message' => 'La planta de descargue elegida no es la sede del tratamiento aprobado de este residuo.']]
                : [];

            return [
                ['route' => $locked->fresh(), 'item' => $item, 'warnings' => [...$warnings, ...self::capacityWarnings($locked)]],
                $unloadRequest->unloadRequestStatus?->code === 'APPROVED' ? [$unloadRequest, $item] : null,
            ];
        });

        // R11 (FR-032): después del commit, solo si la UR ya estaba Aprobada.
        if ($notify !== null) {
            self::notifyPlant(...$notify);
        }

        return $result;
    }

    /**
     * POST `…/additional-wastes/{item}/withdraw` (FR-035).
     *
     * @return array{route: TransportRoute, item: WasteServiceRequestItem}
     */
    public static function withdraw(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion, int $requestItemId, string $reason, User $actor): array
    {
        return DB::transaction(function () use ($route, $stop, $expectedVersion, $requestItemId, $reason, $actor) {
            [$locked, $stop] = self::lockForWrite($route, $stop, $expectedVersion);
            $schedule = $stop->transportSchedule;

            $item = WasteServiceRequestItem::query()
                ->whereKey($requestItemId)
                ->where('service_request_id', $schedule->waste_service_request_id)
                ->lockForUpdate()
                ->first();

            abort_if($item === null, 404);

            if ((int) $item->added_on_site_stop_id !== (int) $stop->id) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::NOT_ADDED_ON_SITE, 'item', 'Solo se retiran los residuos agregados en este punto.');
            }

            if ($item->withdrawn_at !== null) {
                throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::ALREADY_WITHDRAWN, 'item', 'Este residuo ya se retiró.');
            }

            $item->forceFill(['withdrawn_at' => now(), 'withdrawn_by' => $actor->id, 'withdrawal_reason' => $reason])->save();

            $scheduleItemIds = TransportScheduleItem::query()
                ->where('transport_schedule_id', $schedule->id)
                ->where('waste_service_request_item_id', $item->id)
                ->pluck('id');
            TransportScheduleItem::query()->whereIn('id', $scheduleItemIds)->update(['is_active' => false]);
            UnloadRequestItem::query()->whereIn('transport_schedule_item_id', $scheduleItemIds)->update(['is_active' => false, 'updated_by' => $actor->id]);

            CollectionRouteEditor::refreshTotals($locked, $actor, bumpVersion: true);

            return ['route' => $locked->fresh(), 'item' => $item->fresh()];
        });
    }

    /**
     * Guía de interfaz (`permissions.can_add_additional_waste`): recolección
     * pendiente sin manifiesto de un recorrido En ruta. La elegibilidad la
     * revalida `add()`.
     */
    public static function isAddableStop(TransportRouteStop $stop, bool $routeExecuting): bool
    {
        $schedule = $stop->transportSchedule;

        return $routeExecuting
            && $stop->isPickup()
            && $stop->execution_status === TransportRouteStop::STATUS_PENDING
            && $schedule !== null
            && ($schedule->relationLoaded('activeManifestLoad') ? $schedule->activeManifestLoad : $schedule->activeManifestLoad()->first()) === null;
    }

    /**
     * @return array{0: TransportRoute, 1: TransportRouteStop}
     */
    private static function lockForWrite(TransportRoute $route, TransportRouteStop $stop, int $expectedVersion): array
    {
        // Mismo orden de locks que el editor (MEDIO 2): solicitudes, recorrido, parada.
        CollectionRouteEditor::lockServiceRequests($route);
        $locked = CollectionRouteEditor::lockAndCheckVersion($route, $expectedVersion);
        $lockedStop = TransportRouteStop::query()->whereKey($stop->id)->where('transport_route_id', $locked->id)->lockForUpdate()->first();

        return [$locked, self::assertAddable($locked, $lockedStop)];
    }

    /**
     * Recorrido En ruta; quien programa sigue autorizado (T049, H2);
     * recolección pendiente y sin manifiesto vigente (aclaración 18).
     */
    private static function assertAddable(TransportRoute $route, ?TransportRouteStop $stop): TransportRouteStop
    {
        abort_if($stop === null, 404);

        CollectionRouteCheckpoints::assertExecuting($route);
        $stop->load(['transportSchedule.wasteServiceRequest', 'transportSchedule.activeManifestLoad:id,transport_schedule_id', 'transportSchedule.sourceBranch:id,organization_id']);

        if ($stop->isPickup() && $stop->transportSchedule?->activeManifestLoad !== null) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::MANIFEST_EXISTS, 'stop', 'Este punto ya tiene manifiesto: el residuo adicional se agrega antes de marcar Recogido.');
        }

        if (! $stop->isPickup() || $stop->execution_status !== TransportRouteStop::STATUS_PENDING || $stop->transportSchedule === null) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::STOP_NOT_PENDING, 'stop', 'Solo se agregan o retiran residuos en una recolección pendiente.');
        }

        // T049 (revisión de seguridad T048, H2): como `collect()`, quien
        // programa sigue autorizado (Modalidad 3) antes de ver los elegibles
        // o escribir en la solicitud del Generador.
        if (! CollectionRouteExecution::organizationStillSchedules($route, $stop)) {
            throw CollectionRouteCheckpointRejected::because(CollectionRouteCheckpointRejected::CARRIER_NOT_AUTHORIZED, 'stop', CollectionRouteExecution::UNAUTHORIZED_MESSAGE);
        }

        return $stop;
    }

    /**
     * FR-029: evaluaciones elegibles para el punto. Misma regla que para
     * crear la solicitud (`eligibleApprovals`: residuo APR del Generador,
     * técnica completa, atribuible a la contraparte, sin exclusión en la
     * sede) con la contraparte y el Gestor de la solicitud del punto, menos
     * lo ya activo en el punto y las evaluaciones vencidas.
     *
     * @return Collection<int, WasteTreatmentApproval>
     */
    private static function eligibleApprovals(TransportRouteStop $stop): Collection
    {
        $schedule = $stop->transportSchedule;
        $serviceRequest = $schedule?->wasteServiceRequest;

        // Falla cerrado: una fila vieja sin destinatario no tiene contraparte con quien comparar.
        if ($serviceRequest === null || $serviceRequest->counterparty_organization_id === null || $serviceRequest->gestor_organization_id === null) {
            return collect();
        }

        $counterpartyId = (int) $serviceRequest->counterparty_organization_id;
        $gestorId = (int) $serviceRequest->gestor_organization_id;
        $today = now(self::TIMEZONE)->toDateString();
        $activeWasteIds = self::activeWasteIds($schedule);

        return (new WasteEligibilityService)
            ->eligibleApprovals((int) $serviceRequest->organization_id, $counterpartyId, (int) $schedule->source_branch_id, $counterpartyId === $gestorId ? null : $gestorId)
            ->reject(fn (WasteTreatmentApproval $approval) => $approval->valid_until !== null && $approval->valid_until->toDateString() < $today)
            ->reject(fn (WasteTreatmentApproval $approval) => $activeWasteIds->contains((int) $approval->waste_id))
            ->load('branchTreatment.branch:id,name')
            ->sortBy(fn (WasteTreatmentApproval $approval) => mb_strtolower((string) $approval->waste?->name))
            ->values();
    }

    /** @return Collection<int, int> */
    private static function activeWasteIds(TransportSchedule $schedule): Collection
    {
        return $schedule->items()->where('is_active', true)->pluck('waste_id')->map(fn ($id) => (int) $id);
    }

    /**
     * FR-031 (edge case "Flujo en cadena"): descargues válidos para el punto.
     * Ver el docblock de la clase.
     *
     * @return Collection<int, TransportRouteStop>
     */
    private static function unloadStopsFor(TransportRoute $route, TransportRouteStop $pickup): Collection
    {
        $scope = CollectionRouteEditor::unloadScope((int) $route->organization_id, [$pickup->transportSchedule?->wasteServiceRequest]);

        return TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->where('stop_type', TransportRouteStop::TYPE_UNLOAD)
            ->where('execution_status', TransportRouteStop::STATUS_PENDING)
            ->where('stop_sequence', '>', $pickup->stop_sequence)
            ->when($pickup->unload_stop_id !== null, fn ($query) => $query->whereKey($pickup->unload_stop_id))
            ->whereNotNull('unload_request_id')
            ->whereHas('unloadRequest', fn ($query) => $query
                ->where('is_active', true)
                ->whereHas('unloadRequestStatus', fn ($query) => $query->whereNotIn('code', ['REJECTED', 'CANCELLED'])))
            ->with('unloadBranch')
            ->orderBy('stop_sequence')
            ->get()
            ->filter(fn (TransportRouteStop $unload) => CollectionRouteEditor::isUnloadableBranch($unload->unloadBranch, $scope))
            ->values();
    }

    /**
     * FR-031: la planta del tratamiento aprobado no es la del descargue
     * elegido. Mismo criterio que `CollectionRouteEditor::warnings()`: en la
     * delegada, descargar en una sede propia de quien programa no se advierte.
     */
    private static function plantMismatch(TransportRoute $route, WasteServiceRequest $serviceRequest, WasteTreatmentApproval $approval, TransportRouteStop $unloadStop): bool
    {
        if ($serviceRequest->effectiveFlowType() === WasteServiceRequest::FLOW_DELEGATED
            && (int) $unloadStop->unloadBranch?->organization_id === (int) $route->organization_id) {
            return false;
        }

        $treatmentBranchId = $approval->branchTreatment?->branch_id;

        return $treatmentBranchId !== null && (int) $treatmentBranchId !== (int) $unloadStop->unload_branch_id;
    }

    /**
     * Spec 015 (aclaración 16, hallazgo N4): mismo criterio que al planificar
     * (`CollectionRouteEditor::isPlantOfOtherGestor()`), con el gestor del
     * tratamiento del residuo que se agrega.
     */
    private static function isPlantOfOtherGestor(TransportRoute $route, ?WasteServiceRequest $serviceRequest, WasteTreatmentApproval $approval, TransportRouteStop $unloadStop): bool
    {
        $gestorId = $approval->branchTreatment?->organization_id;

        return CollectionRouteEditor::isPlantOfOtherGestor(
            $unloadStop->unloadBranch,
            $gestorId === null ? [] : [(int) $gestorId],
            $serviceRequest,
            (int) $route->organization_id,
        );
    }

    /** FR-030: instantáneas como en `ServiceRequestController::store()`. */
    private static function createRequestItem(WasteServiceRequest $serviceRequest, WasteTreatmentApproval $approval, TransportRouteStop $stop, bool $plantWarning, User $actor): WasteServiceRequestItem
    {
        $item = new WasteServiceRequestItem;
        $item->forceFill([
            'tenant_organization_id' => $serviceRequest->tenant_organization_id,
            'service_request_id' => $serviceRequest->id,
            'item_sequence' => (int) WasteServiceRequestItem::withTrashed()->where('service_request_id', $serviceRequest->id)->max('item_sequence') + 1,
            'waste_id' => $approval->waste_id,
            'waste_treatment_approval_id' => $approval->id,
            'waste_name_snapshot' => $approval->waste->name,
            'waste_code_snapshot' => $approval->waste->code,
            'treatment_snapshot' => $approval->branchTreatment?->treatment?->name,
            // Sin cantidad estimada: se pesa en el punto (FR-033).
            'estimated_quantity' => null,
            'measurement_unit_id' => self::kgUnitId(),
            'item_status_id' => ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id')
                ?? throw new LogicException("Catálogo service_item_statuses sin el valor 'ACCEPTED' sembrado."),
            'is_active' => true,
            'added_on_site_at' => now(),
            'added_on_site_by' => $actor->id,
            'added_on_site_stop_id' => $stop->id,
            'on_site_plant_warning' => $plantWarning,
        ])->save();

        // Spec 028 (FR-021): la inicial del residuo nuevo (sin peso estimado
        // queda vacía y sin evento; la cargada llega al marcar Recogido).
        WasteQuantityLedger::onServiceRequestSaved([$item->id], $actor);

        return $item;
    }

    /** Cantidades programadas y estimadas en cero (R10). */
    private static function createScheduleItem(TransportRoute $route, TransportSchedule $schedule, WasteServiceRequestItem $item): TransportScheduleItem
    {
        return TransportScheduleItem::query()->create([
            'tenant_organization_id' => $route->organization_id,
            'transport_schedule_id' => $schedule->id,
            'waste_service_request_item_id' => $item->id,
            'waste_id' => $item->waste_id,
            'scheduled_quantity' => 0,
            'measurement_unit_id' => $item->measurement_unit_id,
            'estimated_weight_kg' => 0,
            'estimated_volume_m3' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * Línea en la UR del descargue, con los datos inmutables que fija
     * `UnloadRequestAutomationService::syncLines()` (deciden qué ve cada
     * Generador, D4/D9).
     */
    private static function createUnloadLine(UnloadRequest $unloadRequest, TransportSchedule $schedule, TransportScheduleItem $scheduleItem, User $actor): void
    {
        (new UnloadRequestItem)->forceFill([
            'tenant_organization_id' => $unloadRequest->tenant_organization_id,
            'unload_request_id' => $unloadRequest->id,
            'transport_schedule_item_id' => $scheduleItem->id,
            'origin_branch_id' => $schedule->source_branch_id,
            'generator_organization_id' => $schedule->sourceBranch?->organization_id,
            'waste_id' => $scheduleItem->waste_id,
            'requested_quantity' => 0,
            'unit_of_measure' => 'KG',
            'packaging_type' => null,
            'line_number' => (int) UnloadRequestItem::withTrashed()->where('unload_request_id', $unloadRequest->id)->max('line_number') + 1,
            'is_active' => true,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
        ])->save();
    }

    /**
     * FR-016 de la 012 (escenario 6): exceso de capacidad con lo que queda a
     * bordo; solo advierte.
     *
     * @return list<array<string, mixed>>
     */
    private static function capacityWarnings(TransportRoute $route): array
    {
        $route->loadMissing(['vehicle', 'startBranch']);
        $stops = TransportRouteStop::query()->where('transport_route_id', $route->id)->orderBy('stop_sequence')->with('transportSchedule.items')->get();
        $totals = CollectionRouteLoadCalculator::calculate(
            $route,
            $stops,
            $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityKg($route->vehicle),
            $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityM3($route->vehicle),
            $route->startBranch?->hasConfirmedLocation() ?? false,
        );

        return array_values(array_filter($totals['warnings'], fn (array $warning) => in_array($warning['code'], ['CAPACITY_EXCEEDED_KG', 'CAPACITY_EXCEEDED_M3'], true)));
    }

    /** R11: LOGÍSTICA y ADMINISTRADOR activos de la organización dueña de la planta. */
    private static function notifyPlant(UnloadRequest $unloadRequest, WasteServiceRequestItem $item): void
    {
        $plantOrganizationId = $unloadRequest->receivingOrganizationId();

        if ($plantOrganizationId === null) {
            return;
        }

        $plantUsers = User::activeUsersInOrganizationWithRoles((int) $plantOrganizationId, ['LOGÍSTICA', 'ADMINISTRADOR']);
        $notification = new AdditionalWasteAddedNotification($unloadRequest, $item);

        // Spec 022 (FR-007; T022 H2b): la bandeja, a los mismos usuarios por rol,
        // sin el filtro de correo placeholder, con el permiso que exige ver la
        // solicitud (`UnloadRequestPolicy::view`), revisado al leer.
        InboxNotifier::deliver($notification, $plantUsers, UnloadRequestPolicy::READ_PERMISSION);

        $recipients = $plantUsers->reject(fn (User $user) => UserProvisioningService::hasPlaceholderEmail($user));

        if ($recipients->isNotEmpty()) {
            Notification::send($recipients, $notification);
        }
    }

    private static function kgUnitId(): int
    {
        return MeasurementUnit::query()->where('code', 'KG')->value('id')
            ?? throw new LogicException("Catálogo measurement_units sin el valor 'KG' sembrado.");
    }
}
