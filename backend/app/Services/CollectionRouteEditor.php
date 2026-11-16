<?php

namespace App\Services;

use App\Exceptions\CodedUnprocessable;
use App\Http\Controllers\Concerns\AssertsTransportPersonnelIsAssignable;
use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\Organization;
use App\Models\SubgestorGestorRelationship;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\TransportStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Spec 012 (US1, US3, US7, US8; research R1, R4, R7, R8, R9, R11, R12):
 * crea y edita un recorrido de recolección (Borrador o Confirmado) a partir
 * de la cabecera y la lista COMPLETA de paradas en orden.
 *
 *   - diff por `transport_schedule_id` (recolecciones) e `id` (descargues):
 *     no borra ni recrea lo que no cambió;
 *   - cada recolección es una `transport_schedule` de UNA solicitud, con sus
 *     residuos (`transport_schedule_items`), y copia vehículo, personal y
 *     fecha del recorrido;
 *   - el descargue de cada recolección lo asigna el servidor: el primero
 *     posterior compatible con su solicitud (FR-004);
 *   - la carga se convierte con `LoadMeasurementService` y los totales del
 *     recorrido quedan precalculados para el tablero (R9);
 *   - todo en una transacción con `lockForUpdate()` sobre el recorrido y
 *     `expected_version` (409, FR-026).
 *
 * Los errores de las paradas se devuelven todos juntos (422 por parada).
 * Exceso de capacidad, cruces de recursos y planta distinta de la del
 * tratamiento NO son error: van en `warnings()` (decisión 5, FR-005, S6).
 */
class CollectionRouteEditor
{
    use AssertsTransportPersonnelIsAssignable;

    public const MAX_STOPS = 150;

    /** Spec 011 (T033, hallazgo 3): mismo 422 para "no existe", "no le toca" y "no está aprobada". */
    public const UNAVAILABLE_SERVICE_REQUEST_MESSAGE = 'La solicitud de servicio indicada no está disponible para programarse desde su organización (debe existir, estar a su cargo y tener la aprobación final).';

    /** Cambios hechos al guardar, para avisos y Solicitudes de Descargue (US5). */
    private array $changes = [];

    /**
     * Spec 016 (revisión de código): recolecciones cuyo descargue elegido por
     * `assignUnloads()` es planta de otro gestor; el traspaso las devuelve
     * como `stop_ids` del 422 `PLANT_NOT_TREATMENT_BRANCH`.
     *
     * @var list<int>
     */
    public array $otherGestorPickupIds = [];

    private mixed $extra = null;

    /**
     * @param  array<string, mixed>  $input
     * @return array{route: TransportRoute, changes: array{added: list<int>, removed: list<array{schedule_id: int, service_request_id: int}>, updated: array<int, list<string>>}}
     */
    public function save(?TransportRoute $route, array $input, User $actor, int $organizationId, ?Closure $afterPersist = null): array
    {
        $data = $this->validateStructure($input, $route === null);
        $this->changes = ['added' => [], 'removed' => [], 'updated' => []];

        try {
            $saved = DB::transaction(function () use ($route, $data, $actor, $organizationId, $afterPersist) {
                // Revisión de seguridad 2026-11-09 (MEDIO 2): primero las
                // solicitudes y luego el recorrido, el mismo orden que la
                // cancelación del Generador (`ServiceRequestController::cancel()`).
                self::lockServiceRequests($route, collect($data['stops'] ?? [])->pluck('service_request_id')->filter()->all());
                $locked = $route === null ? null : $this->lockAndCheckVersion($route, $data['expected_version'] ?? null);

                if ($locked !== null && ! in_array($locked->statusCode(), ['BOR', 'CONF'], true)) {
                    throw ValidationException::withMessages([
                        'status' => ['Solo se puede editar un recorrido en Borrador o Confirmado.'],
                    ]);
                }

                $vehicle = $this->validatedHeader($locked, $data, $organizationId);
                $resolvedStops = $this->resolveStops($locked, $data['stops'] ?? [], $organizationId);

                $locked ??= $this->newRoute($organizationId, $actor, $vehicle, $data);

                $this->persistHeader($locked, $data, $vehicle, $actor);
                $this->persistStops($locked, $resolvedStops, $actor);

                // Decisión 2026-11-10: si la organización dueña vuelve a
                // guardar el recorrido, ya vio el aviso BRANCH_LOCATION_CHANGED.
                if ($route !== null && self::isOwnerOrganization($locked, $actor)) {
                    $locked->forceFill(['branch_location_changed_at' => null]);
                }

                // Spec 012b (FR-008 a FR-010, R4): se vacían los tramos
                // calculados cuya firma cambió y, después del commit, el job
                // calcula lo pendiente. El guardado nunca llama al proveedor.
                $km = app(RouteKmService::class);
                $pendingLegs = $km->invalidate($locked);
                $this->refreshTotals($locked, $actor, bumpVersion: $route !== null);
                $km->schedule($locked, $pendingLegs);

                // US5: en Confirmado, las Solicitudes de Descargue se actualizan
                // en la MISMA transacción (CollectionRouteLifecycle::reschedule()).
                $this->extra = $afterPersist === null ? null : $afterPersist($locked, $this->changes);

                return $locked;
            });
        } catch (UniqueConstraintViolationException) {
            // Red del índice parcial `transport_schedule_items_active_unique`
            // (R8): otro recorrido o programación tomó el residuo a la vez.
            throw ValidationException::withMessages([
                'stops' => ['Uno o más residuos ya quedaron asignados a otro recorrido o programación activa. Recargue e intente de nuevo.'],
            ]);
        }

        return ['route' => $saved->fresh(), 'changes' => $this->changes, 'extra' => $this->extra];
    }

    /**
     * Revisión de seguridad 2026-11-09 (MEDIO 2): bloquea, en orden de id, las
     * Solicitudes de Cargue del recorrido (y las que se le quieren agregar)
     * ANTES de bloquear el recorrido -- mismo orden que la cancelación del
     * Generador, que bloquea la solicitud y luego sus recorridos
     * (`CollectionRouteLifecycle::removeCancelledServiceRequest()`). Así una
     * cancelación simultánea espera o se ve ya hecha, nunca a medias. Un
     * deadlock residual lo traduce el controlador a 409.
     *
     * @param  iterable<int|string>  $extraServiceRequestIds
     */
    public static function lockServiceRequests(?TransportRoute $route, iterable $extraServiceRequestIds = []): void
    {
        $ids = collect($extraServiceRequestIds)->map(fn ($id) => (int) $id);

        if ($route !== null) {
            $ids = $ids->merge(TransportSchedule::withTrashed()
                ->whereIn('id', TransportRouteStop::query()->where('transport_route_id', $route->id)->whereNotNull('transport_schedule_id')->select('transport_schedule_id'))
                ->pluck('waste_service_request_id')
                ->map(fn ($id) => (int) $id));
        }

        $ids = $ids->filter()->unique()->sort()->values();

        if ($ids->isEmpty()) {
            return;
        }

        WasteServiceRequest::query()->whereIn('id', $ids->all())->orderBy('id')->lockForUpdate()->pluck('id');
    }

    /**
     * Relee el recorrido con `lockForUpdate()` dentro de la transacción y
     * compara la versión (R8).
     */
    public static function lockAndCheckVersion(TransportRoute $route, mixed $expectedVersion): TransportRoute
    {
        $locked = TransportRoute::query()->whereKey($route->id)->lockForUpdate()->firstOrFail();

        if ($expectedVersion === null || (int) $expectedVersion !== (int) $locked->version) {
            throw new CollectionRouteVersionConflict($locked);
        }

        return $locked;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateStructure(array $input, bool $isCreate): array
    {
        return Validator::make($input, [
            'expected_version' => [$isCreate ? 'prohibited' : 'required', 'integer'],
            'vehicle_id' => ['required', 'integer'],
            'transport_personnel_id' => ['required', 'integer'],
            'assistant_personnel_id' => ['sometimes', 'nullable', 'integer'],
            'start_branch_id' => ['sometimes', 'nullable', 'integer'],
            'departure_at' => ['required', 'date'],
            'planned_end_at' => ['sometimes', 'nullable', 'date', 'after:departure_at'],
            'return_leg_km' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            // Spec 012b (FR-010, contracts "PUT"): origen del km.
            'return_leg_km_source' => ['sometimes', 'nullable', Rule::in([TransportRouteStop::KM_MANUAL, TransportRouteStop::KM_CALCULATED])],
            'observations' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'stops' => ['sometimes', 'array', 'max:'.self::MAX_STOPS],
            'stops.*.stop_type' => ['required', Rule::in([TransportRouteStop::TYPE_PICKUP, TransportRouteStop::TYPE_UNLOAD])],
            'stops.*.id' => ['sometimes', 'nullable', 'integer'],
            'stops.*.transport_schedule_id' => ['sometimes', 'nullable', 'integer'],
            'stops.*.service_request_id' => ['required_if:stops.*.stop_type,PICKUP', 'nullable', 'integer'],
            'stops.*.items' => ['required_if:stops.*.stop_type,PICKUP', 'array', 'max:100'],
            'stops.*.items.*.waste_service_request_item_id' => ['required', 'integer', 'distinct'],
            'stops.*.items.*.scheduled_quantity' => ['required', 'numeric', 'gt:0', 'max:999999999'],
            'stops.*.items.*.container_quantity' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'stops.*.pickup_window_start' => ['sometimes', 'nullable', 'date'],
            'stops.*.pickup_window_end' => ['sometimes', 'nullable', 'date'],
            'stops.*.unload_branch_id' => ['required_if:stops.*.stop_type,UNLOAD', 'nullable', 'integer'],
            'stops.*.planned_arrival_at' => ['sometimes', 'nullable', 'date'],
            'stops.*.leg_km' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100000'],
            // Detrás de `stops.*.stop_type`: una regla comodín que solo existe en
            // algunas paradas, si va primero, reordena `validated()`.
            'stops.*.leg_km_source' => ['sometimes', 'nullable', Rule::in([TransportRouteStop::KM_MANUAL, TransportRouteStop::KM_CALCULATED])],
        ], [
            'stops.max' => 'Un recorrido admite como máximo '.self::MAX_STOPS.' paradas.',
            'stops.*.items.required_if' => 'Cada recolección debe llevar al menos un residuo.',
        ])->validate();
    }

    /**
     * Recursos y base de la organización que programa (FR-015, R7). El
     * vehículo y el personal se exigen vigentes al crear o al CAMBIARLOS;
     * conservarlos no falla aunque hayan dejado de serlo (la confirmación y
     * "En ruta" los revalidan, FR-020/FR-025/FR-027).
     */
    private function validatedHeader(?TransportRoute $route, array $data, int $organizationId): Vehicle
    {
        ['errors' => $errors, 'vehicle' => $vehicle] = $this->resourceErrors($route, $data, $organizationId);

        $startBranchId = self::startBranchId($route, $data, $vehicle);
        $startBranch = $startBranchId === null ? null : Branch::query()->find($startBranchId);

        if ($startBranch === null) {
            $errors['start_branch_id'] = ['Indique el punto de partida: el vehículo no tiene una sede asociada.'];
        } elseif ((int) $startBranch->organization_id !== $organizationId) {
            $errors['start_branch_id'] = ['El punto de partida debe ser una sede de su organización.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $vehicle;
    }

    /**
     * Vehículo, conductor y auxiliar de la organización que programa (R7).
     * Spec 016 (R2, FR-002): también la usa la reasignación rápida
     * (`CollectionRouteReassignment`), con las mismas reglas: solo se exige
     * vigente lo que CAMBIA respecto de `$route`.
     *
     * @param  array{vehicle_id: int|string, transport_personnel_id: int|string, assistant_personnel_id?: int|string|null}  $data
     * @return array{errors: array<string, list<string>>, vehicle: Vehicle|null}
     */
    public function resourceErrors(?TransportRoute $route, array $data, int $organizationId): array
    {
        $errors = [];
        $vehicle = Vehicle::query()->find($data['vehicle_id']);

        if ($vehicle === null || (int) $vehicle->organization_id !== $organizationId) {
            $errors['vehicle_id'] = ['El vehículo indicado no pertenece a su organización.'];
        } elseif (($route === null || (int) $route->vehicle_id !== (int) $vehicle->id) && ($problem = self::vehicleProblem($vehicle)) !== null) {
            $errors['vehicle_id'] = ["El vehículo indicado {$problem}."];
        }

        foreach (['transport_personnel_id', 'assistant_personnel_id'] as $field) {
            $personnelId = $data[$field] ?? null;

            if ($personnelId === null || ($route !== null && (int) $route->{$field} === (int) $personnelId)) {
                continue;
            }

            try {
                $this->assertTransportPersonnelIsAssignable((int) $personnelId, $organizationId, $field);
            } catch (ValidationException $exception) {
                $errors = [...$errors, ...$exception->errors()];
            }
        }

        if (($data['assistant_personnel_id'] ?? null) !== null && (int) $data['assistant_personnel_id'] === (int) $data['transport_personnel_id']) {
            $errors['assistant_personnel_id'] = ['El auxiliar debe ser una persona distinta del conductor.'];
        }

        return ['errors' => $errors, 'vehicle' => $vehicle];
    }

    /**
     * Punto de partida (/code-review 2026-11-09, MEDIO 3): el indicado; si no
     * viene, al editar se conserva el del recorrido y solo al crear se toma
     * la sede base del vehículo.
     *
     * @param  array<string, mixed>  $data
     */
    private static function startBranchId(?TransportRoute $route, array $data, ?Vehicle $vehicle): ?int
    {
        $startBranchId = $data['start_branch_id'] ?? ($route === null ? $vehicle?->branch_id : $route->start_branch_id);

        return $startBranchId === null ? null : (int) $startBranchId;
    }

    /** NULL si el vehículo se puede asignar; si no, el motivo (US2-4, R7). */
    public static function vehicleProblem(Vehicle $vehicle): ?string
    {
        if (! $vehicle->is_active) {
            return 'está inactivo';
        }

        return $vehicle->operational_status === 'ACTIVE' ? null : 'está fuera de servicio';
    }

    /**
     * Valida las paradas (R7, R11) y devuelve la lista ya resuelta. Todos los
     * errores juntos, por parada.
     *
     * @param  list<array<string, mixed>>  $stops
     * @return list<array<string, mixed>>
     */
    private function resolveStops(?TransportRoute $route, array $stops, int $organizationId): array
    {
        $errors = [];
        $existingStops = $route === null
            ? collect()
            : TransportRouteStop::query()->where('transport_route_id', $route->id)->with('transportSchedule')->get()->keyBy('id');
        $existingPickupsBySchedule = $existingStops->filter(fn (TransportRouteStop $stop) => $stop->isPickup())->keyBy('transport_schedule_id');

        $serviceRequests = WasteServiceRequest::query()
            ->with('serviceStatus')
            ->whereIn('id', collect($stops)->pluck('service_request_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');
        $branches = Branch::query()->whereIn('id', collect($stops)->pluck('unload_branch_id')->filter()->unique()->all())->get()->keyBy('id');

        // /code-review 2026-11-09 (rendimiento): residuos de todas las
        // paradas en una consulta, y el chequeo de "ya programado" también.
        $requestItemIds = collect($stops)->flatMap(fn (array $stop) => collect($stop['items'] ?? [])->pluck('waste_service_request_item_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        $requestItems = WasteServiceRequestItem::query()
            ->with(['itemStatus', 'wasteTreatmentApproval'])
            ->whereIn('id', $requestItemIds)
            ->get()
            ->keyBy('id');
        $scheduledElsewhere = $this->itemsScheduledOutsideRoute($requestItemIds, $existingPickupsBySchedule->keys()->filter()->all());

        $seenRequests = [];
        $resolved = [];

        foreach ($stops as $index => $stop) {
            if ($stop['stop_type'] === TransportRouteStop::TYPE_UNLOAD) {
                $existing = null;

                if (($stop['id'] ?? null) !== null) {
                    $existing = $existingStops->get((int) $stop['id']);

                    if ($existing === null || $existing->isPickup()) {
                        $errors["stops.{$index}.id"] = ['El descargue indicado no pertenece a este recorrido.'];
                    }
                }

                $resolved[$index] = ['type' => TransportRouteStop::TYPE_UNLOAD, 'existing' => $existing, 'branch' => $branches->get((int) $stop['unload_branch_id']), 'data' => $stop];

                continue;
            }

            $serviceRequest = $serviceRequests->get((int) $stop['service_request_id']);

            if ($serviceRequest === null
                || $serviceRequest->serviceStatus?->code !== 'APPROVED'
                || ! SchedulingAuthorization::canSchedule($serviceRequest, $organizationId)) {
                $errors["stops.{$index}.service_request_id"] = [self::UNAVAILABLE_SERVICE_REQUEST_MESSAGE];

                continue;
            }

            if (isset($seenRequests[$serviceRequest->id])) {
                $errors["stops.{$index}.service_request_id"] = ['Esta solicitud ya tiene una recolección en el recorrido: agregue sus residuos a esa parada.'];

                continue;
            }

            $seenRequests[$serviceRequest->id] = true;
            $existing = null;

            if (($stop['transport_schedule_id'] ?? null) !== null) {
                $existing = $existingPickupsBySchedule->get((int) $stop['transport_schedule_id']);

                if ($existing === null || (int) $existing->transportSchedule?->waste_service_request_id !== (int) $serviceRequest->id) {
                    $errors["stops.{$index}.transport_schedule_id"] = ['La recolección indicada no pertenece a este recorrido.'];

                    continue;
                }
            }

            $itemErrors = [
                ...$this->windowErrors($index, $stop),
                ...$this->itemErrors($index, $stop['items'] ?? [], $serviceRequest, $requestItems, $scheduledElsewhere, $organizationId),
            ];

            if ($itemErrors !== []) {
                $errors = [...$errors, ...$itemErrors];

                continue;
            }

            $resolved[$index] = ['type' => TransportRouteStop::TYPE_PICKUP, 'existing' => $existing, 'service_request' => $serviceRequest, 'data' => $stop];
        }

        $errors = [...$errors, ...$this->unloadBranchErrors($resolved, $organizationId), ...$this->exclusiveErrors($resolved)];

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return array_values($resolved);
    }

    /**
     * Residuos con una fila activa en `transport_schedule_items` FUERA de este
     * recorrido (/code-review 2026-11-09, MEDIO 4): las programaciones del
     * propio recorrido no cuentan, porque las que no se conservan se quitan
     * en esta misma transacción (y una solicitud va en una sola recolección).
     *
     * @param  list<int>  $requestItemIds
     * @param  list<int>  $routeScheduleIds
     * @return array<int, true>
     */
    private function itemsScheduledOutsideRoute(array $requestItemIds, array $routeScheduleIds): array
    {
        if ($requestItemIds === []) {
            return [];
        }

        return TransportScheduleItem::query()
            ->whereIn('waste_service_request_item_id', $requestItemIds)
            ->where('is_active', true)
            ->when($routeScheduleIds !== [], fn ($query) => $query->whereNotIn('transport_schedule_id', $routeScheduleIds))
            ->pluck('waste_service_request_item_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])
            ->all();
    }

    /**
     * Franja de recolección (/code-review 2026-11-09, BAJO 5): el fin debe
     * ser posterior al inicio.
     *
     * @param  array<string, mixed>  $stop
     * @return array<string, list<string>>
     */
    private function windowErrors(int $index, array $stop): array
    {
        $start = $stop['pickup_window_start'] ?? null;
        $end = $stop['pickup_window_end'] ?? null;

        if ($start === null || $end === null || Carbon::parse($end)->greaterThan(Carbon::parse($start))) {
            return [];
        }

        return ["stops.{$index}.pickup_window_end" => ['El fin de la franja de recolección debe ser posterior a su inicio.']];
    }

    /**
     * @param  Collection<int, WasteServiceRequestItem>  $requestItems
     * @param  array<int, true>  $scheduledElsewhere
     * @return array<string, list<string>>
     */
    private function itemErrors(int $index, array $items, WasteServiceRequest $serviceRequest, Collection $requestItems, array $scheduledElsewhere, int $organizationId): array
    {
        $errors = [];

        foreach ($items as $itemIndex => $item) {
            $field = "stops.{$index}.items.{$itemIndex}.waste_service_request_item_id";
            $requestItem = $requestItems->get((int) $item['waste_service_request_item_id']);

            if ($requestItem === null || (int) $requestItem->service_request_id !== (int) $serviceRequest->id) {
                $errors[$field] = ['El residuo indicado no pertenece a la solicitud de esta recolección.'];
            } elseif (! SchedulingAuthorization::canScheduleItem($requestItem, $serviceRequest, $organizationId)) {
                $errors[$field] = ['El residuo indicado no pertenece a su organización.'];
            } elseif ($requestItem->itemStatus?->code !== 'ACCEPTED') {
                $errors[$field] = ['El residuo debe estar Aceptado antes de poder programarse.'];
            } elseif ($requestItem->withdrawn_at !== null) {
                // Spec 014 (FR-035): retirado en el punto; queda solo en el historial.
                $errors[$field] = ['Este residuo se retiró del servicio en el punto de recolección.'];
            } elseif (isset($scheduledElsewhere[(int) $requestItem->id])) {
                $errors[$field] = ['Este residuo ya está en otro recorrido o programación activa.'];
            }
        }

        return $errors;
    }

    /**
     * Edge case "Planta de descargue": sedes que sirven de planta para un
     * recorrido de `$organizationId` con estas solicitudes. Punto ÚNICO que
     * comparten la validación al guardar, la asignación del descargue
     * (FR-004) y `GET /collection-routes/unload-branches`:
     *   - TODAS las sedes activas de la organización que programa (D10: sin
     *     filtro por tipo de sede);
     *   - en la CADENA, con vínculo Subgestor -> Gestor activo
     *     (`SubgestorGestorRelationship::isActiveBetween()`), SOLO las sedes
     *     del Gestor que ya reciben esos residuos: la sede del tratamiento
     *     aprobado de sus ítems (`waste_service_request_items.waste_treatment_approval_id
     *     -> waste_treatment_approvals.branch_treatment_id -> branch_treatments.branch_id`).
     *     Sin sede identificable del Gestor, ninguna (decisión del usuario
     *     2026-11-09, MEDIO 3: una oficina del Gestor no es planta);
     *   - en la DELEGADA, nunca el Gestor (confirmado por el usuario 2026-11-09),
     *     salvo que sea de referencia (spec 015, T025a, aclaración 9): entonces
     *     también la sede de su tratamiento aprobado, con el mismo filtro que
     *     la cadena (`gestorTreatmentBranchIds()`). Ahí la recepción va en modo
     *     EXTERNAL.
     *
     * `$itemIdsByRequest` (service_request_id => ids de ítems): los ítems que
     * de verdad van en el recorrido (los que quedan y los que se agregan) al
     * guardar. Sin él (`GET unload-branches`, que solo recibe las
     * solicitudes), cuentan todos los ítems Aceptados de cada solicitud.
     *
     * @param  iterable<WasteServiceRequest|null>  $serviceRequests
     * @param  array<int, list<int>>|null  $itemIdsByRequest
     * @return array{organization_ids: list<int>, branch_ids: list<int>}
     */
    public static function unloadScope(int $organizationId, iterable $serviceRequests, ?array $itemIdsByRequest = null): array
    {
        $branchIds = [];

        foreach ($serviceRequests as $serviceRequest) {
            $itemIds = $itemIdsByRequest === null || $serviceRequest === null ? null : ($itemIdsByRequest[$serviceRequest->id] ?? []);

            if ($serviceRequest?->effectiveFlowType() === WasteServiceRequest::FLOW_CHAIN
                && SubgestorGestorRelationship::isActiveBetween($serviceRequest->counterparty_organization_id, $serviceRequest->gestor_organization_id)) {
                $branchIds = [...$branchIds, ...self::gestorTreatmentBranchIds($serviceRequest, $itemIds)];
            }

            if ($serviceRequest?->effectiveFlowType() === WasteServiceRequest::FLOW_DELEGATED && self::isExternalGestor($serviceRequest->gestor_organization_id)) {
                $branchIds = [...$branchIds, ...self::gestorTreatmentBranchIds($serviceRequest, $itemIds)];
            }
        }

        return ['organization_ids' => [$organizationId], 'branch_ids' => array_values(array_unique($branchIds))];
    }

    /**
     * Spec 015 (T025a, aclaración 9): el gestor de la delegada es de
     * referencia (no opera en EcoLink) -- mismo criterio que
     * `UnloadReceptionService::modeFor()`, para que la recepción en su sede
     * sea siempre EXTERNAL.
     */
    private static function isExternalGestor(?int $gestorOrganizationId): bool
    {
        $gestor = $gestorOrganizationId === null ? null : Organization::query()->find($gestorOrganizationId);

        return $gestor !== null && $gestor->isReferenceGestor() && ! $gestor->isOperationalGestor();
    }

    /**
     * Sedes del Gestor de la solicitud donde se tratan sus residuos según la
     * evaluación de cada ítem (MEDIO 3). Revisión de seguridad 2026-11-09,
     * segunda pasada (BAJO 5): solo cuentan
     *   - ítems Aceptados (y, si se indican, solo esos ítems);
     *   - evaluaciones técnicamente completas (`scopeTechnicallyComplete()`:
     *     activa y técnica aprobada) y vigentes (`valid_until` vacío o >= hoy);
     *   - tratamientos de sede activos (`branch_treatments.is_active`).
     *
     * @param  list<int>|null  $itemIds
     * @return list<int>
     */
    private static function gestorTreatmentBranchIds(WasteServiceRequest $serviceRequest, ?array $itemIds = null): array
    {
        if ($serviceRequest->gestor_organization_id === null || $itemIds === []) {
            return [];
        }

        return Branch::query()
            ->where('organization_id', $serviceRequest->gestor_organization_id)
            ->whereIn('id', BranchTreatment::query()
                ->where('is_active', true)
                ->whereIn('id', WasteTreatmentApproval::query()
                    ->technicallyComplete()
                    ->where(fn ($query) => $query->whereNull('valid_until')->orWhereDate('valid_until', '>=', today()))
                    ->whereIn('id', WasteServiceRequestItem::query()
                        ->where('service_request_id', $serviceRequest->id)
                        ->when($itemIds !== null, fn ($query) => $query->whereIn('id', $itemIds))
                        ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
                        ->whereNotNull('waste_treatment_approval_id')
                        ->select('waste_treatment_approval_id'))
                    ->select('branch_treatment_id'))
                ->select('branch_id'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Ítems de cada recolección resuelta (los que quedarán en el recorrido).
     *
     * @param  array<int, array<string, mixed>>  $pickups
     * @return array<int, list<int>>
     */
    private static function itemIdsByRequest(array $pickups): array
    {
        $map = [];

        foreach ($pickups as $pickup) {
            $serviceRequest = $pickup['service_request'] ?? null;

            if ($serviceRequest !== null) {
                $map[$serviceRequest->id] = collect($pickup['data']['items'] ?? [])
                    ->pluck('waste_service_request_item_id')->map(fn ($id) => (int) $id)->values()->all();
            }
        }

        return $map;
    }

    /**
     * Sede que puede recibir un descargue: activa y dentro de `unloadScope()`.
     *
     * @param  array{organization_ids: list<int>, branch_ids: list<int>}  $scope
     */
    public static function isUnloadableBranch(?Branch $branch, array $scope): bool
    {
        return $branch !== null && $branch->is_active
            && (in_array((int) $branch->organization_id, $scope['organization_ids'], true) || in_array((int) $branch->id, $scope['branch_ids'], true));
    }

    /**
     * Planta: ver `unloadScope()`. Si no es la del tratamiento
     * aprobado, solo se advierte (S6), salvo que sea la planta de otro gestor
     * (spec 015, aclaración 16): 422 en `assignUnloads()`.
     *
     * @param  array<int, array<string, mixed>>  $resolved
     * @return array<string, list<string>>
     */
    private function unloadBranchErrors(array $resolved, int $organizationId): array
    {
        $pickups = collect($resolved)->filter(fn (array $stop) => $stop['type'] === TransportRouteStop::TYPE_PICKUP);
        $scope = self::unloadScope($organizationId, $pickups->pluck('service_request'), self::itemIdsByRequest($pickups->all()));

        $errors = [];

        foreach ($resolved as $index => $stop) {
            if ($stop['type'] !== TransportRouteStop::TYPE_UNLOAD) {
                continue;
            }

            if (! self::isUnloadableBranch($stop['branch'], $scope)) {
                $errors["stops.{$index}.unload_branch_id"] = ['La planta de descargue debe ser una sede de su organización o, en la cadena (o en la delegada con un gestor de referencia), la sede del Gestor donde se tratan los residuos de la solicitud.'];
            }
        }

        return $errors;
    }

    /**
     * FR-031 (US7, R11): con una solicitud exclusiva el recorrido lleva solo
     * esa recolección, seguida directamente de su descargue.
     *
     * @param  array<int, array<string, mixed>>  $resolved
     * @return array<string, list<string>>
     */
    private function exclusiveErrors(array $resolved): array
    {
        $pickups = collect($resolved)->filter(fn (array $stop) => $stop['type'] === TransportRouteStop::TYPE_PICKUP);

        if (! $pickups->contains(fn (array $stop) => (bool) $stop['service_request']->is_exclusive_service)) {
            return [];
        }

        $types = collect($resolved)->sortKeys()->pluck('type')->values()->all();
        $valid = $types === [TransportRouteStop::TYPE_PICKUP] || $types === [TransportRouteStop::TYPE_PICKUP, TransportRouteStop::TYPE_UNLOAD];

        return $valid ? [] : [
            'stops' => ['Un servicio exclusivo va solo en el recorrido: una única recolección seguida directamente de su descargue, sin otras paradas.'],
        ];
    }

    private function newRoute(int $organizationId, User $actor, Vehicle $vehicle, array $data): TransportRoute
    {
        $route = new TransportRoute;
        $route->fill([
            'organization_id' => $organizationId,
            'route_code' => $this->generateRouteCode($organizationId),
            'name' => 'Recorrido '.self::bogotaDate($data['departure_at']).' '.$vehicle->plate_number,
            'is_active' => true,
        ]);
        $route->forceFill([
            'tenant_organization_id' => $organizationId,
            'route_kind' => TransportRoute::KIND_TRIP,
            'transport_status_id' => self::statusId('BOR'),
            'version' => 1,
            'created_by' => $actor->id,
        ]);

        return $route;
    }

    private function persistHeader(TransportRoute $route, array $data, Vehicle $vehicle, User $actor): void
    {
        $route->forceFill([
            'vehicle_id' => $vehicle->id,
            'transport_personnel_id' => (int) $data['transport_personnel_id'],
            'assistant_personnel_id' => $data['assistant_personnel_id'] ?? null,
            'start_branch_id' => self::startBranchId($route->exists ? $route : null, $data, $vehicle),
            'departure_at' => Carbon::parse($data['departure_at'])->utc(),
            'planned_end_at' => isset($data['planned_end_at']) ? Carbon::parse($data['planned_end_at'])->utc() : null,
            'route_date' => self::bogotaDate($data['departure_at']),
            'observations' => array_key_exists('observations', $data) ? $data['observations'] : $route->observations,
            'updated_by' => $actor->id,
            // Spec 012b (FR-010): MANUAL guarda lo enviado; CALCULATED lo ignora.
            ...RouteKmService::legChanges($data, 'return_leg_km', 'return_leg_km_source', $route->return_leg_km, $route->return_leg_km_source, 'return_leg'),
        ])->save();
    }

    /**
     * @param  list<array<string, mixed>>  $resolvedStops
     */
    private function persistStops(TransportRoute $route, array $resolvedStops, User $actor): void
    {
        $keptIds = collect($resolvedStops)->map(fn (array $stop) => $stop['existing']?->id)->filter()->all();
        $isConfirmed = $route->statusCode() === 'CONF';

        TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->whereNotIn('id', $keptIds)
            ->with('transportSchedule')
            ->get()
            ->each(fn (TransportRouteStop $stop) => $this->removeStop($stop, $actor, $isConfirmed));

        $sequence = 0;
        $persisted = [];

        foreach ($resolvedStops as $index => $resolved) {
            $sequence++;
            $data = $resolved['data'];
            $stop = $resolved['existing'] ?? new TransportRouteStop;
            $schedule = null;

            if ($resolved['type'] === TransportRouteStop::TYPE_PICKUP) {
                $schedule = $this->upsertSchedule($route, $resolved, $actor, $isConfirmed);
                $stop->forceFill(['transport_schedule_id' => $schedule->id, 'unload_branch_id' => null, 'planned_arrival_at' => null]);
            } else {
                $stop->forceFill([
                    'transport_schedule_id' => null,
                    'unload_branch_id' => (int) $data['unload_branch_id'],
                    'planned_arrival_at' => isset($data['planned_arrival_at']) ? Carbon::parse($data['planned_arrival_at'])->utc() : null,
                ]);
            }

            $stop->forceFill([
                'tenant_organization_id' => $route->organization_id,
                'transport_route_id' => $route->id,
                'stop_type' => $resolved['type'],
                'stop_sequence' => $sequence,
                'execution_status' => $stop->execution_status ?? TransportRouteStop::STATUS_PENDING,
                // Spec 012b (FR-010, contracts "PUT"): origen del km del tramo.
                ...RouteKmService::legChanges($data, 'leg_km', 'leg_km_source', $stop->exists ? $stop->leg_km : null, $stop->exists ? $stop->leg_km_source : null, 'leg'),
            ])->save();

            $persisted[] = ['stop' => $stop, 'schedule' => $schedule, 'service_request' => $resolved['service_request'] ?? null, 'data' => $data, 'index' => $index];
        }

        $this->assignUnloads($route, $persisted);
    }

    private function removeStop(TransportRouteStop $stop, User $actor, bool $isConfirmed): void
    {
        $schedule = $stop->transportSchedule;
        $stop->delete();

        if ($schedule === null) {
            return;
        }

        $this->changes['removed'][] = ['schedule_id' => $schedule->id, 'service_request_id' => $schedule->waste_service_request_id];

        if ($isConfirmed) {
            // Data-model: quitar de un Confirmado = CANC (libera los residuos).
            TransportScheduleWorkflowService::transition($schedule, $actor, 'CANC');

            return;
        }

        $schedule->items()->update(['is_active' => false]);
        $schedule->items()->delete();
        $schedule->delete();
    }

    /**
     * @param  array<string, mixed>  $resolved
     */
    private function upsertSchedule(TransportRoute $route, array $resolved, User $actor, bool $isConfirmed): TransportSchedule
    {
        /** @var WasteServiceRequest $serviceRequest */
        $serviceRequest = $resolved['service_request'];
        $data = $resolved['data'];
        $schedule = $resolved['existing']?->transportSchedule;
        $isNew = $schedule === null;

        $windowStart = isset($data['pickup_window_start']) ? Carbon::parse($data['pickup_window_start'])->utc() : null;
        $windowEnd = isset($data['pickup_window_end']) ? Carbon::parse($data['pickup_window_end'])->utc() : null;

        $attributes = [
            'vehicle_id' => $route->vehicle_id,
            'transport_personnel_id' => $route->transport_personnel_id,
            'assistant_personnel_id' => $route->assistant_personnel_id,
            'scheduled_pickup_at' => $windowStart ?? $route->departure_at,
            'pickup_window_start' => $windowStart,
            'pickup_window_end' => $windowEnd,
            'requires_special_handling' => false,
        ];

        if ($isNew) {
            $schedule = new TransportSchedule;
            $schedule->fill([
                ...$attributes,
                'tenant_organization_id' => $route->organization_id,
                'organization_id' => $route->organization_id,
                'waste_service_request_id' => $serviceRequest->id,
                'schedule_number' => $this->generateScheduleNumber($route->organization_id),
                'source_branch_id' => $serviceRequest->branch_id,
                'is_active' => true,
            ]);
            $schedule->forceFill(['transport_status_id' => self::statusId('BOR'), 'created_by' => $actor->id, 'updated_by' => $actor->id])->save();
        } else {
            $changed = collect($attributes)->filter(fn ($value, string $key) => ! self::sameValue($schedule->{$key}, $value))->keys()->all();
            $schedule->fill($attributes);
            $schedule->updated_by = $actor->id;
            $schedule->save();

            if ($changed !== []) {
                $this->changes['updated'][$schedule->id] = $changed;
            }
        }

        $itemsChanged = $this->syncItems($schedule, $data['items'], $route->organization_id);

        if (! $isNew && $itemsChanged) {
            $this->changes['updated'][$schedule->id] = [...($this->changes['updated'][$schedule->id] ?? []), 'items'];
        }

        if ($isNew) {
            $this->changes['added'][] = $schedule->id;

            if ($isConfirmed) {
                TransportScheduleWorkflowService::transition($schedule, $actor, 'CONF');
            }
        }

        return $schedule;
    }

    /** @return bool true si cambió algún residuo o cantidad */
    private function syncItems(TransportSchedule $schedule, array $items, int $tenantOrganizationId): bool
    {
        $current = $schedule->items()->get()->keyBy('waste_service_request_item_id');
        $wanted = collect($items)->keyBy(fn (array $item) => (int) $item['waste_service_request_item_id']);
        $changed = false;

        foreach ($current as $requestItemId => $scheduleItem) {
            if (! $wanted->has($requestItemId)) {
                $scheduleItem->forceFill(['is_active' => false])->save();
                $scheduleItem->delete();
                $changed = true;
            }
        }

        $requestItems = WasteServiceRequestItem::query()->with(['measurementUnit', 'serviceRequest'])->whereIn('id', $wanted->keys()->all())->get()->keyBy('id');
        $requestItemsCount = WasteServiceRequestItem::query()->where('service_request_id', $schedule->waste_service_request_id)->count();

        foreach ($wanted as $requestItemId => $item) {
            $requestItem = $requestItems->get($requestItemId);
            $quantity = (float) $item['scheduled_quantity'];
            $containers = isset($item['container_quantity']) ? (int) $item['container_quantity'] : null;
            $load = LoadMeasurementService::forRequestItem($requestItem, $quantity, $containers, $requestItemsCount);

            $attributes = [
                'scheduled_quantity' => $quantity,
                'measurement_unit_id' => $requestItem->measurement_unit_id,
                'container_quantity' => $containers,
                'estimated_weight_kg' => $load['kg'],
                'estimated_volume_m3' => $load['m3'],
            ];

            $scheduleItem = $current->get($requestItemId);

            if ($scheduleItem === null) {
                TransportScheduleItem::query()->create([
                    ...$attributes,
                    'tenant_organization_id' => $tenantOrganizationId,
                    'transport_schedule_id' => $schedule->id,
                    'waste_service_request_item_id' => $requestItemId,
                    'waste_id' => $requestItem->waste_id,
                    'is_active' => true,
                ]);
                $changed = true;

                continue;
            }

            if (! self::sameValue($scheduleItem->scheduled_quantity, $quantity) || $scheduleItem->container_quantity !== $containers) {
                $changed = true;
            }

            $scheduleItem->fill($attributes)->save();
        }

        $schedule->forceFill([
            'estimated_weight_kg' => $schedule->items()->sum('estimated_weight_kg'),
            'estimated_volume_m3' => $schedule->items()->sum('estimated_volume_m3'),
        ])->save();

        return $changed;
    }

    /**
     * FR-004: cada recolección baja en el PRIMER descargue posterior
     * compatible con su solicitud: una planta de la organización que
     * programa o, en la cadena, una del Gestor de la solicitud.
     *
     * /code-review 2026-11-09 (rendimiento): `unloadScope()` se calcula una
     * vez por solicitud y la programación es la que ya se guardó.
     *
     * Spec 016 (US2, research R4): público para el traspaso de recolecciones
     * a un recorrido Borrador o Confirmado (`CollectionRouteStopTransfer`),
     * con el mismo comportamiento; la elección de cada descargue está en
     * `chooseUnload()`, que también usa el traspaso a un recorrido En ruta.
     *
     * @param  list<array{stop: TransportRouteStop, schedule: TransportSchedule|null, service_request: WasteServiceRequest|null, data: array<string, mixed>, index: int}>  $persisted
     */
    public function assignUnloads(TransportRoute $route, array $persisted): void
    {
        $plants = self::plantsFor(collect($persisted)->pluck('stop'));
        $treatingOrganizationIds = UnloadTolerance::treatingOrganizationIds($plants->pluck('organization_id'));
        $scopes = [];
        $otherGestorErrors = [];

        foreach ($persisted as $position => $entry) {
            $stop = $entry['stop'];

            if (! $stop->isPickup()) {
                continue;
            }

            $scopeKey = (int) $entry['service_request']?->id;
            $scope = $scopes[$scopeKey] ??= self::unloadScope((int) $route->organization_id, [$entry['service_request']], self::itemIdsByRequest([$entry]));
            ['unload' => $unload, 'other_gestor' => $isOtherGestor] = self::chooseUnload($route, $stop, $entry['service_request'], $scope, collect($persisted)->slice($position + 1), $plants, $treatingOrganizationIds);

            if ($isOtherGestor) {
                $otherGestorErrors["stops.{$unload['index']}.unload_branch_id"] = [self::PLANT_OF_OTHER_GESTOR_MESSAGE];
                $this->otherGestorPickupIds[] = (int) $stop->id;
            }

            $unloadStop = $unload['stop'] ?? null;
            $stop->forceFill(['unload_stop_id' => $unloadStop?->id])->save();

            $schedule = $entry['schedule'] ?? TransportSchedule::query()->find($stop->transport_schedule_id);

            if ((int) $schedule->destination_branch_id !== (int) $unloadStop?->unload_branch_id) {
                if ($schedule->destination_branch_id !== null || $unloadStop !== null) {
                    $this->changes['updated'][$schedule->id] = array_values(array_unique([...($this->changes['updated'][$schedule->id] ?? []), 'destination_branch_id']));
                }

                $schedule->forceFill(['destination_branch_id' => $unloadStop?->unload_branch_id])->save();
            }
        }

        if ($otherGestorErrors !== []) {
            $exception = CodedUnprocessable::withMessages($otherGestorErrors);
            $exception->apiCode = self::PLANT_NOT_TREATMENT_BRANCH;

            throw $exception;
        }
    }

    /**
     * Plantas (sedes) de los descargues de una lista de paradas, por id.
     *
     * @param  Collection<int, TransportRouteStop>  $stops
     * @return Collection<int, Branch>
     */
    public static function plantsFor(Collection $stops): Collection
    {
        return Branch::query()
            ->whereIn('id', $stops->pluck('unload_branch_id')->filter()->unique()->all())
            ->get()
            ->keyBy('id');
    }

    /**
     * FR-004 y spec 015 (T029, aclaración 16): de los `$candidates` (paradas
     * en orden, como `['stop' => …]`), el primer descargue compatible con la
     * recolección; primero una planta que corresponda al gestor del
     * tratamiento y, si solo queda la de otro gestor, esa (`other_gestor`),
     * para que el llamador devuelva el 422 PLANT_NOT_TREATMENT_BRANCH.
     *
     * @param  array{organization_ids: list<int>, branch_ids: list<int>}  $scope
     * @param  Collection<int, array<string, mixed>>  $candidates
     * @param  Collection<int, Branch>  $plants
     * @param  list<int>  $treatingOrganizationIds
     * @return array{unload: array<string, mixed>|null, other_gestor: bool}
     */
    public static function chooseUnload(TransportRoute $route, TransportRouteStop $pickup, ?WasteServiceRequest $serviceRequest, array $scope, Collection $candidates, Collection $plants, array $treatingOrganizationIds): array
    {
        $candidates = $candidates->filter(fn (array $candidate) => ! $candidate['stop']->isPickup()
            && self::isUnloadableBranch($plants->get($candidate['stop']->unload_branch_id), $scope));

        $gestorIds = self::treatmentGestorIds((int) $pickup->transport_schedule_id);
        $isOtherGestor = fn (array $candidate) => self::isPlantOfOtherGestor($plants->get($candidate['stop']->unload_branch_id), $gestorIds, $serviceRequest, (int) $route->organization_id, $treatingOrganizationIds);
        $unload = $candidates->first(fn (array $candidate) => ! $isOtherGestor($candidate)) ?? $candidates->first();

        return ['unload' => $unload, 'other_gestor' => $unload !== null && $isOtherGestor($unload)];
    }

    /** Spec 015 (T029, aclaración 16): código del 422 (antes solo advertencia). */
    public const PLANT_NOT_TREATMENT_BRANCH = 'PLANT_NOT_TREATMENT_BRANCH';

    public const PLANT_OF_OTHER_GESTOR_MESSAGE = 'Esta planta es de otro gestor: no puede recibir residuos cuyo tratamiento aprobado es de un gestor distinto. Descárguelos en una planta del gestor del tratamiento.';

    /**
     * Spec 015 (T029, aclaración 16, hallazgo N4): la planta es de OTRO
     * gestor -- su organización trata residuos y no es el gestor del
     * tratamiento aprobado (`branch_treatments.organization_id`) de NINGUNO
     * de los residuos de la recolección. Revisión de código spec 015
     * (hallazgo 1): basta con que sea el gestor de al menos uno; para los
     * residuos de los otros gestores queda la advertencia
     * PLANT_NOT_TREATMENT_BRANCH (antes, con `every()`, una recolección con
     * residuos de dos gestores no tenía planta válida). Excepciones:
     *   - la delegada con planta del Subgestor (la organización del recorrido);
     *   - una planta de una organización que no trata residuos (transportador
     *     autorizado, Subgestor): sigue siendo solo la advertencia
     *     PLANT_NOT_TREATMENT_BRANCH, igual que otra sede del mismo gestor.
     * La sede del gestor de referencia en la delegada (T025a) es del propio
     * gestor del tratamiento, así que pasa.
     *
     * Hallazgos 6 y 7: "trata residuos" es `UnloadTolerance::treatingRolesQuery()`;
     * quien evalúa varias plantas pasa `$treatingOrganizationIds` ya
     * calculado (`UnloadTolerance::treatingOrganizationIds()`, un `whereIn`).
     *
     * @param  list<int>  $gestorIds
     * @param  list<int>|null  $treatingOrganizationIds
     */
    public static function isPlantOfOtherGestor(?Branch $plant, array $gestorIds, ?WasteServiceRequest $serviceRequest, int $routeOrganizationId, ?array $treatingOrganizationIds = null): bool
    {
        if ($plant === null || $gestorIds === []) {
            return false;
        }

        $plantOrganizationId = (int) $plant->organization_id;

        if (in_array($plantOrganizationId, array_map('intval', $gestorIds), true)) {
            return false;
        }

        if ($serviceRequest?->effectiveFlowType() === WasteServiceRequest::FLOW_DELEGATED && $plantOrganizationId === $routeOrganizationId) {
            return false;
        }

        return $treatingOrganizationIds === null
            ? UnloadTolerance::treatingRolesQuery()->where('organization_id', $plantOrganizationId)->exists()
            : in_array($plantOrganizationId, $treatingOrganizationIds, true);
    }

    /**
     * Gestores (dueños de la sede del tratamiento aprobado) de los ítems
     * activos de la programación de una recolección.
     *
     * @return list<int>
     */
    public static function treatmentGestorIds(int $transportScheduleId): array
    {
        if ($transportScheduleId === 0) {
            return [];
        }

        return TransportScheduleItem::query()
            ->where('transport_schedule_items.transport_schedule_id', $transportScheduleId)
            ->where('transport_schedule_items.is_active', true)
            ->join('waste_service_request_items as wsri', 'wsri.id', '=', 'transport_schedule_items.waste_service_request_item_id')
            ->join('waste_treatment_approvals as wta', 'wta.id', '=', 'wsri.waste_treatment_approval_id')
            ->join('branch_treatments as bt', 'bt.id', '=', 'wta.branch_treatment_id')
            ->distinct()
            ->pluck('bt.organization_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Spec 015 (aclaración 16): gestores (dueños de la sede del tratamiento
     * aprobado) de los ítems ACEPTADOS de una solicitud. Lo usa
     * `GET /collection-routes/unload-branches`, que recibe solicitudes y no
     * programaciones.
     *
     * @return list<int>
     */
    public static function requestTreatmentGestorIds(WasteServiceRequest $serviceRequest): array
    {
        return WasteServiceRequestItem::query()
            ->where('waste_service_request_items.service_request_id', $serviceRequest->id)
            ->whereHas('itemStatus', fn ($query) => $query->where('code', 'ACCEPTED'))
            ->join('waste_treatment_approvals as wta', 'wta.id', '=', 'waste_service_request_items.waste_treatment_approval_id')
            ->join('branch_treatments as bt', 'bt.id', '=', 'wta.branch_treatment_id')
            ->distinct()
            ->pluck('bt.organization_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** Decisión 2026-11-10: el actor pertenece a la organización dueña del recorrido. */
    public static function isOwnerOrganization(TransportRoute $route, User $actor): bool
    {
        return $actor->tenant_organization_id !== null && (int) $actor->tenant_organization_id === (int) $route->organization_id;
    }

    /**
     * R9: totales precalculados para el tablero (una consulta por día).
     */
    public static function refreshTotals(TransportRoute $route, ?User $actor, bool $bumpVersion): void
    {
        $route->loadMissing('vehicle');

        // Revisión 2026-11-10: la base sale de la relación (sin otra consulta
        // si ya está cargada) y cuenta con `hasConfirmedLocation()`. Si el
        // `start_branch_id` cambió desde que se cargó, se vuelve a leer.
        if (! $route->relationLoaded('startBranch') || $route->startBranch?->id !== $route->start_branch_id) {
            $route->load('startBranch');
        }

        $stops = TransportRouteStop::query()
            ->where('transport_route_id', $route->id)
            ->orderBy('stop_sequence')
            ->with('transportSchedule.items')
            ->get();

        $totals = CollectionRouteLoadCalculator::calculate(
            $route,
            $stops,
            $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityKg($route->vehicle),
            $route->vehicle === null ? null : LoadMeasurementService::vehicleCapacityM3($route->vehicle),
            $route->startBranch?->hasConfirmedLocation() ?? false,
        );

        $route->forceFill([
            'pickup_count' => $stops->where('stop_type', TransportRouteStop::TYPE_PICKUP)->count(),
            'unload_count' => $stops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->count(),
            'planned_max_load_kg' => $totals['max_kg'],
            'planned_max_load_m3' => $totals['max_m3'],
            'has_missing_weight' => $totals['has_missing_weight'],
            'has_missing_volume' => $totals['has_missing_volume'],
            'total_km' => $totals['total_km'],
            'km_is_partial' => $totals['km_is_partial'],
            // Spec 012b: suma de las duraciones calculadas (informativa).
            'total_duration_seconds' => self::totalDuration($route, $stops),
            'version' => $bumpVersion ? $route->version + 1 : $route->version,
            // Spec 012b (R4): el job de km escribe sin actor y sin subir la versión.
            'updated_by' => $actor?->id ?? $route->updated_by,
        ])->save();
    }

    /** Spec 012b: suma de `leg_duration_seconds` y del regreso; null si no hay ninguna. */
    private static function totalDuration(TransportRoute $route, Collection $stops): ?int
    {
        $durations = $stops->pluck('leg_duration_seconds')->push($route->return_leg_duration_seconds)->filter(fn ($value) => $value !== null);

        return $durations->isEmpty() ? null : (int) $durations->sum();
    }

    /**
     * Advertencias que no bloquean (decisión 5, FR-005, S6): capacidad,
     * faltantes, cruces de recursos y planta distinta de la del tratamiento.
     *
     * @return list<array<string, mixed>>
     */
    public static function warnings(TransportRoute $route, Collection $stops, array $totals): array
    {
        $warnings = $totals['warnings'];

        $overlapping = TransportRoute::query()
            ->trips()
            ->whereKeyNot($route->id)
            ->where('organization_id', $route->organization_id)
            ->whereDate('route_date', $route->route_date)
            ->whereHas('transportStatus', fn ($query) => $query->where('code', '!=', 'CANC'))
            ->where(fn ($query) => $query
                ->where('vehicle_id', $route->vehicle_id)
                ->orWhereIn('transport_personnel_id', array_filter([$route->transport_personnel_id, $route->assistant_personnel_id]))
                ->orWhereIn('assistant_personnel_id', array_filter([$route->transport_personnel_id, $route->assistant_personnel_id])))
            ->get(['id', 'vehicle_id', 'transport_personnel_id', 'assistant_personnel_id', 'departure_at', 'planned_end_at']);

        foreach ($overlapping as $other) {
            if (! self::intervalsOverlap($route, $other)) {
                continue;
            }

            $shared = match (true) {
                (int) $other->vehicle_id === (int) $route->vehicle_id => ['vehicle_id', 'El vehículo tiene otro recorrido que se cruza en hora.'],
                in_array((int) $route->transport_personnel_id, [(int) $other->transport_personnel_id, (int) $other->assistant_personnel_id], true) => ['transport_personnel_id', 'El conductor tiene otro recorrido que se cruza en hora.'],
                default => ['assistant_personnel_id', 'El auxiliar tiene otro recorrido que se cruza en hora.'],
            };

            $warnings[] = ['code' => 'RESOURCE_OVERLAP', 'field' => $shared[0], 'other_route_id' => $other->id, 'message' => $shared[1]];
        }

        $unloadBranchByStop = $stops->where('stop_type', TransportRouteStop::TYPE_UNLOAD)->pluck('unload_branch_id', 'id');

        foreach ($stops as $stop) {
            if (! $stop->isPickup() || $stop->unload_stop_id === null) {
                continue;
            }

            $plantId = (int) $unloadBranchByStop->get($stop->unload_stop_id);

            // Hallazgo de navegador 2026-11-09: en la DELEGADA la planta
            // esperada es la del Subgestor (el Gestor nunca recibe, ver
            // `unloadScope()`), no la del tratamiento del Gestor: descargar en
            // una sede propia de la organización que programa no se advierte.
            if ($stop->transportSchedule?->wasteServiceRequest?->effectiveFlowType() === WasteServiceRequest::FLOW_DELEGATED
                && $stops->firstWhere('id', $stop->unload_stop_id)?->unloadBranch?->organization_id === $route->organization_id) {
                continue;
            }

            $treatmentBranches = $stop->transportSchedule?->items
                // Spec 014 (FR-035): el residuo adicional retirado ya no baja.
                ->reject(fn (TransportScheduleItem $item) => ! $item->is_active && $item->wasteServiceRequestItem?->withdrawn_at !== null)
                ->map(fn (TransportScheduleItem $item) => $item->wasteServiceRequestItem?->wasteTreatmentApproval?->branchTreatment?->branch_id)
                ->filter()
                ->unique();

            if ($treatmentBranches !== null && $treatmentBranches->isNotEmpty() && ! $treatmentBranches->every(fn ($branchId) => (int) $branchId === $plantId)) {
                $warnings[] = ['code' => 'PLANT_NOT_TREATMENT_BRANCH', 'stop_id' => $stop->id, 'message' => 'La planta de descargue no es la sede del tratamiento aprobado de algún residuo.'];
            }
        }

        // Hallazgo de navegador 2026-11-09: toda advertencia lleva `stop_id` y
        // `stop_index` (posición en `stops`, desde 0, igual que los errores
        // `stops.N`); las del recorrido completo (cruces), ambos null.
        $indexByStopId = $stops->values()->mapWithKeys(fn (TransportRouteStop $stop, int $index) => [$stop->id => $index]);

        return array_map(function (array $warning) use ($indexByStopId) {
            $stopId = $warning['stop_id'] ?? null;

            return [...$warning, 'stop_id' => $stopId, 'stop_index' => $stopId === null ? null : $indexByStopId->get($stopId)];
        }, $warnings);
    }

    /** FR-005: sin fin estimado se compara solo la hora de salida (R7). */
    private static function intervalsOverlap(TransportRoute $route, TransportRoute $other): bool
    {
        if ($route->departure_at === null || $other->departure_at === null) {
            return false;
        }

        if ($route->planned_end_at === null || $other->planned_end_at === null) {
            if ($route->planned_end_at === null && $other->planned_end_at === null) {
                return $route->departure_at->equalTo($other->departure_at);
            }

            [$withEnd, $withoutEnd] = $route->planned_end_at !== null ? [$route, $other] : [$other, $route];

            return $withoutEnd->departure_at->betweenIncluded($withEnd->departure_at, $withEnd->planned_end_at);
        }

        return $route->departure_at->lessThan($other->planned_end_at) && $other->departure_at->lessThan($route->planned_end_at);
    }

    public static function statusId(string $code): int
    {
        $id = TransportStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo transport_statuses sin el valor '{$code}' sembrado.");
        }

        return $id;
    }

    /** `route_date` = día de la salida en America/Bogota (data-model). */
    public static function bogotaDate(mixed $value): string
    {
        return Carbon::parse($value)->setTimezone('America/Bogota')->toDateString();
    }

    private static function sameValue(mixed $current, mixed $new): bool
    {
        if ($current instanceof \DateTimeInterface || $new instanceof \DateTimeInterface) {
            return $current !== null && $new !== null && Carbon::parse($current)->equalTo(Carbon::parse($new));
        }

        if (is_numeric($current) && is_numeric($new)) {
            return abs((float) $current - (float) $new) < 0.0005;
        }

        return $current == $new;
    }

    private function generateRouteCode(int $organizationId): string
    {
        do {
            $code = sprintf('RUTA-%d-%s', $organizationId, Str::upper(Str::random(8)));
        } while (TransportRoute::withTrashed()->where('route_code', $code)->exists());

        return $code;
    }

    private function generateScheduleNumber(int $organizationId): string
    {
        do {
            $code = sprintf('PRG-%d-%s', $organizationId, Str::upper(Str::random(8)));
        } while (TransportSchedule::withTrashed()->where('schedule_number', $code)->exists());

        return $code;
    }

    /** La organización actora puede transportar residuos (RN-090/D-PRG-04). */
    public static function canTransport(int $organizationId): bool
    {
        return Organization::query()->find($organizationId)?->hasCapability('can_transport_waste') ?? false;
    }
}
