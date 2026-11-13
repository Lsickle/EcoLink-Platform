<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Concerns\AssertsTransportPersonnelIsAssignable;
use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Http\Controllers\Controller;
use App\Http\Resources\UnloadRequestGeneratorView;
use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\SubgestorGestorRelationship;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestItem;
use App\Models\UnloadRequestStatus;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Policies\PlantReceptionSchedulePolicy;
use App\Policies\UnloadRequestPolicy;
use App\Services\CommercialCounterpartyService;
use App\Services\PlantReceptionSchedulePresenter;
use App\Services\UnloadRequestWorkflowService;
use App\Services\WasteEligibilityService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Fase 4 "Cita de Recepción en Planta (bilateral)" -- `unload_requests`.
 * Gobernada por el motor de Workflow genérico (`entity_type=TRANSPORT`, ver
 * docblock de `UnloadRequestWorkflowSeeder`). Grafo cubierto:
 *   Draft ->(submit)-> Submitted ->(approve)-> Approved
 *                                ->(reject)-> Rejected
 *
 * La INMENSA mayoría de las filas nacen AUTOMÁTICAMENTE al confirmar una
 * `transport_schedules` (D-PRG-13, `UnloadRequestAutomationService`,
 * disparada desde `TransportScheduleController::confirm()`) -- YA en estado
 * `Submitted` (ver docblock de esa clase para el razonamiento). `store()`
 * es la creación MANUAL, que desde la spec 009 (R5) es SOLO autotransporte:
 * el Generador escoge destinatario, sedes y residuos elegibles -- nace en
 * `Draft`, requiere `submit()` explícito.
 *
 * Acceso DUAL NO simétrico (ver `UnloadRequestPolicy`): el lado
 * TRANSPORTADOR (carrier) crea/envía; el lado RECEPTOR decide
 * (Aprobar/Rechazar).
 */
class UnloadRequestController extends Controller
{
    use AssertsTransportPersonnelIsAssignable, LogsSecurityEvents;

    public function index(Request $request)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->viewAny($actor), 403, 'No tiene permiso para consultar solicitudes de descargue.');

        // Spec 009 (T044e): parámetros acotados.
        $filters = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', 'string', 'max:30'],
            'receiving_branch_id' => ['sometimes', 'nullable', 'integer'],
            // Spec 010 (FR-008, decisión 5): panel de pendientes del
            // calendario -- solo autotransporte, sin cita vigente.
            'service_modality' => ['sometimes', 'nullable', Rule::in([UnloadRequest::MODALITY_COLLECTION, UnloadRequest::MODALITY_SELF_TRANSPORT])],
            'without_reception_schedule' => ['sometimes', 'boolean'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        $search = $filters['search'] ?? null;
        $statusCode = $filters['status'] ?? null;
        $receivingBranchId = $filters['receiving_branch_id'] ?? null;
        $serviceModality = $filters['service_modality'] ?? null;
        $withoutReceptionSchedule = (bool) ($filters['without_reception_schedule'] ?? false);

        $unloadRequests = UnloadRequest::query()
            ->when(! $actor->isPlatformStaff(), function ($query) use ($actor) {
                // Hallazgo ALTO (especialista-seguridad, 2026-07-20): sin este guard,
                // un actor con `tenant_organization_id=NULL` (estado legítimo, ver
                // `ServiceRequestPolicy::view()` -- "usuarios sin tenant asignado
                // forman su propio grupo") produce `where('carrier_organization_id',
                // null)`, que Eloquent traduce a `IS NULL`. Como
                // `carrier_organization_id` es NULLABLE (caso autotransporte/
                // anticipada sin transportador asignado, D-PRG-02), ese actor vería
                // TODAS las filas de CUALQUIER organización con ese campo en NULL --
                // fuga cross-tenant real. Se fuerza lista vacía en vez de comparar
                // contra NULL.
                if ($actor->tenant_organization_id === null) {
                    $query->whereRaw('1 = 0');

                    return;
                }

                $query->where(function ($query) use ($actor) {
                    $query->where('carrier_organization_id', $actor->tenant_organization_id)
                        // Spec 009 (R14, FR-024): también el destinatario
                        // escogido por el Generador y la receptora, pero solo
                        // desde que se envía (T044c): el Borrador es del
                        // transportador. El guard de arriba evita comparar
                        // contra NULL (columna NULLABLE).
                        ->orWhere(fn ($query) => $query
                            ->whereHas('unloadRequestStatus', fn ($query) => $query->where('code', '!=', 'DRAFT'))
                            ->where(fn ($query) => $query
                                ->where('target_organization_id', $actor->tenant_organization_id)
                                ->orWhereHas('receivingBranch', fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))
                                // Spec 010 (decisión 16, T033f): el Generador dueño
                                // de la sede de origen (recolección), en solo lectura.
                                // Revisión de seguridad 2026-11-09 (ALTO 1): nunca en
                                // una UR de recorrido (ahí va por sus líneas).
                                ->orWhere(fn ($query) => $query
                                    ->whereNull('transport_route_id')
                                    ->whereHas('originBranch', fn ($query) => $query->where('organization_id', $actor->tenant_organization_id)))
                                // Spec 012 (D4, R16): cada Generador con una línea
                                // activa suya en una UR agrupada de un recorrido.
                                ->orWhere(fn ($query) => $query
                                    ->whereNotNull('transport_route_id')
                                    ->whereHas('items', fn ($query) => $query
                                        ->where('is_active', true)
                                        ->where('generator_organization_id', $actor->tenant_organization_id)))));
                });
            })
            // Revisión de seguridad 2026-11-09 (BAJO 5, D9): para el Generador
            // que mira una UR de recorrido que no es del flujo directo el
            // filtro se ignora; si no, serviría para adivinar la planta.
            ->when($receivingBranchId, fn ($query) => $query->where(fn ($query) => $query
                ->where('receiving_branch_id', $receivingBranchId)
                ->when(! $actor->isPlatformStaff() && $actor->tenant_organization_id !== null, fn ($query) => $query
                    ->orWhere(fn ($query) => self::scopeMaskedGeneratorView($query, (int) $actor->tenant_organization_id)))))
            ->when($search, fn ($query) => $query->where('request_number', 'ILIKE', "%{$search}%"))
            ->when($statusCode, function ($query) use ($statusCode) {
                $query->whereHas('unloadRequestStatus', fn ($query) => $query->where('code', $statusCode));
            })
            ->when($serviceModality, fn ($query) => $query->where('service_modality', $serviceModality))
            // Spec 010 (FR-008): "sin cita vigente" -- una cita cancelada o un
            // Borrador quitado ya no es vigente (`is_active=false` o borrado
            // lógico), así que la solicitud vuelve al panel (decisión 13).
            //
            // T033e (revisión de seguridad B1): fuera de la planta solo cuenta
            // una cita Programada; si contara el Borrador, el lado que pide
            // podría deducir que existe (FR-003). La planta y el personal de
            // EcoLink ven el filtro completo.
            ->when($withoutReceptionSchedule, fn ($query) => $query->whereDoesntHave('activeReceptionSchedule', function ($query) use ($actor) {
                if ($actor->isPlatformStaff()) {
                    return;
                }

                $query->where(fn ($query) => $query
                    ->where('status', PlantReceptionSchedule::STATUS_SCHEDULED)
                    ->when($actor->tenant_organization_id !== null, fn ($query) => $query
                        ->orWhereHas('receivingBranch', fn ($query) => $query->where('organization_id', $actor->tenant_organization_id))));
            }))
            // Spec 010 (contracts/api.md): cantidad total de la tarjeta y su
            // unidad, que solo se informa si todos los ítems la comparten.
            ->withSum('items as total_quantity', 'requested_quantity')
            ->addSelect(['unit_of_measure' => UnloadRequestItem::query()
                ->selectRaw('CASE WHEN COUNT(DISTINCT unit_of_measure) = 1 THEN MAX(unit_of_measure) END')
                ->whereColumn('unload_request_items.unload_request_id', 'unload_requests.id')
                ->whereNull('unload_request_items.deleted_at')])
            ->with([
                'unloadRequestStatus', 'receivingBranch:id,name,organization_id', 'carrierOrganization:id,legal_name',
                'transportSchedule:id,schedule_number',
                // Spec 009 (contracts/api.md): destinatario y sede de origen.
                // El primer paso se muestra con la organización destinataria y
                // `intermediary_decided_at`, sin el usuario (T044e).
                'targetOrganization:id,legal_name', 'originBranch:id,name,organization_id',
                // Spec 010 (FR-008): tarjeta del panel de pendientes. Del
                // vehículo solo la placa (spec 009, decisión 15).
                'originBranch.organization:id,legal_name', 'vehicle:id,plate_number',
            ])
            ->orderByDesc('created_at')
            ->paginate($filters['per_page'] ?? 15);

        // Spec 009: el frontend decide qué botones mostrar con el decisor del
        // paso actual (estado y sede receptora ya vienen cargados).
        $unloadRequests->getCollection()->each->append('pending_decider_organization_id');

        // Spec 010 (contracts/api.md): organización de origen (el Generador).
        $unloadRequests->getCollection()->each(function (UnloadRequest $unloadRequest) {
            $organization = $unloadRequest->originBranch?->organization;
            $unloadRequest->setAttribute('origin_organization', $organization === null ? null : ['id' => $organization->id, 'legal_name' => $organization->legal_name]);
        });

        // T044e / code-review: el usuario del primer paso solo para EcoLink.
        if (! $actor->isPlatformStaff()) {
            $unloadRequests->getCollection()->each->makeHidden(UnloadRequest::HIDDEN_FROM_TENANTS);
        }

        // Spec 012 (D4, R16): el Generador incluido en una UR agrupada recibe
        // su vista propia, armada desde cero (solo sus líneas y su sede).
        $unloadRequests->setCollection($unloadRequests->getCollection()->map(function (UnloadRequest $unloadRequest) use ($actor) {
            $generatorId = $unloadRequest->generatorViewerOrganizationId($actor);

            return $generatorId === null ? $unloadRequest : UnloadRequestGeneratorView::present($unloadRequest, $generatorId);
        }));

        return response()->json($unloadRequests);
    }

    /**
     * Revisión de seguridad 2026-11-09 (BAJO 5, D9): UR de recorrido que el
     * tenant ve SOLO como Generador incluido (no transportador, destinatario
     * ni receptora) y con alguna línea suya que no es del flujo directo -- el
     * mismo criterio de `generatorViewerOrganizationId()` +
     * `isChainForGenerator()`.
     */
    private static function scopeMaskedGeneratorView(Builder $query, int $tenantId): void
    {
        $query->whereNotNull('transport_route_id')
            ->where(fn (Builder $query) => $query->whereNull('carrier_organization_id')->orWhere('carrier_organization_id', '!=', $tenantId))
            ->where(fn (Builder $query) => $query->whereNull('target_organization_id')->orWhere('target_organization_id', '!=', $tenantId))
            ->whereDoesntHave('receivingBranch', fn (Builder $query) => $query->where('organization_id', $tenantId))
            ->where(fn (Builder $query) => $query
                ->whereHas('items', fn (Builder $query) => $query->withTrashed()->where('generator_organization_id', $tenantId)->notFromDirectFlow())
                ->orWhereDoesntHave('items', fn (Builder $query) => $query->withTrashed()->where('generator_organization_id', $tenantId)));
    }

    public function show(Request $request, UnloadRequest $unloadRequest)
    {
        abort_unless((new UnloadRequestPolicy)->view($request->user(), $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        // Spec 012 (D4, D9, R16): el Generador incluido en una UR agrupada
        // solo ve lo suyo (presenter propio, nunca la respuesta completa).
        if (($generatorId = $unloadRequest->generatorViewerOrganizationId($request->user())) !== null) {
            return response()->json(['unload_request' => UnloadRequestGeneratorView::present($unloadRequest, $generatorId)]);
        }

        $unloadRequest->load([
            'unloadRequestStatus',
            'receivingBranch:id,name,organization_id',
            'manifestLoad:id,manifest_number',
            'transportSchedule:id,schedule_number,organization_id',
            'originBranch:id,name,organization_id',
            'carrierOrganization:id,legal_name',
            // Spec 009 (decisión 15, T044b, Ley 1581): del vehículo solo
            // placa, tipo y estado; del conductor y del auxiliar solo nombre,
            // documento y licencia. Nunca fecha de nacimiento, género, correo,
            // teléfono ni dirección.
            'vehicle:'.self::VEHICLE_COLUMNS,
            'vehicle.vehicleType:id,name',
            'transportPersonnel:'.self::PERSONNEL_COLUMNS,
            'transportPersonnel.person:'.self::PERSON_COLUMNS,
            // Spec 009 (decisión 13, FR-014a).
            'assistantPersonnel:'.self::PERSONNEL_COLUMNS,
            'assistantPersonnel.person:'.self::PERSON_COLUMNS,
            'items.waste:id,name,code',
            // Spec 012 (D4): sede y Generador de cada línea. Aquí solo llegan
            // el transportador, la receptora, el destinatario y EcoLink: el
            // Generador incluido salió arriba con `UnloadRequestGeneratorView`.
            'items.originBranch:id,name',
            'items.generatorOrganization:id,legal_name',
            // Spec 009 (contracts/api.md; T044e: sin el usuario del primer paso).
            'targetOrganization:id,legal_name',
        ]);

        $unloadRequest->append('pending_decider_organization_id');

        // Spec 014 (US5, FR-032, contracts §3): la línea del residuo agregado en el punto.
        $addedOnSite = UnloadRequestItem::addedOnSiteLineIds($unloadRequest->items);
        $unloadRequest->items->each(fn (UnloadRequestItem $item) => $item->setAttribute('added_on_site', in_array($item->id, $addedOnSite, true)));

        // Spec 012 (contracts/api.md): de qué recorrido sale, solo para el
        // transportador, la receptora y EcoLink.
        $tenantId = $request->user()->tenant_organization_id;
        $route = $unloadRequest->transport_route_id === null ? null : $unloadRequest->transportRoute()->first(['id', 'route_code', 'departure_at']);
        $unloadRequest->setAttribute('transport_route', $route !== null && ($request->user()->isPlatformStaff()
            || in_array($tenantId, array_filter([$unloadRequest->carrier_organization_id, $unloadRequest->receivingOrganizationId()]), true))
            ? ['id' => $route->id, 'route_code' => $route->route_code, 'departure_at' => $route->departure_at?->toJSON()]
            : null);

        // Spec 010 (R7, FR-003): la cita vigente va con el presentador común
        // -- sin ids de usuario ni campos del flujo bilateral para los tenants
        // (cierra la fuga de la línea base) -- y el lado que pide no ve un
        // Borrador: llega `null`, como si no hubiera cita.
        $actor = $request->user();
        $schedule = $unloadRequest->activeReceptionSchedule()->with(PlantReceptionSchedulePresenter::RELATIONS)->first();
        $unloadRequest->setAttribute('active_reception_schedule', $schedule !== null && (new PlantReceptionSchedulePolicy)->view($actor, $schedule)
            ? PlantReceptionSchedulePresenter::present($schedule, $actor)
            : null);

        // T044e / code-review: el usuario del primer paso solo para EcoLink.
        if (! $request->user()->isPlatformStaff()) {
            $unloadRequest->makeHidden(UnloadRequest::HIDDEN_FROM_TENANTS);
        }

        return response()->json(['unload_request' => $unloadRequest]);
    }

    /**
     * Spec 009 (FR-003, R9): destinatarios posibles de una solicitud nueva --
     * los Gestores y Subgestores con vínculo ACTIVO con el Generador
     * (`CommercialCounterpartyService::counterpartiesFor()`), cada uno marcado
     * si su cartera bloquea nuevas solicitudes (FR-016a), para que la pantalla
     * lo explique. No filtra por residuos listos: el formulario avisa si no hay
     * residuos elegibles.
     *
     * Se gatea con `unload_requests.create` (no con `service_requests.read`,
     * como el endpoint equivalente de la solicitud de cargue).
     */
    public function counterparties(Request $request)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->create($actor), 403, 'No tiene permiso para crear solicitudes de descargue.');

        $generator = $this->actorGenerator($request, 'organization_id');

        if ($generator === null) {
            return response()->json(['counterparties' => []]);
        }

        $entries = (new CommercialCounterpartyService)->counterpartiesFor($generator);

        // /code-review: una sola consulta de cartera para todas las contrapartes.
        $blockedIds = (new WasteEligibilityService)->carteraBlockedCounterpartyIds(
            $generator->id, $entries->map(fn (array $entry) => (int) $entry['organization']->id)->all(),
        );

        $counterparties = $entries
            ->map(fn (array $entry) => [
                'id' => $entry['organization']->id,
                'legal_name' => $entry['organization']->legal_name,
                'tax_id' => $entry['organization']->tax_id,
                'role' => $entry['role'],
                'cartera_blocked' => in_array((int) $entry['organization']->id, $blockedIds, true),
            ])
            ->sortBy('legal_name')
            ->values();

        return response()->json(['counterparties' => $counterparties]);
    }

    /**
     * Spec 009 (FR-004 a FR-007, R8): sedes receptoras ofrecidas para el
     * destinatario, agrupadas por organización. Solo sedes activas, con
     * nombre, dirección, municipio y departamento.
     *
     * Primero el grupo del propio destinatario (`is_target: true`). Si es un
     * Subgestor (US3, FR-006), un grupo más por cada Gestor con
     * `subgestor_gestor_relationships` activo (`is_target: false`). Es el
     * ÚNICO endpoint que expone esos Gestores al Generador (FR-007,
     * excepción a la spec 006 US8).
     */
    public function receivingBranches(Request $request)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->create($actor), 403, 'No tiene permiso para crear solicitudes de descargue.');

        $data = $request->validate([
            'target_organization_id' => ['required', 'integer'],
            'organization_id' => ['sometimes', 'integer'],
        ]);

        $groups = $this->receivingBranchGroups($this->actorGenerator($request, 'organization_id'), (int) $data['target_organization_id']);

        if ($groups === null) {
            throw ValidationException::withMessages(['target_organization_id' => [self::NOT_LINKED_MESSAGE]]);
        }

        return response()->json(['groups' => $groups->values()]);
    }

    /**
     * Spec 009 (FR-009, FR-010): residuos que el Generador puede llevar al
     * destinatario desde la sede de origen. Misma regla de elegibilidad que la
     * solicitud de cargue (`WasteEligibilityService`, R6). La forma es la de
     * `service-requests/eligible-wastes` sin el id de la evaluación, porque el
     * ítem de descargue no lo guarda.
     *
     * `receiving_branch_id` es opcional; si es de una organización distinta
     * del destinatario (dos pasos, US3) se aplica además el filtro FR-010.
     */
    public function eligibleWastes(Request $request)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->create($actor), 403, 'No tiene permiso para crear solicitudes de descargue.');

        $data = $request->validate([
            'target_organization_id' => ['required', 'integer'],
            'origin_branch_id' => ['required', 'integer'],
            'receiving_branch_id' => ['sometimes', 'nullable', 'integer'],
            'organization_id' => ['sometimes', 'integer'],
        ]);

        $generator = $this->actorGenerator($request, 'organization_id');
        $targetId = (int) $data['target_organization_id'];
        $groups = $this->receivingBranchGroups($generator, $targetId);

        if ($groups === null) {
            throw ValidationException::withMessages(['target_organization_id' => [self::NOT_LINKED_MESSAGE]]);
        }

        if (! $this->isActiveBranchOf((int) $data['origin_branch_id'], $generator->id)) {
            throw ValidationException::withMessages(['origin_branch_id' => [self::ORIGIN_BRANCH_MESSAGE]]);
        }

        $evaluatorGestorId = null;

        if (! empty($data['receiving_branch_id'])) {
            $receivingOrganizationId = $this->receivingBranchOrganizationId($groups, (int) $data['receiving_branch_id']);

            if ($receivingOrganizationId === null) {
                throw ValidationException::withMessages(['receiving_branch_id' => [self::RECEIVING_BRANCH_MESSAGE]]);
            }

            $evaluatorGestorId = $receivingOrganizationId !== $targetId ? $receivingOrganizationId : null;
        }

        $approvals = (new WasteEligibilityService)->eligibleApprovals(
            $generator->id, $targetId, (int) $data['origin_branch_id'], $evaluatorGestorId,
        );

        $wastes = $approvals
            ->groupBy('waste_id')
            ->map(function ($group) {
                $waste = $group->first()->waste;

                return [
                    'waste' => [
                        'id' => $waste->id,
                        'name' => $waste->name,
                        'code' => $waste->code,
                        'waste_category' => $waste->wasteCategory
                            ? ['id' => $waste->wasteCategory->id, 'name' => $waste->wasteCategory->name]
                            : null,
                    ],
                    'treatments' => $group
                        ->map(fn (WasteTreatmentApproval $approval) => $approval->branchTreatment?->treatment?->name)
                        ->filter()
                        ->unique()
                        ->values(),
                ];
            })
            ->sortBy(fn (array $entry) => $entry['waste']['name'])
            ->values();

        return response()->json(['wastes' => $wastes]);
    }

    /**
     * Spec 009 (FR-015, R5): la creación MANUAL es solo AUTOTRANSPORTE. El
     * Generador escoge destinatario, sede receptora, sede de origen y residuos
     * elegibles; el servidor fija `service_modality = SELF_TRANSPORT` y el
     * transportador = la organización del actor, aunque el cliente mande otra
     * cosa. `manifest_load_id`/`transport_schedule_id` nunca se aceptan del
     * payload. Nace en `Draft`. Las solicitudes de recolección siguen naciendo
     * solas desde la programación (D-PRG-13, FR-026).
     *
     * El personal de EcoLink indica `carrier_organization_id` (el Generador).
     */
    public function store(Request $request)
    {
        $actor = $request->user();

        // Anti-role-smuggling (mismo criterio que TransportScheduleController::store()):
        // un tenant admin SIEMPRE crea desde SU propia organización.
        $carrierOrganizationId = $actor->isPlatformStaff()
            ? $request->integer('carrier_organization_id')
            : $actor->tenant_organization_id;

        abort_unless((new UnloadRequestPolicy)->create($actor), 403, 'No tiene permiso para crear solicitudes de descargue.');

        $rules = $this->draftValidationRules();

        if ($actor->isPlatformStaff()) {
            $rules['carrier_organization_id'] = ['required', 'integer', 'exists:organizations,id'];
        }

        $data = $request->validate($rules);
        $generator = Organization::query()->find($carrierOrganizationId);

        // Spec 009 (T044e): igual que la solicitud de cargue
        // (`assertOrganizationCanGenerateWaste`), solo un Generador crea.
        if ($generator === null || ! $generator->hasCapability('can_generate_waste')) {
            throw ValidationException::withMessages([
                'carrier_organization_id' => ['Solo organizaciones Generador pueden crear solicitudes de descargue.'],
            ]);
        }

        $this->throwIfErrors($this->draftErrors($generator, $data, $data['items'], forSubmit: false));

        $draftStatusId = $this->defaultStatusId('DRAFT');

        $unloadRequest = DB::transaction(function () use ($data, $generator, $actor, $draftStatusId) {
            $unloadRequest = new UnloadRequest;
            $unloadRequest->fill([
                ...$this->headerAttributes($data),
                'request_number' => $this->generateRequestNumber($generator->id),
                'is_active' => true,
            ]);
            // T044e: los campos que fija el servidor ya no están en $fillable.
            $unloadRequest->forceFill([
                'tenant_organization_id' => $generator->id,
                'carrier_organization_id' => $generator->id,
                'service_modality' => UnloadRequest::MODALITY_SELF_TRANSPORT,
                'manifest_load_id' => null,
                'transport_schedule_id' => null,
                'unload_request_status_id' => $draftStatusId,
                'created_by' => $actor->id,
                'updated_by' => $actor->id,
            ]);
            $unloadRequest->save();

            $this->createItems($unloadRequest, $data['items']);

            return $unloadRequest;
        });

        $this->logSecurityEvent(
            $request, 'UNLOAD_REQUEST_CREATED', 'SUCCESS',
            "Solicitud de descargue '{$unloadRequest->request_number}' creada.", $actor,
            [
                'unload_request_id' => $unloadRequest->id,
                'carrier_organization_id' => $generator->id,
                'target_organization_id' => $unloadRequest->target_organization_id,
            ],
        );

        return response()->json(['unload_request' => $this->freshForResponse($unloadRequest)], 201);
    }

    /**
     * Spec 009 (FR-018, R11): edita el Borrador -- reemplaza cabecera e ítems
     * con las MISMAS reglas que `store()` (FR-016). Solo el transportador
     * (Policy `manage`) y solo en `Draft`.
     */
    public function update(Request $request, UnloadRequest $unloadRequest)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->manage($actor, $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        $this->assertDraft($unloadRequest, 'Solo se puede editar una solicitud en estado Borrador.');

        $data = $request->validate($this->draftValidationRules(forUpdate: true));
        $generator = Organization::query()->find($unloadRequest->carrier_organization_id);

        // FR-013 (/code-review): en la edición la fecha solo debe ser futura
        // si cambió; un Borrador con una fecha ya pasada se puede seguir
        // guardando sin tocarla (`submit()` la exige al día).
        $this->assertArrivalNotMovedToPast($data['estimated_arrival_at'] ?? null, $unloadRequest);

        $this->throwIfErrors($this->draftErrors($generator, $data, $data['items'], forSubmit: false));

        // T044d (hallazgo D): fila bloqueada y estado releído dentro de la
        // transacción; si otra petición la envió mientras tanto, 422.
        // N2 (segunda pasada de seguridad): la auditoría lleva el antes y el
        // después, tomados de la fila bloqueada.
        [$before, $after] = DB::transaction(function () use ($unloadRequest, $data, $actor) {
            $locked = UnloadRequest::query()->whereKey($unloadRequest->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($locked, 'Solo se puede editar una solicitud en estado Borrador.');

            $before = $this->auditSnapshot($locked);

            $locked->fill($this->headerAttributes($data));
            $locked->forceFill(['updated_by' => $actor->id])->save();

            $locked->items()->delete();
            $this->createItems($locked, $data['items']);

            return [$before, $this->auditSnapshot($locked)];
        });

        $this->logSecurityEvent(
            $request, 'UNLOAD_REQUEST_UPDATED', 'SUCCESS',
            "Solicitud de descargue '{$unloadRequest->request_number}' modificada.", $actor,
            [
                'unload_request_id' => $unloadRequest->id,
                'target_organization_id' => $after['target_organization_id'],
                'before' => $before,
                'after' => $after,
            ],
        );

        return response()->json(['unload_request' => $this->freshForResponse($unloadRequest)]);
    }

    /**
     * Spec 009 (FR-018, R11): elimina (soft delete) el Borrador. Solo el
     * transportador y solo en `Draft`.
     */
    public function destroy(Request $request, UnloadRequest $unloadRequest)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->manage($actor, $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        $this->assertDraft($unloadRequest, 'Solo se puede eliminar una solicitud en estado Borrador.');

        // N1 (segunda pasada de seguridad): mismo patrón que `update()` y
        // `submit()` -- fila bloqueada y estado releído antes del soft delete,
        // para no borrar una solicitud que otra petición acaba de enviar.
        DB::transaction(function () use ($unloadRequest, $actor) {
            $locked = UnloadRequest::query()->whereKey($unloadRequest->id)->lockForUpdate()->firstOrFail();
            $this->assertDraft($locked, 'Solo se puede eliminar una solicitud en estado Borrador.');

            $locked->forceFill(['updated_by' => $actor->id])->save();
            $locked->delete();
        });

        $this->logSecurityEvent(
            $request, 'UNLOAD_REQUEST_DELETED', 'SUCCESS',
            "Solicitud de descargue '{$unloadRequest->request_number}' eliminada.", $actor,
            ['unload_request_id' => $unloadRequest->id],
        );

        return response()->noContent();
    }

    /**
     * DRAFT -> SUBMITTED (lado transportador).
     *
     * Spec 009 (FR-017): exige vehículo y conductor y vuelve a validar TODAS
     * las reglas del Borrador (vínculo con el destinatario, cartera, sedes,
     * elegibilidad de cada residuo, vehículo y conductor activos). Si algo
     * dejó de cumplirse, 422 con la clave del campo que falla.
     */
    public function submit(Request $request, UnloadRequest $unloadRequest)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->manage($actor, $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        $this->assertDraft($unloadRequest, 'Solo se puede enviar una solicitud en estado Borrador.');

        // T044d (hallazgo D): la revalidación corre sobre la fila bloqueada,
        // dentro de la misma transacción que el cambio de estado.
        $unloadRequest = UnloadRequestWorkflowService::transition(
            $unloadRequest, $actor, 'SUBMITTED',
            whileLocked: fn (UnloadRequest $locked) => $this->throwIfErrors($this->submitErrors($locked)),
        );

        $this->logSecurityEvent(
            $request, 'UNLOAD_REQUEST_SUBMITTED', 'SUCCESS',
            "Solicitud de descargue '{$unloadRequest->request_number}' enviada.", $actor,
            ['unload_request_id' => $unloadRequest->id],
        );

        return response()->json(['unload_request' => $unloadRequest->fresh(['unloadRequestStatus'])]);
    }

    /**
     * Aprueba el paso ACTUAL (RN-RCP-015: la aprobación final habilita
     * proponer la cita, ver `PlantReceptionScheduleController`):
     *   - un paso, en SUBMITTED: la receptora -> APPROVED;
     *   - dos pasos (spec 009 US3, FR-020), en SUBMITTED: el destinatario
     *     (Subgestor) -> INTERMEDIARY_APPROVED;
     *   - dos pasos, en INTERMEDIARY_APPROVED: la receptora (Gestor) -> APPROVED.
     * Quién decide cada paso lo resuelve `UnloadRequestPolicy::decide()`.
     *
     * Spec 009 (FR-023): en una solicitud manual (con destinatario) no se
     * aprueba ningún paso si el vínculo Generador <-> destinatario ya no está
     * activo, ni -- en dos pasos -- el vínculo Subgestor <-> Gestor receptor.
     * Rechazar siempre se permite. Las automáticas (destinatario NULL) no
     * cambian (FR-026).
     */
    public function approve(Request $request, UnloadRequest $unloadRequest)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->decide($actor, $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        $fromCode = $unloadRequest->unloadRequestStatus?->code;
        // /code-review: fuera del bloqueo solo el paso (estado); los vínculos
        // (FR-023) se verifican una vez, sobre la fila bloqueada.
        $toCode = $this->approvalStep($unloadRequest, checkLinks: false);
        $deciderOrganizationId = null;

        // T044d (hallazgo C): las mismas reglas se re-evalúan sobre la fila
        // bloqueada; si el paso cambió, 409.
        $unloadRequest = UnloadRequestWorkflowService::transition(
            $unloadRequest, $actor, $toCode,
            whileLocked: function (UnloadRequest $locked) use ($actor, $toCode, &$deciderOrganizationId) {
                abort_unless((new UnloadRequestPolicy)->decide($actor, $locked), 403, 'No tiene acceso a esta solicitud de descargue.');
                abort_if($this->approvalStep($locked) !== $toCode, 409, 'La solicitud de descargue cambió de paso mientras se procesaba esta acción. Recárguela e intente de nuevo.');
                $deciderOrganizationId = $locked->pendingDeciderOrganizationId();
            },
        );

        // T044e (hallazgo G): auditoría con el paso y la organización que decidió.
        $this->logSecurityEvent(
            $request, $toCode === 'APPROVED' ? 'UNLOAD_REQUEST_APPROVED' : 'UNLOAD_REQUEST_INTERMEDIARY_APPROVED', 'SUCCESS',
            $toCode === 'APPROVED'
                ? "Solicitud de descargue '{$unloadRequest->request_number}' aprobada."
                : "Solicitud de descargue '{$unloadRequest->request_number}' aprobada por el Subgestor; pendiente del Gestor.",
            $actor,
            [
                'unload_request_id' => $unloadRequest->id,
                'from' => $fromCode,
                'to' => $toCode,
                // N3: la organización POR LA QUE se decidió (decisor del paso,
                // leído de la fila bloqueada) y, aparte, el tenant del actor
                // (distintos cuando decide el personal de EcoLink).
                'decider_organization_id' => $deciderOrganizationId,
                'actor_tenant_organization_id' => $actor->tenant_organization_id,
            ],
        );

        return response()->json(['unload_request' => $unloadRequest->fresh(['unloadRequestStatus'])]);
    }

    /**
     * -> REJECTED, por quien decide el paso actual (`pendingDeciderOrganizationId()`):
     * la receptora en un paso; en dos pasos (spec 009, FR-022) el Subgestor
     * en SUBMITTED o el Gestor en INTERMEDIARY_APPROVED. Siempre se permite,
     * aunque el vínculo se haya revocado (FR-023).
     */
    public function reject(Request $request, UnloadRequest $unloadRequest)
    {
        $actor = $request->user();
        abort_unless((new UnloadRequestPolicy)->decide($actor, $unloadRequest), 403, 'No tiene acceso a esta solicitud de descargue.');

        $fromCode = $unloadRequest->unloadRequestStatus?->code;
        $this->assertRejectable($unloadRequest);
        $deciderOrganizationId = null;

        $data = $request->validate([
            'rejection_reason' => ['required', 'string', 'max:1000'],
        ]);

        // T044d (hallazgos C y D): fila bloqueada, Policy re-evaluada y el
        // motivo en la MISMA escritura que el estado.
        $unloadRequest = UnloadRequestWorkflowService::transition(
            $unloadRequest, $actor, 'REJECTED',
            whileLocked: function (UnloadRequest $locked) use ($actor, &$deciderOrganizationId) {
                abort_unless((new UnloadRequestPolicy)->decide($actor, $locked), 403, 'No tiene acceso a esta solicitud de descargue.');
                $this->assertRejectable($locked);
                $deciderOrganizationId = $locked->pendingDeciderOrganizationId();
            },
            attributes: ['rejection_reason' => $data['rejection_reason']],
        );

        // T044e (hallazgo G): auditoría con el paso, la organización y el motivo.
        $this->logSecurityEvent(
            $request, 'UNLOAD_REQUEST_REJECTED', 'SUCCESS',
            "Solicitud de descargue '{$unloadRequest->request_number}' rechazada.", $actor,
            [
                'unload_request_id' => $unloadRequest->id,
                'from' => $fromCode,
                'to' => 'REJECTED',
                // N3: ver `approve()`.
                'decider_organization_id' => $deciderOrganizationId,
                'actor_tenant_organization_id' => $actor->tenant_organization_id,
                'rejection_reason' => $data['rejection_reason'],
            ],
        );

        return response()->json(['unload_request' => $unloadRequest->fresh(['unloadRequestStatus'])]);
    }

    private const NOT_LINKED_MESSAGE = 'No tiene un vínculo activo con esa organización.';

    /** Spec 009 (decisión 15, T044b): columnas expuestas a otras organizaciones. */
    private const VEHICLE_COLUMNS = 'id,plate_number,vehicle_type_id,operational_status';

    private const PERSONNEL_COLUMNS = 'id,person_id,license_number,license_category,license_expiration_date,has_hazmat_permit';

    private const PERSON_COLUMNS = 'id,full_name,document_type,document_number';

    /** Spec 009 (T044e): prioridades del frontend (LOW/MEDIUM/HIGH/CRITICAL) y el default de la columna. */
    private const PRIORITIES = ['LOW', 'MEDIUM', 'HIGH', 'CRITICAL', 'NORMAL'];

    /** Tope de `unload_request_items.requested_quantity`, DECIMAL(18,3). */
    private const MAX_QUANTITY = '999999999999999.999';

    private const CARTERA_BLOCKED_MESSAGE = 'No es posible crear solicitudes de descargue para esta organización: el estado de cartera actual las bloquea.';

    private const RECEIVING_BRANCH_MESSAGE = 'La sede receptora debe ser una sede activa del destinatario.';

    private const ORIGIN_BRANCH_MESSAGE = 'La sede de origen debe ser una sede activa de su organización.';

    /**
     * Organización del Generador que actúa: la del actor, o la que indica el
     * personal de EcoLink en `$staffParameter`.
     */
    private function actorGenerator(Request $request, string $staffParameter): ?Organization
    {
        $actor = $request->user();
        $organizationId = $actor->isPlatformStaff() ? $request->integer($staffParameter) : $actor->tenant_organization_id;

        return $organizationId ? Organization::query()->find($organizationId) : null;
    }

    /**
     * Spec 009 (R8): grupos de sedes receptoras del destinatario, o `null` si
     * no tiene vínculo activo con el Generador (FR-003).
     *
     * @return Collection<int, array{organization: array{id: int, legal_name: string, role: string, is_target: bool}, branches: list<array<string, mixed>>}>|null
     */
    private function receivingBranchGroups(?Organization $generator, int $targetOrganizationId): ?Collection
    {
        if ($generator === null) {
            return null;
        }

        $target = (new CommercialCounterpartyService)->counterpartiesFor($generator)
            ->first(fn (array $entry) => (int) $entry['organization']->id === $targetOrganizationId);

        if ($target === null) {
            return null;
        }

        $groups = collect([
            $this->branchGroup($target['organization'], $target['role'], isTarget: true),
        ]);

        // US3 (FR-006, decisión 5): con un Subgestor, también las sedes de los
        // Gestores con los que trabaja en cadena (vínculo activo). Un Gestor
        // sin sedes activas no aporta grupo. Una organización que es Gestor y
        // Subgestor a la vez frente al Generador se reporta como GESTOR
        // (`counterpartiesFor()`) y no suma cadena (Edge Cases).
        if ($target['role'] === 'SUBGESTOR') {
            $chainGestors = Organization::query()
                ->whereIn('id', SubgestorGestorRelationship::query()
                    ->where('subgestor_organization_id', $targetOrganizationId)
                    ->where('is_active', true)
                    ->pluck('gestor_organization_id'))
                ->whereKeyNot($targetOrganizationId)
                ->orderBy('legal_name')
                ->get();

            foreach ($chainGestors as $gestor) {
                $group = $this->branchGroup($gestor, 'GESTOR', isTarget: false);

                if ($group['branches'] !== []) {
                    $groups->push($group);
                }
            }
        }

        return $groups;
    }

    /**
     * @return array{organization: array{id: int, legal_name: string, role: string, is_target: bool}, branches: list<array<string, mixed>>}
     */
    private function branchGroup(Organization $organization, string $role, bool $isTarget): array
    {
        $branches = $this->activeBranchesQuery($organization->id)
            ->with(['municipality:id,name', 'department:id,name'])
            ->orderBy('name')
            ->get()
            ->map(fn (Branch $branch) => [
                'id' => $branch->id,
                'name' => $branch->name,
                'address' => $branch->address,
                'municipality' => $branch->municipality ? ['id' => $branch->municipality->id, 'name' => $branch->municipality->name] : null,
                'department' => $branch->department ? ['id' => $branch->department->id, 'name' => $branch->department->name] : null,
            ])
            ->values()
            ->all();

        return [
            'organization' => [
                'id' => $organization->id,
                'legal_name' => $organization->legal_name,
                'role' => $role,
                'is_target' => $isTarget,
            ],
            'branches' => $branches,
        ];
    }

    /**
     * Sede activa (FR-004/FR-008): `is_active`, `status = ACTIVE` y sin
     * soft delete.
     */
    private function activeBranchesQuery(int $organizationId): Builder
    {
        return Branch::query()
            ->where('organization_id', $organizationId)
            ->where('is_active', true)
            ->where('status', 'ACTIVE');
    }

    private function isActiveBranchOf(?int $branchId, ?int $organizationId): bool
    {
        return $branchId !== null && $organizationId !== null
            && $this->activeBranchesQuery($organizationId)->whereKey($branchId)->exists();
    }

    /**
     * Organización dueña de `$branchId` si es una de las sedes ofrecidas en
     * `$groups` (FR-011: cualquier sede activa del destinatario), o `null`.
     */
    private function receivingBranchOrganizationId(Collection $groups, int $branchId): ?int
    {
        $group = $groups->first(fn (array $group) => collect($group['branches'])->contains('id', $branchId));

        return $group === null ? null : (int) $group['organization']['id'];
    }

    /**
     * Spec 009 (data-model.md, "Reglas de validación"): todas las reglas del
     * Borrador que dependen de la base, juntas para responder un solo 422
     * (FR-016). Con `$forSubmit` exige además vehículo, conductor y al menos
     * un ítem (FR-017).
     *
     * @param  array<string, mixed>  $header  target_organization_id, receiving_branch_id, origin_branch_id, vehicle_id, transport_personnel_id, assistant_personnel_id
     * @param  array<int, array<string, mixed>>  $items  cada ítem con `waste_id`
     * @return array<string, list<string>>
     */
    private function draftErrors(?Organization $generator, array $header, array $items, bool $forSubmit): array
    {
        $errors = [];
        $generatorId = $generator?->id;
        $targetId = isset($header['target_organization_id']) ? (int) $header['target_organization_id'] : null;
        $eligibility = new WasteEligibilityService;

        // FR-003: destinatario con vínculo activo. FR-016a: cartera.
        $groups = $targetId === null ? null : $this->receivingBranchGroups($generator, $targetId);

        if ($groups === null) {
            $errors['target_organization_id'][] = self::NOT_LINKED_MESSAGE;
        } elseif ($eligibility->carteraBlocks($generatorId, $targetId)) {
            $errors['target_organization_id'][] = self::CARTERA_BLOCKED_MESSAGE;
        }

        // FR-004/FR-005/FR-011: sede receptora entre las ofrecidas.
        $evaluatorGestorId = null;
        $receivingBranchIsValid = false;

        if ($groups !== null) {
            $receivingOrganizationId = empty($header['receiving_branch_id'])
                ? null
                : $this->receivingBranchOrganizationId($groups, (int) $header['receiving_branch_id']);

            if ($receivingOrganizationId === null) {
                $errors['receiving_branch_id'][] = self::RECEIVING_BRANCH_MESSAGE;
            } else {
                $receivingBranchIsValid = true;
                // FR-010 (US3): sede de un Gestor alcanzado a través del Subgestor.
                $evaluatorGestorId = $receivingOrganizationId !== $targetId ? $receivingOrganizationId : null;
            }
        }

        // FR-008: sede de origen propia y activa.
        $originBranchId = empty($header['origin_branch_id']) ? null : (int) $header['origin_branch_id'];
        $originIsValid = $this->isActiveBranchOf($originBranchId, $generatorId);

        if (! $originIsValid) {
            $errors['origin_branch_id'][] = self::ORIGIN_BRANCH_MESSAGE;
        }

        // FR-009/FR-010: residuo propio y elegible para el destinatario.
        if ($forSubmit && $items === []) {
            $errors['items'][] = 'La solicitud debe tener al menos un residuo para poder enviarse.';
        }

        // /code-review: con eliminados, para distinguir "ya no existe" de "no es suyo".
        $wastes = Waste::withTrashed()->whereIn('id', collect($items)->pluck('waste_id')->filter()->unique()->all())->get()->keyBy('id');
        $eligibleWasteIds = $groups !== null && $receivingBranchIsValid
            ? $eligibility->eligibleApprovals((int) $generatorId, $targetId, null, $evaluatorGestorId)->pluck('waste_id')->unique()
            : null;
        $wastesByIndex = [];

        foreach ($items as $index => $item) {
            $waste = $wastes->get($item['waste_id'] ?? null);

            if ($waste === null || (int) $waste->organization_id !== (int) $generatorId) {
                $errors["items.{$index}.waste_id"][] = 'El residuo indicado no pertenece a su organización.';

                continue;
            }

            if ($waste->trashed()) {
                $errors["items.{$index}.waste_id"][] = "El residuo «{$waste->name}» fue eliminado. Quítelo de la solicitud.";

                continue;
            }

            if ($waste->status !== Waste::STATUS_APPROVED) {
                $errors["items.{$index}.waste_id"][] = "El residuo «{$waste->name}» ya no está Aprobado. Quítelo de la solicitud.";

                continue;
            }

            if ($eligibleWasteIds !== null && ! $eligibleWasteIds->contains($waste->id)) {
                $errors["items.{$index}.waste_id"][] = "El residuo «{$waste->name}» no tiene una evaluación técnica aprobada para el destinatario elegido.";

                continue;
            }

            $wastesByIndex[$index] = $waste;
        }

        // Spec 005 (FR-012, RN-056): residuos excluidos de la sede de origen.
        if ($originIsValid) {
            foreach ($eligibility->branchExclusionErrors($originBranchId, $wastesByIndex) as $key => $messages) {
                $errors[$key] = $messages;
            }
        }

        // FR-014 (R10): vehículo y conductor propios y activos; obligatorios al enviar (FR-017).
        if (! empty($header['vehicle_id'])) {
            $problem = $this->vehicleProblem((int) $header['vehicle_id'], $generatorId);

            if ($problem !== null) {
                $errors['vehicle_id'][] = "El vehículo indicado {$problem}.";
            }
        } elseif ($forSubmit) {
            $errors['vehicle_id'][] = 'Debe asignar un vehículo propio antes de enviar la solicitud.';
        }

        if (! empty($header['transport_personnel_id'])) {
            $problem = $this->transportPersonnelAssignabilityProblem((int) $header['transport_personnel_id'], $generatorId);

            if ($problem !== null) {
                $errors['transport_personnel_id'][] = "El conductor indicado {$problem}.";
            }
        } elseif ($forSubmit) {
            $errors['transport_personnel_id'][] = 'Debe asignar un conductor propio antes de enviar la solicitud.';
        }

        // FR-014a (decisión 13): auxiliar opcional, también al enviar; mismas
        // reglas que el conductor y distinto de él (patrón de la programación).
        if (! empty($header['assistant_personnel_id'])) {
            if (! empty($header['transport_personnel_id']) && (int) $header['assistant_personnel_id'] === (int) $header['transport_personnel_id']) {
                $errors['assistant_personnel_id'][] = 'El auxiliar debe ser distinto del conductor.';
            } else {
                $problem = $this->transportPersonnelAssignabilityProblem((int) $header['assistant_personnel_id'], $generatorId);

                if ($problem !== null) {
                    $errors['assistant_personnel_id'][] = "El auxiliar indicado {$problem}.";
                }
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function throwIfErrors(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Spec 009 (R10): de la organización, sin eliminar, `is_active` y
     * `operational_status = ACTIVE`. Antes solo se miraba la organización, con
     * `withTrashed()`. Motivo en frase sin sujeto, o `null` si es asignable.
     */
    private function vehicleProblem(int $vehicleId, ?int $organizationId): ?string
    {
        $vehicle = Vehicle::query()->find($vehicleId);

        if ($vehicle === null || $organizationId === null || (int) $vehicle->organization_id !== $organizationId) {
            return 'no pertenece a su organización';
        }

        if (! $vehicle->is_active || $vehicle->operational_status !== 'ACTIVE') {
            return 'no está activo y no puede asignarse';
        }

        return null;
    }

    /**
     * Spec 009 (FR-023, R13): el destinatario sigue entre los vínculos activos
     * del Generador transportador.
     */
    private function targetLinkIsActive(UnloadRequest $unloadRequest): bool
    {
        $generator = Organization::query()->find($unloadRequest->carrier_organization_id);

        return $generator !== null && (new CommercialCounterpartyService)->counterpartiesFor($generator)
            ->contains(fn (array $entry) => (int) $entry['organization']->id === (int) $unloadRequest->target_organization_id);
    }

    /**
     * Spec 009 (FR-023, R13): en dos pasos, el Subgestor destinatario sigue
     * vinculado al Gestor dueño de la sede receptora.
     */
    private function chainLinkIsActive(UnloadRequest $unloadRequest): bool
    {
        return SubgestorGestorRelationship::isActiveBetween($unloadRequest->target_organization_id, $unloadRequest->receivingOrganizationId());
    }

    /**
     * Spec 009 (FR-020, FR-023): el paso que aprueba el actor en el estado
     * actual (`APPROVED` o `INTERMEDIARY_APPROVED`), con sus validaciones.
     * Se llama antes de la transición y otra vez sobre la fila bloqueada.
     */
    private function approvalStep(UnloadRequest $unloadRequest, bool $checkLinks = true): string
    {
        $unloadRequest->loadMissing('unloadRequestStatus');
        $fromCode = $unloadRequest->unloadRequestStatus?->code;
        $twoSteps = $unloadRequest->requiresIntermediaryApproval();

        if ($fromCode !== 'SUBMITTED' && ! ($twoSteps && $fromCode === 'INTERMEDIARY_APPROVED')) {
            throw ValidationException::withMessages([
                'unload_request_status' => ['Solo se puede aprobar una solicitud Enviada o Pendiente del Gestor.'],
            ]);
        }

        if ($checkLinks && $unloadRequest->target_organization_id !== null && ! $this->targetLinkIsActive($unloadRequest)) {
            throw ValidationException::withMessages([
                'target_organization_id' => ['El vínculo comercial entre el Generador y el destinatario ya no está activo: la solicitud no se puede aprobar.'],
            ]);
        }

        if ($checkLinks && $twoSteps && ! $this->chainLinkIsActive($unloadRequest)) {
            throw ValidationException::withMessages([
                'receiving_branch_id' => ['El vínculo entre el Subgestor y el Gestor de la sede receptora ya no está activo: la solicitud no se puede aprobar.'],
            ]);
        }

        return $twoSteps && $fromCode === 'SUBMITTED' ? 'INTERMEDIARY_APPROVED' : 'APPROVED';
    }

    private function assertRejectable(UnloadRequest $unloadRequest): void
    {
        $unloadRequest->loadMissing('unloadRequestStatus');
        $fromCode = $unloadRequest->unloadRequestStatus?->code;

        if ($fromCode !== 'SUBMITTED' && ! ($unloadRequest->requiresIntermediaryApproval() && $fromCode === 'INTERMEDIARY_APPROVED')) {
            throw ValidationException::withMessages([
                'unload_request_status' => ['Solo se puede rechazar una solicitud Enviada o Pendiente del Gestor.'],
            ]);
        }
    }

    /**
     * FR-017: reglas del envío sobre lo guardado.
     *
     * @return array<string, list<string>>
     */
    private function submitErrors(UnloadRequest $unloadRequest): array
    {
        $generator = Organization::query()->find($unloadRequest->carrier_organization_id);
        $savedItems = $unloadRequest->items()->orderBy('line_number')->get();
        $items = $savedItems->map(fn (UnloadRequestItem $item) => ['waste_id' => $item->waste_id])->all();

        $errors = $this->draftErrors($generator, $unloadRequest->only([
            'target_organization_id', 'receiving_branch_id', 'origin_branch_id', 'vehicle_id', 'transport_personnel_id',
            'assistant_personnel_id',
        ]), $items, forSubmit: true);

        // /code-review: lo que `store()` validó y pudo cambiar después.
        if ($generator === null || ! $generator->hasCapability('can_generate_waste')) {
            $errors['carrier_organization_id'][] = 'Solo organizaciones Generador pueden enviar solicitudes de descargue.';
        }

        // FR-013: si hay fecha estimada, debe seguir siendo futura.
        if ($unloadRequest->estimated_arrival_at !== null && $unloadRequest->estimated_arrival_at->isPast()) {
            $errors['estimated_arrival_at'][] = 'La fecha estimada de llegada ya pasó. Actualícela o déjela vacía antes de enviar la solicitud.';
        }

        // FR-012: la unidad de cada ítem sigue activa en el catálogo.
        $activeUnits = DB::table('measurement_units')
            ->whereIn('code', $savedItems->pluck('unit_of_measure')->filter()->unique()->all())
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->pluck('code')
            ->all();

        foreach ($savedItems->values() as $index => $item) {
            if (! in_array($item->unit_of_measure, $activeUnits, true)) {
                $errors["items.{$index}.unit_of_measure"][] = "La unidad «{$item->unit_of_measure}» ya no está disponible. Edite el ítem antes de enviar la solicitud.";
            }
        }

        return $errors;
    }

    /**
     * FR-013 (/code-review): en `update()`, la fecha estimada solo debe ser
     * futura si cambió respecto a lo guardado.
     */
    private function assertArrivalNotMovedToPast(?string $estimatedArrivalAt, UnloadRequest $unloadRequest): void
    {
        if ($estimatedArrivalAt === null) {
            return;
        }

        $new = Carbon::parse($estimatedArrivalAt);
        $stored = $unloadRequest->estimated_arrival_at;

        if ($stored !== null && $new->equalTo($stored)) {
            return;
        }

        if ($new->isPast()) {
            throw ValidationException::withMessages([
                'estimated_arrival_at' => ['La fecha estimada de llegada no puede quedar en el pasado.'],
            ]);
        }
    }

    /**
     * N2: lo que cambia al editar el Borrador, para la auditoría.
     *
     * @return array{target_organization_id: int|null, receiving_branch_id: int|null, origin_branch_id: int|null, items_count: int}
     */
    private function auditSnapshot(UnloadRequest $unloadRequest): array
    {
        return [
            'target_organization_id' => $unloadRequest->target_organization_id,
            'receiving_branch_id' => $unloadRequest->receiving_branch_id,
            'origin_branch_id' => $unloadRequest->origin_branch_id,
            'items_count' => $unloadRequest->items()->count(),
        ];
    }

    private function assertDraft(UnloadRequest $unloadRequest, string $message): void
    {
        if ($unloadRequest->unloadRequestStatus?->code !== 'DRAFT') {
            throw ValidationException::withMessages(['unload_request_status' => [$message]]);
        }
    }

    /**
     * Cabecera asignable desde el payload ya validado (R5: nunca modalidad,
     * transportador, manifiesto ni programación).
     *
     * @return array<string, mixed>
     */
    private function headerAttributes(array $data): array
    {
        $attributes = [
            'target_organization_id' => (int) $data['target_organization_id'],
            'receiving_branch_id' => (int) $data['receiving_branch_id'],
            'origin_branch_id' => (int) $data['origin_branch_id'],
            'vehicle_id' => $data['vehicle_id'] ?? null,
            'transport_personnel_id' => $data['transport_personnel_id'] ?? null,
            'assistant_personnel_id' => $data['assistant_personnel_id'] ?? null,
            // FR-013 (/code-review): la fecha llega en ISO con offset; se
            // normaliza a UTC antes de guardar (Eloquent formatea sin zona).
            'estimated_arrival_at' => isset($data['estimated_arrival_at']) ? Carbon::parse($data['estimated_arrival_at'])->utc() : null,
            'priority' => $data['priority'] ?? 'NORMAL',
        ];

        return $attributes;
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function createItems(UnloadRequest $unloadRequest, array $items): void
    {
        foreach (array_values($items) as $index => $itemData) {
            UnloadRequestItem::query()->create([
                'tenant_organization_id' => $unloadRequest->tenant_organization_id,
                'unload_request_id' => $unloadRequest->id,
                'manifest_load_item_id' => null,
                'waste_id' => $itemData['waste_id'],
                'requested_quantity' => $itemData['requested_quantity'],
                'unit_of_measure' => $itemData['unit_of_measure'],
                'packaging_type' => $itemData['packaging_type'] ?? null,
                'line_number' => $index + 1,
                'is_active' => true,
            ]);
        }
    }

    private function freshForResponse(UnloadRequest $unloadRequest): UnloadRequest
    {
        return $unloadRequest->fresh([
            'items' => fn ($query) => $query->orderBy('line_number'),
            'unloadRequestStatus',
            'receivingBranch:id,name,organization_id',
            'originBranch:id,name,organization_id',
            'targetOrganization:id,legal_name',
        ])->append('pending_decider_organization_id');
    }

    private function defaultStatusId(string $code): int
    {
        $id = UnloadRequestStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo unload_request_statuses sin el valor '{$code}' sembrado.");
        }

        return $id;
    }

    private function generateRequestNumber(int $carrierOrganizationId): string
    {
        do {
            $code = sprintf('SOL-%d-%s', $carrierOrganizationId, Str::upper(Str::random(8)));
        } while (UnloadRequest::withTrashed()->where('tenant_organization_id', $carrierOrganizationId)->where('request_number', $code)->exists());

        return $code;
    }

    /**
     * Spec 009 (data-model.md): reglas de forma de `store()` y `update()`. Las
     * reglas que dependen de la base van en `draftErrors()`.
     *
     * @return array<string, list<mixed>>
     */
    private function draftValidationRules(bool $forUpdate = false): array
    {
        return [
            'target_organization_id' => ['required', 'integer'],
            'receiving_branch_id' => ['required', 'integer'],
            'origin_branch_id' => ['required', 'integer'],
            'vehicle_id' => ['sometimes', 'nullable', 'integer'],
            'transport_personnel_id' => ['sometimes', 'nullable', 'integer'],
            'assistant_personnel_id' => ['sometimes', 'nullable', 'integer'],
            // FR-013: opcional; si viene, no en el pasado.
            // En `update()` se valida aparte, solo si cambió (`assertArrivalNotMovedToPast()`).
            'estimated_arrival_at' => $forUpdate
                ? ['sometimes', 'nullable', 'date']
                : ['sometimes', 'nullable', 'date', 'after_or_equal:now'],
            // T044e: catálogo cerrado; `metadata` ya no se acepta del cliente.
            'priority' => ['sometimes', 'string', Rule::in(self::PRIORITIES)],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.waste_id' => ['required', 'integer'],
            // FR-012: cantidad mayor que cero y unidad del catálogo (código de measurement_units).
            'items.*.requested_quantity' => ['required', 'numeric', 'gt:0', 'max:'.self::MAX_QUANTITY],
            'items.*.unit_of_measure' => [
                'required', 'string', 'max:20',
                Rule::exists('measurement_units', 'code')->where('is_active', true)->whereNull('deleted_at'),
            ],
            'items.*.packaging_type' => ['sometimes', 'nullable', 'string', 'max:100'],
        ];
    }
}
