<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\GestorCarrierAuthorization;
use App\Models\Locality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationContact;
use App\Models\Role;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportSchedule;
use App\Models\TransportScheduleItem;
use App\Models\TransportStatus;
use App\Models\UnloadRequest;
use App\Models\User;
use App\Models\UserRole;
use App\Models\UserStatus;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Models\WorkflowLog;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Database\Seeders\TransportScheduleWorkflowSeeder;
use Database\Seeders\TransportStatusSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CollectionRouteScenario;

// Módulo Programación Logística, Fase 2a (D-PRG-01 a D-PRG-14) --
// TransportScheduleController + TransportScheduleWorkflowService. Mismo
// patrón de fixtures que ServiceRequestControllerTest (prefijo `ts` en vez
// de `sr` para no colisionar -- funciones globales de nivel de archivo Pest).
//
// Hallazgo Medio (revisión de seguridad Programación/Dispatch, 2026-07-19):
// el `beforeEach()` ahora corre `PermissionSeeder`/`RolePermissionSeeder`
// REALES -- antes `tsActor()` fabricaba `role_permissions` ad-hoc vía
// `firstOrCreate()`, lo que ocultaba el hallazgo Alto de que
// `RolePermissionSeeder` NUNCA había asignado `transport_schedules.*` al rol
// `LOGÍSTICA` en producción (la suite pasaba en verde con permisos que no
// existían fuera del test). Ahora `tsActor()` asigna el rol REAL sin
// fabricar sus permisos -- si alguien vuelve a romper esa asignación en
// `RolePermissionSeeder`, esta suite entera se cae en rojo.
beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(ServiceStatusSeeder::class);
    $this->seed(ServiceItemStatusSeeder::class);
    $this->seed(TransportStatusSeeder::class);
    $this->seed(TransportScheduleWorkflowSeeder::class);
    // Fase 4 "Cita de Recepción en Planta" (D-PRG-13): confirm() ahora
    // dispara la creación automática de una unload_requests -- necesita el
    // catálogo de estados sembrado, aunque esta suite no pruebe la Fase 4
    // directamente (ver UnloadRequestControllerTest para esos casos).
    $this->seed(UnloadRequestStatusSeeder::class);
});

/**
 * A diferencia de `srActor()` (Solicitudes de Servicio, autorizado por
 * `business_role_id` de la ORGANIZACIÓN actora), `TransportScheduleWorkflowSeeder`
 * autoriza sus transiciones humanas por `role_id` del catálogo de SISTEMA
 * ('LOGÍSTICA', ya sembrado por `RoleSeeder`) -- el actor mismo debe tener
 * ese rol asignado (`user_roles`), no basta con que su organización tenga
 * cierto `business_role`.
 *
 * A diferencia de la versión anterior de este helper, YA NO fabrica
 * `permissions`/`role_permissions` ad-hoc -- asigna el rol `LOGÍSTICA` REAL
 * (sembrado por `RoleSeeder`, con sus permisos reales ya adjuntos por
 * `RolePermissionSeeder` en el `beforeEach`). `$codes` se conserva como
 * parámetro (documenta qué permiso espera cada test) pero ya NO controla qué
 * permisos recibe el actor -- eso lo decide, correctamente, el seeder de
 * producción; un array vacío sigue significando "sin rol asignado" (actor
 * sin ningún permiso).
 */
function tsActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    if ($codes !== []) {
        $role = Role::query()->where('code', 'LOGÍSTICA')->firstOrFail();

        UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);
    }

    return $actor;
}

function tsPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return tsActor($codes, $platform->id);
}

function tsGeneratorOrganization(): Organization
{
    $organization = Organization::factory()->create();
    $generator = BusinessRole::query()->where('code', 'GENERATOR')->firstOrFail();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $generator->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

/**
 * `GESTOR` ya tiene `can_transport_waste=true` sembrado (BusinessRoleSeeder)
 * -- reutilizable directamente como "organización que programa" (Modalidad 1).
 */
function tsGestorOrganization(): Organization
{
    $organization = Organization::factory()->create();
    $gestor = BusinessRole::query()->where('code', 'GESTOR')->firstOrFail();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $gestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

/**
 * TRANSPORTER: organización dedicada EXCLUSIVAMENTE al transporte, distinta
 * del Gestor -- "Modalidad 3" (revisión especialista-seguridad): un
 * Transportador INDEPENDIENTE contratado por un Gestor, ver
 * GestorCarrierAuthorizationControllerTest para el CRUD de la autorización
 * misma.
 */
function tsCarrierOrganization(): Organization
{
    $organization = Organization::factory()->create();
    $transporter = BusinessRole::query()->where('code', 'TRANSPORTER')->firstOrFail();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $transporter->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

/**
 * Construye un `waste_service_request_item` YA ACEPTADO (`item_status=ACCEPTED`)
 * cuya `waste_treatment_approval` pertenece a `$gestor` -- building block
 * reutilizado por casi todos los tests. `$branch` es la sede del Generador,
 * usada como `waste_service_requests.branch_id` (== `source_branch_id`
 * exigido por `TransportScheduleController::store()`).
 *
 * @return array{0: WasteServiceRequest, 1: WasteServiceRequestItem}
 */
function tsAcceptedItemFixture(Organization $generator, Organization $gestor, Branch $branch): array
{
    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    // Spec 011 (FR-027): un ítem ACEPTADO solo existe con la aprobación final
    // de la cabecera, y Programación lo exige.
    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $branch->id,
        'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'APPROVED')->value('id'),
    ]);

    $acceptedStatusId = ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id');

    $item = WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
        'item_status_id' => $acceptedStatusId,
    ]);

    return [$serviceRequest, $item];
}

/**
 * `destination_branch_id` por defecto pertenece a la MISMA organización que
 * `$vehicle` (== la organización actora que programa, en todos los tests de
 * este archivo) -- hallazgo Medio (revisión de seguridad Programación/
 * Dispatch, 2026-07-19): `TransportScheduleController` ahora valida que
 * `destination_branch_id` pertenezca a la organización actora, mismo
 * criterio que ya aplicaba a `source_branch_id`/`vehicle_id`/
 * `transport_personnel_id`.
 */
function tsStorePayload(WasteServiceRequest $serviceRequest, WasteServiceRequestItem $item, Vehicle $vehicle, TransportPersonnel $personnel, Branch $sourceBranch, ?Branch $destinationBranch = null): array
{
    return [
        'waste_service_request_id' => $serviceRequest->id,
        'vehicle_id' => $vehicle->id,
        'transport_personnel_id' => $personnel->id,
        'source_branch_id' => $sourceBranch->id,
        'destination_branch_id' => ($destinationBranch ?? Branch::factory()->create(['organization_id' => $vehicle->organization_id]))->id,
        'scheduled_pickup_at' => now()->addDay()->toIso8601String(),
        'items' => [
            ['waste_service_request_item_id' => $item->id, 'scheduled_quantity' => 50],
        ],
    ];
}

/**
 * Crea una `TransportSchedule` directamente en BD (sin pasar por el
 * endpoint `store()`) -- building block reutilizado por los tests de
 * filtros `date`/`locality_id` e `localitySummary()`, donde lo relevante
 * es `source_branch_id`/`scheduled_pickup_at`/estado, no el ciclo completo
 * de validación de `store()` (ya cubierto por los tests de arriba).
 * `$statusCode` por defecto `BOR` (estado inicial real de `store()`).
 */
function tsCreateSchedule(Organization $gestor, Branch $sourceBranch, Branch $destinationBranch, WasteServiceRequestItem $item, Carbon $scheduledPickupAt, string $statusCode = 'BOR'): TransportSchedule
{
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $statusId = TransportStatus::query()->where('code', $statusCode)->value('id');

    $schedule = new TransportSchedule;
    $schedule->fill([
        'tenant_organization_id' => $gestor->id,
        'organization_id' => $gestor->id,
        'waste_service_request_id' => $item->service_request_id,
        'schedule_number' => 'PRG-TEST-'.Str::upper(Str::random(10)),
        'source_branch_id' => $sourceBranch->id,
        'destination_branch_id' => $destinationBranch->id,
        'vehicle_id' => $vehicle->id,
        'transport_personnel_id' => $personnel->id,
        'scheduled_pickup_at' => $scheduledPickupAt,
        'is_active' => true,
    ]);
    $schedule->forceFill(['transport_status_id' => $statusId]);
    $schedule->save();

    return $schedule;
}

// ---- store(): creación válida + anti-IDOR + doble-programación ----

test('store crea la cabecera en BOR + items', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $response->assertJsonPath('transport_schedule.organization_id', $gestor->id)
        ->assertJsonPath('transport_schedule.transport_status.code', 'BOR')
        ->assertJsonPath('transport_schedule.items.0.waste_service_request_item_id', $item->id);

    expect(TransportScheduleItem::query()->where('waste_service_request_item_id', $item->id)->exists())->toBeTrue();
});

test('store rechaza un ítem cuya aprobación pertenece a OTRO Gestor (anti-IDOR, autorización cruzada)', function () {
    $generator = tsGeneratorOrganization();
    $gestorOwner = tsGestorOrganization();
    $gestorImpostor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestorOwner, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestorImpostor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestorImpostor->id]);

    $actor = tsActor(['transport_schedules.create'], $gestorImpostor->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id'); // T033 (hallazgo 3): 422 genérico antes de mirar el ítem.

    expect(TransportSchedule::query()->count())->toBe(0);
});

// ---- "Modalidad 3" (revisión especialista-seguridad): GestorCarrierAuthorization ----

/**
 * (a) Regresión explícita: un Transportador INDEPENDIENTE (organización
 * TRANSPORTER, NO el Gestor) SIN ninguna `GestorCarrierAuthorization`
 * vigente sigue bloqueado -- mismo comportamiento 422 que existía ANTES de
 * este lote (ver también el test de anti-IDOR contra otro Gestor, arriba).
 */
test('store (Modalidad 3, a): un Transportador independiente SIN autorización vigente NO puede programar ítems del Gestor', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $carrier = tsCarrierOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    $actor = tsActor(['transport_schedules.create'], $carrier->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id'); // T033 (hallazgo 3): 422 genérico antes de mirar el ítem.

    expect(TransportSchedule::query()->count())->toBe(0);
});

/**
 * (b) Con una `GestorCarrierAuthorization` VIGENTE otorgada por el Gestor
 * dueño del ítem, el Transportador independiente SÍ puede programar.
 */
test('store (Modalidad 3, b): un Transportador independiente CON autorización vigente SÍ puede programar ítems del Gestor', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $carrier = tsCarrierOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    GestorCarrierAuthorization::factory()->create([
        'gestor_organization_id' => $gestor->id,
        'carrier_organization_id' => $carrier->id,
        'is_active' => true,
    ]);

    $vehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    $actor = tsActor(['transport_schedules.create'], $carrier->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $response->assertJsonPath('transport_schedule.organization_id', $carrier->id);
    expect(TransportSchedule::query()->count())->toBe(1);
});

/**
 * (c) Revocar la autorización (`is_active=false`) bloquea programaciones
 * NUEVAS a partir de la revocación, pero NO afecta las programaciones YA
 * CREADAS bajo esa autorización (siguen existiendo y su ciclo de vida
 * continúa normalmente) -- decisión de este lote, mismo criterio simple ya
 * usado por `organization_cartera_statuses` (D-S12): la revocación es hacia
 * adelante, no retroactiva.
 */
test('store (Modalidad 3, c): revocar la autorización bloquea programaciones NUEVAS pero NO afecta las YA creadas', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $carrier = tsCarrierOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequestA, $itemA] = tsAcceptedItemFixture($generator, $gestor, $branch);
    [$serviceRequestB, $itemB] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $authorization = GestorCarrierAuthorization::factory()->create([
        'gestor_organization_id' => $gestor->id,
        'carrier_organization_id' => $carrier->id,
        'is_active' => true,
    ]);

    $vehicleA = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $personnelA = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    $actor = tsActor(['transport_schedules.create'], $carrier->id);

    $responseA = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequestA, $itemA, $vehicleA, $personnelA, $branch))
        ->assertCreated();

    // Revoca la autorización (in-place, sin borrar el registro).
    $authorization->forceFill(['is_active' => false, 'revoked_at' => now()])->save();

    $vehicleB = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $personnelB = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequestB, $itemB, $vehicleB, $personnelB, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id'); // T033 (hallazgo 3): 422 genérico antes de mirar el ítem.

    // La programación creada ANTES de revocar sigue existiendo y accesible.
    expect(TransportSchedule::query()->count())->toBe(1);
    expect(TransportSchedule::query()->find($responseA->json('transport_schedule.id')))->not->toBeNull();
});

test('store rechaza un ítem que NO está en estado ACCEPTED', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestor->id, 'waste_id' => $waste->id]);
    // Cabecera APROBADA: lo que se prueba es el estado del ÍTEM (spec 011 / T033).
    $serviceRequest = WasteServiceRequest::factory()->create(['organization_id' => $generator->id, 'branch_id' => $branch->id, 'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'APPROVED')->value('id')]);
    $pendingStatusId = ServiceItemStatus::query()->where('code', 'PENDING')->value('id');
    $item = WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
        'item_status_id' => $pendingStatusId,
    ]);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.waste_service_request_item_id');
});

// Spec 011 (FR-027, research R9): defensa explícita -- además del ítem
// ACEPTADO, la cabecera debe tener la aprobación final. Una solicitud
// "Aprobada por el Subgestor" todavía no se puede agendar.
test('spec 011 FR-027: store rechaza un ítem aceptado de una solicitud sin aprobación final', function (string $headerCode) {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $serviceRequest->forceFill(['service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', $headerCode)->value('id')])->save();

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id');
})->with(['UNDER_REVIEW', 'INTERMEDIARY_APPROVED']);

/**
 * Spec 011 (T033, hallazgo 2): solicitud APROBADA dirigida a un Subgestor,
 * con el ítem evaluado por `$gestor` por delegación (un paso) o por reenvío
 * (cadena, ya aprobada por el Subgestor).
 *
 * Spec 012 (FR-013, FR-014): el Subgestor tiene rol de negocio SUBGESTOR
 * (con `can_transport_waste`, BusinessRoleSeeder) porque desde esta spec es
 * él quien programa en la cadena y en la delegada.
 *
 * @return array{0: WasteServiceRequest, 1: WasteServiceRequestItem, 2: Organization}
 */
function tsChainApprovedFixture(Organization $generator, Organization $gestor, Branch $branch, bool $delegated): array
{
    $subgestor = Organization::factory()->create();
    OrganizationBusinessRole::query()->create([
        'organization_id' => $subgestor->id,
        'business_role_id' => BusinessRole::query()->where('code', 'SUBGESTOR')->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $serviceRequest->forceFill([
        'counterparty_organization_id' => $subgestor->id,
        'gestor_organization_id' => $gestor->id,
        'intermediary_decided_at' => $delegated ? null : now(),
        'flow_type' => $delegated ? 'DELEGATED' : 'CHAIN',
    ])->save();
    // La evaluación con intermediario nace con sus estados intermedios (CHECK
    // de la tabla): se crea una nueva y se le asigna al ítem.
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $item->waste_id,
        'delegated_by_organization_id' => $delegated ? $subgestor->id : null,
        'forwarded_by_organization_id' => $delegated ? null : $subgestor->id,
    ]);
    $item->forceFill(['waste_treatment_approval_id' => $approval->id])->save();

    return [$serviceRequest->fresh(), $item->fresh(), $subgestor->fresh()];
}

test('T033 hallazgo 2: el Gestor de referencia de una solicitud delegada no la puede programar', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsChainApprovedFixture($generator, $gestor, $branch, delegated: true);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs(tsActor(['transport_schedules.create'], $gestor->id))
        ->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id');

    expect(TransportSchedule::query()->count())->toBe(0);
});

// Spec 012 (FR-013, S8, SC-003; reescribe "en la cadena aprobada el Gestor
// que ya ve la solicitud sigue programando", que contradice la decisión 1):
// en la cadena el Gestor ya NO programa desde las pantallas viejas, aunque
// vea la solicitud; responde el mismo 422 genérico de T033.
test('spec 012 FR-013: en la cadena aprobada el Gestor ya no programa desde el Calendario (422 genérico)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsChainApprovedFixture($generator, $gestor, $branch, delegated: false);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs(tsActor(['transport_schedules.create'], $gestor->id))
        ->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id');

    expect(TransportSchedule::query()->count())->toBe(0);
});

test('spec 012 FR-013: en la cadena y en la delegada programa el Subgestor con sus recursos (deuda spec 011 resuelta)', function (bool $delegated) {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item, $subgestor] = tsChainApprovedFixture($generator, $gestor, $branch, delegated: $delegated);

    $vehicle = Vehicle::factory()->create(['organization_id' => $subgestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $subgestor->id]);

    $this->actingAs(tsActor(['transport_schedules.create'], $subgestor->id))
        ->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated()
        ->assertJsonPath('transport_schedule.organization_id', $subgestor->id);
})->with(['cadena' => [false], 'delegada' => [true]]);

test('spec 012 D3: un transportador autorizado solo por el Gestor ya no programa una solicitud de cadena; uno autorizado por el Subgestor sí', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item, $subgestor] = tsChainApprovedFixture($generator, $gestor, $branch, delegated: false);

    $carrier = tsCarrierOrganization();
    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $gestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $vehicle = Vehicle::factory()->create(['organization_id' => $carrier->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $carrier->id]);
    $actor = tsActor(['transport_schedules.create'], $carrier->id);

    $this->actingAs($actor)
        ->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('waste_service_request_id');

    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $subgestor->id, 'carrier_organization_id' => $carrier->id, 'is_active' => true]);

    $this->actingAs($actor)
        ->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();
});

test('T033 hallazgo 3: una solicitud inexistente y una ajena responden el mismo 422, antes de validar la sede', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherGestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$foreignRequest, $foreignItem] = tsAcceptedItemFixture($generator, $otherGestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);
    $otherBranch = Branch::factory()->create();

    $errorFor = function (array $payload) use ($actor) {
        $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)->assertUnprocessable();

        expect($response->json('errors'))->toHaveKey('waste_service_request_id')
            ->not->toHaveKey('source_branch_id');

        return $response->json('errors.waste_service_request_id');
    };

    $foreign = $errorFor([...tsStorePayload($foreignRequest, $foreignItem, $vehicle, $personnel, $branch), 'source_branch_id' => $otherBranch->id]);
    $missing = $errorFor([...tsStorePayload($foreignRequest, $foreignItem, $vehicle, $personnel, $branch), 'waste_service_request_id' => 999999, 'source_branch_id' => $otherBranch->id]);

    expect($foreign)->toBe($missing);
});

test('store rechaza un vehicle_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $otherOrganization->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('vehicle_id');
});

test('store rechaza un transport_personnel_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $otherOrganization->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_personnel_id');
});

test('store rechaza un ítem ya asignado a OTRA programación de transporte ACTIVA (doble-programación)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    // Segunda organización, SU PROPIO vehículo/conductor, intentando cubrir
    // el MISMO ítem (ya cubierto por la programación anterior, todavía en
    // BOR -- estado no-final).
    $vehicle2 = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel2 = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle2, $personnel2, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.waste_service_request_item_id');

    expect(TransportSchedule::query()->count())->toBe(1);
});

test('store permite re-programar un ítem cuya programación previa fue CANCELADA', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.cancel'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $firstSchedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$firstSchedule->id}/cancel")->assertOk();

    $vehicle2 = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel2 = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle2, $personnel2, $branch))
        ->assertCreated();

    expect(TransportSchedule::query()->count())->toBe(2);
});

test('store rechaza cuando la organización actora NO tiene la capacidad can_transport_waste', function () {
    $generator = tsGeneratorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $serviceRequest = WasteServiceRequest::factory()->create(['organization_id' => $generator->id, 'branch_id' => $branch->id]);
    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $item = WasteServiceRequestItem::factory()->create(['service_request_id' => $serviceRequest->id, 'waste_id' => $waste->id]);

    $vehicle = Vehicle::factory()->create(['organization_id' => $generator->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $generator->id]);

    // El Generador NO tiene business_role con can_transport_waste=true.
    $actor = tsActor(['transport_schedules.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertForbidden();

    expect(TransportSchedule::query()->count())->toBe(0);
});

test('store rechaza source_branch_id distinto de la sede de la solicitud de servicio de origen', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $otherBranch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $otherBranch);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('source_branch_id');
});

// ---- submit()/confirm()/cancel(): transiciones + WorkflowLog ----

test('submit() transiciona BOR->PEND y escribe un WorkflowLog', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'PEND');

    $log = WorkflowLog::query()
        ->where('process_type', 'TRANSPORT_SCHEDULE')
        ->where('process_id', $schedule->id)
        ->where('new_status', 'PEND')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->previous_status)->toBe('BOR')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->tenant_organization_id)->toBe($gestor->id);
});

test('confirm() desde PEND encadena PEND->PROG->CONF (2 transiciones en una sola llamada)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")->assertOk();

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CONF');

    $logs = WorkflowLog::query()
        ->where('process_type', 'TRANSPORT_SCHEDULE')
        ->where('process_id', $schedule->id)
        ->orderBy('id')
        ->get();

    expect($logs)->toHaveCount(3); // BOR->PEND (submit) + PEND->PROG + PROG->CONF (confirm)
    expect($logs[1]->previous_status)->toBe('PEND')->and($logs[1]->new_status)->toBe('PROG');
    expect($logs[2]->previous_status)->toBe('PROG')->and($logs[2]->new_status)->toBe('CONF');
});

test('confirm() desde PROG solo aplica PROG->CONF (1 WorkflowLog nuevo)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $progStatusId = TransportStatus::query()->where('code', 'PROG')->value('id');
    $schedule->forceFill(['transport_status_id' => $progStatusId])->save();

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CONF');

    $logs = WorkflowLog::query()
        ->where('process_type', 'TRANSPORT_SCHEDULE')
        ->where('process_id', $schedule->id)
        ->get();

    expect($logs)->toHaveCount(1);
    expect($logs[0]->previous_status)->toBe('PROG')->and($logs[0]->new_status)->toBe('CONF');
});

test('cancel() alcanzable desde BOR/PEND/PROG/CONF y escribe WorkflowLog', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.cancel'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/cancel")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CANC');

    $log = WorkflowLog::query()
        ->where('process_type', 'TRANSPORT_SCHEDULE')
        ->where('process_id', $schedule->id)
        ->where('new_status', 'CANC')
        ->first();

    expect($log)->not->toBeNull()->and($log->previous_status)->toBe('BOR');
});

test('cancel() NO está sembrado desde EJEC (transición inexistente -> 422)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.cancel'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $ejecStatusId = TransportStatus::query()->where('code', 'EJEC')->value('id');
    $schedule->forceFill(['transport_status_id' => $ejecStatusId])->save();

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/cancel")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_status');
});

// ---- update(): solo mientras BOR/PEND ----

test('update() permite editar mientras esté en BOR, rechaza una vez en CONF', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));

    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['priority' => 'URGENT'])
        ->assertOk()
        ->assertJsonPath('transport_schedule.priority', 'URGENT');

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")->assertOk();
    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")->assertOk();

    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['priority' => 'LOW'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_status');
});

// ---- index()/show(): aislamiento tenant-vs-platform-staff ----

test('index(): una organización ve SOLO sus propias programaciones; platform staff ve todas y puede filtrar', function () {
    $generatorA = tsGeneratorOrganization();
    $gestorA = tsGestorOrganization();
    $branchA = Branch::factory()->create(['organization_id' => $generatorA->id]);
    [$serviceRequestA, $itemA] = tsAcceptedItemFixture($generatorA, $gestorA, $branchA);
    $vehicleA = Vehicle::factory()->create(['organization_id' => $gestorA->id]);
    $personnelA = TransportPersonnel::factory()->create(['organization_id' => $gestorA->id]);
    $actorA = tsActor(['transport_schedules.create', 'transport_schedules.read'], $gestorA->id);

    $responseA = $this->actingAs($actorA)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequestA, $itemA, $vehicleA, $personnelA, $branchA))
        ->assertCreated();

    $generatorB = tsGeneratorOrganization();
    $gestorB = tsGestorOrganization();
    $branchB = Branch::factory()->create(['organization_id' => $generatorB->id]);
    [$serviceRequestB, $itemB] = tsAcceptedItemFixture($generatorB, $gestorB, $branchB);
    $vehicleB = Vehicle::factory()->create(['organization_id' => $gestorB->id]);
    $personnelB = TransportPersonnel::factory()->create(['organization_id' => $gestorB->id]);
    $actorB = tsActor(['transport_schedules.create'], $gestorB->id);

    $this->actingAs($actorB)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequestB, $itemB, $vehicleB, $personnelB, $branchB))
        ->assertCreated();

    $viewA = $this->actingAs($actorA)->getJson('/api/admin/transport-schedules')->assertOk();
    expect($viewA->json('total'))->toBe(1)
        ->and(collect($viewA->json('data'))->pluck('id'))->toContain($responseA->json('transport_schedule.id'));

    $platformActor = tsPlatformStaffActor(['transport_schedules.read']);
    $allView = $this->actingAs($platformActor)->getJson('/api/admin/transport-schedules')->assertOk();
    expect($allView->json('total'))->toBe(2);

    $filteredView = $this->actingAs($platformActor)
        ->getJson("/api/admin/transport-schedules?organization_id={$gestorA->id}")
        ->assertOk();
    expect($filteredView->json('total'))->toBe(1);
});

test('show(): una organización ajena recibe 403 (IDOR)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $foreignOrganization = tsGestorOrganization();
    $foreignActor = tsActor(['transport_schedules.read'], $foreignOrganization->id);

    $this->actingAs($foreignActor)
        ->getJson("/api/admin/transport-schedules/{$response->json('transport_schedule.id')}")
        ->assertForbidden();
});

// ---- assignToRoute(): agrupación simple en ruta ----

test('assignToRoute() agrupa la programación en una ruta de la MISMA organización, con stop_sequence autoincremental', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequestA, $itemA] = tsAcceptedItemFixture($generator, $gestor, $branch);
    [$serviceRequestB, $itemB] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicleA = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnelA = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $vehicleB = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnelB = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $responseA = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequestA, $itemA, $vehicleA, $personnelA, $branch))->assertCreated();
    $responseB = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequestB, $itemB, $vehicleB, $personnelB, $branch))->assertCreated();

    $route = TransportRoute::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$responseA->json('transport_schedule.id')}/route", ['transport_route_id' => $route->id])
        ->assertOk()
        ->assertJsonPath('route_stop.stop_sequence', 1);

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$responseB->json('transport_schedule.id')}/route", ['transport_route_id' => $route->id])
        ->assertOk()
        ->assertJsonPath('route_stop.stop_sequence', 2);

    expect(TransportRouteStop::query()->where('transport_route_id', $route->id)->count())->toBe(2);
});

test('assignToRoute() rechaza una ruta que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherGestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $foreignRoute = TransportRoute::factory()->create(['organization_id' => $otherGestor->id]);

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$response->json('transport_schedule.id')}/route", ['transport_route_id' => $foreignRoute->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_route_id');
});

// ---- destination_branch_id / responsible_user_id: validación de pertenencia (hallazgo Medio) ----

test('store rechaza un destination_branch_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch, $foreignBranch);

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('destination_branch_id');

    expect(TransportSchedule::query()->count())->toBe(0);
});

test('store rechaza un responsible_user_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);
    $foreignResponsible = User::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['responsible_user_id'] = $foreignResponsible->id;

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('responsible_user_id');

    expect(TransportSchedule::query()->count())->toBe(0);
});

test('update() rechaza un destination_branch_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $foreignBranch = Branch::factory()->create(['organization_id' => $otherOrganization->id]);

    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['destination_branch_id' => $foreignBranch->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('destination_branch_id');
});

test('update() rechaza un responsible_user_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $foreignResponsible = User::factory()->create(['tenant_organization_id' => $otherOrganization->id]);

    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['responsible_user_id' => $foreignResponsible->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('responsible_user_id');
});

// ---- índice único parcial transport_schedule_items_active_unique (hallazgo Medio, condición de carrera) ----

/**
 * `resolveAndValidateItems()`/`itemAlreadyScheduled()` solo consulta
 * programaciones YA EXISTENTES en base de datos -- no detecta que el MISMO
 * `waste_service_request_item_id` aparezca dos veces dentro del propio
 * array `items` de un ÚNICO payload. Antes de la migración
 * `add_active_unique_index_to_transport_schedule_items_table`, esto insertaba
 * silenciosamente 2 filas duplicadas en `transport_schedule_items` -- el
 * mismo hueco que permitiría a 2 requests concurrentes duplicar la
 * asignación. Este test fuerza ese escenario de forma determinística
 * (secuencial, sin necesidad de hilos reales) y confirma que la violación
 * del índice se traduce a un 422 legible, no a un 500.
 */
test('store rechaza (422) un mismo waste_service_request_item_id duplicado dentro del mismo payload (índice único parcial)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['items'] = [
        ['waste_service_request_item_id' => $item->id, 'scheduled_quantity' => 30],
        ['waste_service_request_item_id' => $item->id, 'scheduled_quantity' => 20],
    ];

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    // La transacción completa se revierte -- ni la cabecera ni ningún ítem quedan huérfanos.
    expect(TransportSchedule::query()->count())->toBe(0);
    expect(TransportScheduleItem::query()->count())->toBe(0);
});

test('el índice único parcial permite reprogramar un ítem una vez que la programación previa llega a un estado FINAL', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.cancel'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $firstSchedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    $firstItem = TransportScheduleItem::query()->where('transport_schedule_id', $firstSchedule->id)->firstOrFail();
    expect($firstItem->is_active)->toBeTrue();

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$firstSchedule->id}/cancel")->assertOk();

    // La cancelación (estado FINAL `CANC`) apaga `is_active` en cascada --
    // ver TransportScheduleWorkflowService::transition() -- liberando el
    // slot del índice único parcial para el mismo ítem.
    expect($firstItem->fresh()->is_active)->toBeFalse();
    expect(TransportScheduleItem::query()->where('waste_service_request_item_id', $item->id)->where('is_active', true)->count())->toBe(0);
});

// ---- assistant_personnel_id: reconexión del modal de asignación del calendario (Conductor/Auxiliar/Vehículo) ----

/**
 * Columna nueva `assistant_personnel_id` (ver docblock de la migración
 * `add_assistant_personnel_id_to_transport_schedules_table`) -- cierra el
 * campo "Auxiliar" del modal de asignación de
 * `TransportScheduleCalendarScreen.tsx`, que nunca tuvo contraparte real en
 * el backend. Referencia la MISMA tabla `transport_personnel` que el
 * conductor.
 */
test('store crea la programación con assistant_personnel_id de la MISMA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['assistant_personnel_id'] = $assistant->id;

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertCreated();

    $response->assertJsonPath('transport_schedule.assistant_personnel_id', $assistant->id);

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    expect($schedule->assistant_personnel_id)->toBe($assistant->id);
});

/**
 * Regresión explícita: omitir `assistant_personnel_id` del payload sigue
 * funcionando exactamente igual que antes de esta columna -- confirma que la
 * columna es NULLABLE (sin RN que exija auxiliar obligatorio, ver docblock de
 * la migración) y que no se rompió el caso ya existente sin auxiliar.
 */
test('store sigue funcionando SIN assistant_personnel_id (omitido del payload, columna NULLABLE)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $response->assertJsonPath('transport_schedule.assistant_personnel_id', null);

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));
    expect($schedule->assistant_personnel_id)->toBeNull();
});

test('store rechaza un assistant_personnel_id que pertenece a OTRA organización', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $otherOrganization = Organization::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $foreignAssistant = TransportPersonnel::factory()->create(['organization_id' => $otherOrganization->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['assistant_personnel_id'] = $foreignAssistant->id;

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('assistant_personnel_id');

    expect(TransportSchedule::query()->count())->toBe(0);
});

test('update() asigna un assistant_personnel_id válido mientras el schedule está en BOR/PEND', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));

    // BOR -> asigna el auxiliar.
    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['assistant_personnel_id' => $assistant->id])
        ->assertOk()
        ->assertJsonPath('transport_schedule.assistant_personnel_id', $assistant->id);

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")->assertOk();

    $otherAssistant = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    // PEND -> sigue permitiendo reasignar el auxiliar.
    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['assistant_personnel_id' => $otherAssistant->id])
        ->assertOk()
        ->assertJsonPath('transport_schedule.assistant_personnel_id', $otherAssistant->id);

    expect($schedule->fresh()->assistant_personnel_id)->toBe($otherAssistant->id);
});

/**
 * Test de factory/columna: confirma que la migración deja
 * `assistant_personnel_id` NULLABLE a nivel de esquema -- crear una
 * `TransportSchedule` directamente vía factory (sin pasar por el
 * controller) sin especificar `assistant_personnel_id` no falla y persiste
 * `NULL`.
 */
test('la columna assistant_personnel_id es NULLABLE a nivel de esquema (factory sin especificarla)', function () {
    $schedule = TransportSchedule::factory()->create();

    expect($schedule->assistant_personnel_id)->toBeNull()
        ->and($schedule->fresh()->assistant_personnel_id)->toBeNull();
});

// ---- Conductor/auxiliar asignable: activo + vínculo ACTIVO con la organización ----
//
// Decisión del usuario (2026-10-12): al CREAR o EDITAR una programación no
// basta con que el conductor/auxiliar sea de la organización que programa
// (`transport_personnel.organization_id`) -- debe estar ACTIVO
// (`transport_personnel.is_active`) y su `Person` conservar un vínculo ACTIVO
// en `organization_contacts` con esa organización (mismo criterio que
// `TransportPersonnelController::assertPersonBelongsToOrganization()`, nunca
// la columna legacy `people.organization_id`). Las programaciones ya creadas
// no se tocan: `update()` solo valida el campo si viene Y cambia.

/**
 * Deja a `$personnel` en el estado no asignable pedido: `inactivo`
 * (`is_active=false`) o `desvinculado` (vínculo `organization_contacts`
 * revocado, con `people.organization_id` legacy todavía apuntando a la
 * organización -- esa columna NO debe contar como pertenencia).
 */
function tsMakePersonnelUnassignable(TransportPersonnel $personnel, string $reason): TransportPersonnel
{
    if ($reason === 'inactivo') {
        $personnel->forceFill(['is_active' => false])->save();

        return $personnel;
    }

    OrganizationContact::query()
        ->where('contact_id', $personnel->person_id)
        ->where('organization_id', $personnel->organization_id)
        ->update(['is_active' => false]);

    $personnel->person->forceFill(['organization_id' => $personnel->organization_id])->save();

    return $personnel;
}

dataset('motivos por los que un conductor/auxiliar no es asignable', [
    'inactivo' => ['inactivo', 'está inactivo'],
    'vínculo revocado' => ['desvinculado', 'ya no está vinculado'],
]);

test('store rechaza (422) un conductor que no es asignable', function (string $reason, string $messageFragment) {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = tsMakePersonnelUnassignable(TransportPersonnel::factory()->create(['organization_id' => $gestor->id]), $reason);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_personnel_id');

    expect($response->json('errors.transport_personnel_id.0'))->toContain('conductor')->toContain($messageFragment)
        ->and(TransportSchedule::query()->count())->toBe(0);
})->with('motivos por los que un conductor/auxiliar no es asignable');

test('store rechaza (422) un auxiliar que no es asignable (mismas reglas que el conductor)', function (string $reason, string $messageFragment) {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $assistant = tsMakePersonnelUnassignable(TransportPersonnel::factory()->create(['organization_id' => $gestor->id]), $reason);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['assistant_personnel_id'] = $assistant->id;

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('assistant_personnel_id')
        ->assertJsonMissingValidationErrors('transport_personnel_id');

    expect($response->json('errors.assistant_personnel_id.0'))->toContain('auxiliar')->toContain($messageFragment)
        ->and(TransportSchedule::query()->count())->toBe(0);
})->with('motivos por los que un conductor/auxiliar no es asignable');

test('store acepta conductor y auxiliar activos con vínculo ACTIVO en organization_contacts (sin depender de people.organization_id)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    foreach ([$personnel, $assistant] as $member) {
        expect($member->is_active)->toBeTrue()
            ->and($member->person->organization_id)->toBeNull()
            ->and($member->person->organizationLinks()->where('organization_id', $gestor->id)->where('is_active', true)->exists())->toBeTrue();
    }

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['assistant_personnel_id'] = $assistant->id;

    $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)
        ->assertCreated()
        ->assertJsonPath('transport_schedule.transport_personnel_id', $personnel->id)
        ->assertJsonPath('transport_schedule.assistant_personnel_id', $assistant->id);
});

test('update() de OTRO campo no falla aunque el conductor y el auxiliar ya asignados hayan quedado no asignables después', function (string $reason) {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['assistant_personnel_id'] = $assistant->id;

    $schedule = TransportSchedule::query()->findOrFail(
        $this->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)->assertCreated()->json('transport_schedule.id'),
    );

    // Ambos quedan no asignables DESPUÉS de programar.
    tsMakePersonnelUnassignable($personnel, $reason);
    tsMakePersonnelUnassignable($assistant, $reason);

    // Editar otro campo: el request ni menciona al personal.
    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['priority' => 'URGENT'])
        ->assertOk()
        ->assertJsonPath('transport_schedule.priority', 'URGENT');

    // Un formulario que reenvía la cabecera completa con los MISMOS ids
    // guardados tampoco falla -- el campo viene, pero no cambia.
    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", [
        'priority' => 'LOW',
        'transport_personnel_id' => $personnel->id,
        'assistant_personnel_id' => $assistant->id,
    ])->assertOk()->assertJsonPath('transport_schedule.priority', 'LOW');

    expect($schedule->fresh()->transport_personnel_id)->toBe($personnel->id)
        ->and($schedule->fresh()->assistant_personnel_id)->toBe($assistant->id);
})->with(['inactivo', 'desvinculado']);

test('update() rechaza (422) CAMBIAR el conductor o el auxiliar a uno que no es asignable', function (string $reason, string $messageFragment) {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $schedule = TransportSchedule::query()->findOrFail(
        $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
            ->assertCreated()->json('transport_schedule.id'),
    );

    $unassignable = tsMakePersonnelUnassignable(TransportPersonnel::factory()->create(['organization_id' => $gestor->id]), $reason);

    $driverResponse = $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['transport_personnel_id' => $unassignable->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_personnel_id');

    $assistantResponse = $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['assistant_personnel_id' => $unassignable->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('assistant_personnel_id');

    expect($driverResponse->json('errors.transport_personnel_id.0'))->toContain('conductor')->toContain($messageFragment)
        ->and($assistantResponse->json('errors.assistant_personnel_id.0'))->toContain('auxiliar')->toContain($messageFragment)
        ->and($schedule->fresh()->transport_personnel_id)->toBe($personnel->id)
        ->and($schedule->fresh()->assistant_personnel_id)->toBeNull();
})->with('motivos por los que un conductor/auxiliar no es asignable');

// ---- confirm() revalida conductor y auxiliar ANTES de transicionar ----
//
// Decisión del usuario (2026-10-12): `update()` no toca las programaciones ya
// creadas, pero CONFIRMAR sí es el punto de control -- una programación cuyo
// conductor o auxiliar quedó inactivo, desvinculado o eliminado después de
// crearla no se puede confirmar hasta reasignarlo. Nada a medias: ni
// transición, ni `WorkflowLog`, ni la `unload_requests` automática (D-PRG-13).

/**
 * Programación en PEND (store->submit) con conductor y auxiliar válidos.
 *
 * @return array{0: TransportSchedule, 1: User, 2: TransportPersonnel, 3: TransportPersonnel, 4: Organization}
 */
function tsSubmittedScheduleWithAssistantFixture(): array
{
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);
    $actor = tsActor(['transport_schedules.create', 'transport_schedules.update'], $gestor->id);

    $payload = tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch);
    $payload['assistant_personnel_id'] = $assistant->id;

    $schedule = TransportSchedule::query()->findOrFail(
        test()->actingAs($actor)->postJson('/api/admin/transport-schedules', $payload)->assertCreated()->json('transport_schedule.id'),
    );

    test()->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")->assertOk();

    return [$schedule->fresh(), $actor, $personnel, $assistant, $gestor];
}

test('confirm() rechaza (422) sin transicionar ni crear la solicitud de descargue cuando el conductor o el auxiliar dejó de ser asignable; tras reasignarlo confirma', function (string $reason, string $field) {
    [$schedule, $actor, $personnel, $assistant, $gestor] = tsSubmittedScheduleWithAssistantFixture();

    $affected = $field === 'assistant_personnel_id' ? $assistant : $personnel;
    $label = $field === 'assistant_personnel_id' ? 'auxiliar' : 'conductor';

    if ($reason === 'eliminado') {
        $affected->delete();
    } else {
        tsMakePersonnelUnassignable($affected, $reason);
    }

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $response = $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect($response->json("errors.{$field}.0"))->toContain($label)->toContain('reasignarse')
        ->and(array_keys($response->json('errors')))->toBe([$field]);

    // Nada a medias: sigue en PEND, sin logs de PROG/CONF y sin unload_request.
    expect($schedule->fresh()->transportStatus->code)->toBe('PEND')
        ->and(WorkflowLog::query()->where('process_type', 'TRANSPORT_SCHEDULE')->where('process_id', $schedule->id)->whereIn('new_status', ['PROG', 'CONF'])->exists())->toBeFalse()
        ->and(UnloadRequest::query()->where('transport_schedule_id', $schedule->id)->exists())->toBeFalse();

    // Reasignar (PEND todavía es editable) destraba la confirmación.
    $replacement = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", [$field => $replacement->id])->assertOk();

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CONF');

    expect(UnloadRequest::query()->where('transport_schedule_id', $schedule->id)->count())->toBe(1);
})->with(['inactivo', 'desvinculado', 'eliminado'])->with(['transport_personnel_id', 'assistant_personnel_id']);

test('confirm() desde PROG también revalida: con el conductor inactivo responde 422 y la programación sigue en PROG', function () {
    [$schedule, $actor, $personnel] = tsSubmittedScheduleWithAssistantFixture();

    $schedule->forceFill(['transport_status_id' => TransportStatus::query()->where('code', 'PROG')->value('id')])->save();
    tsMakePersonnelUnassignable($personnel, 'inactivo');

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('transport_personnel_id');

    expect($schedule->fresh()->transportStatus->code)->toBe('PROG')
        ->and(UnloadRequest::query()->where('transport_schedule_id', $schedule->id)->exists())->toBeFalse();
});

test('confirm() con conductor y auxiliar válidos sigue funcionando y crea la solicitud de descargue', function () {
    [$schedule, $actor, $personnel] = tsSubmittedScheduleWithAssistantFixture();

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CONF')
        ->assertJsonPath('unload_request.transport_personnel_id', $personnel->id);
});

// ---- Spec 014 (US6, T070, aclaraciones 30, 34 y 36) ----
// La programación suelta no se confirma sin la cuenta activa (ligada a su
// ficha, de la misma persona, con el rol Conductor/Auxiliar) de su conductor
// y de su auxiliar, si lo tiene. Misma respuesta que el recorrido (T066).

test('T070 (aclaración 34): confirm() sin la cuenta del conductor o del auxiliar -> 422 CREW_ACCOUNT_REQUIRED con quién falta; nada cambia', function (string $missing) {
    [$schedule, $actor, $personnel, $assistant] = tsSubmittedScheduleWithAssistantFixture();
    CollectionRouteScenario::crewAccount($missing === 'CONDUCTOR' ? $assistant : $personnel);
    $affected = $missing === 'CONDUCTOR' ? $personnel : $assistant;

    $response = $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED')
        ->assertJsonValidationErrors('crew');

    expect($response->json('missing_crew'))->toBe([[
        'role' => $missing,
        'transport_personnel_id' => $affected->id,
        'name' => $affected->person->full_name,
    ]])
        ->and($schedule->fresh()->transportStatus->code)->toBe('PEND')
        ->and(WorkflowLog::query()->where('process_type', 'TRANSPORT_SCHEDULE')->where('process_id', $schedule->id)->whereIn('new_status', ['PROG', 'CONF'])->exists())->toBeFalse()
        ->and(UnloadRequest::query()->where('transport_schedule_id', $schedule->id)->exists())->toBeFalse();

    CollectionRouteScenario::crewAccount($affected);

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()->assertJsonPath('transport_schedule.transport_status.code', 'CONF');
})->with(['CONDUCTOR', 'AUXILIAR']);

test('T070 (aclaración 36): una cuenta pendiente de activar no cuenta; sin auxiliar solo se exige la del conductor', function () {
    [$schedule, $actor, $personnel] = tsSubmittedScheduleWithAssistantFixture();
    $schedule->forceFill(['assistant_personnel_id' => null])->save();
    $driverUser = CollectionRouteScenario::crewAccount($personnel);
    $driverUser->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'PENDING_ACTIVATION'], ['name' => 'Pendiente de activación'])->id])->save();

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'CREW_ACCOUNT_REQUIRED')
        ->assertJsonCount(1, 'missing_crew')
        ->assertJsonPath('missing_crew.0.role', 'CONDUCTOR');

    $driverUser->forceFill(['user_status_id' => UserStatus::query()->firstOrCreate(['code' => 'ACTIVE'], ['name' => 'Activo'])->id])->save();

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()->assertJsonPath('transport_schedule.transport_status.code', 'CONF');
});

test('submit() NO revalida al personal: una programación en Borrador con conductor inactivo se envía igual', function () {
    [$schedule, $actor, $personnel] = tsSubmittedScheduleWithAssistantFixture();

    $schedule->forceFill(['transport_status_id' => TransportStatus::query()->where('code', 'BOR')->value('id')])->save();
    tsMakePersonnelUnassignable($personnel, 'inactivo');

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'PEND');
});

// ---- LOGÍSTICA real (RolePermissionSeeder de producción, SIN ADMINISTRADOR) ----

/**
 * Hallazgo Alto (revisión de seguridad Programación/Dispatch, 2026-07-19,
 * decisión confirmada por el usuario): antes de este lote,
 * `RolePermissionSeeder` NUNCA asignaba `transport_schedules.*` al rol de
 * sistema `LOGÍSTICA` -- un usuario con SOLO ese rol (sin `ADMINISTRADOR`)
 * quedaba bloqueado en TODO el ciclo de `TransportScheduleController`, pese
 * a que `TransportScheduleWorkflowSeeder` YA lo autorizaba como actor de
 * workflow. Este test confirma el ciclo COMPLETO store()->submit()->
 * confirm()->cancel() con un actor sembrado EXCLUSIVAMENTE vía los seeders
 * reales de producción (`RoleSeeder`+`PermissionSeeder`+`RolePermissionSeeder`,
 * ya corridos en el `beforeEach`), sin ningún atajo de fixture.
 */
test('un actor con SOLO el rol LOGÍSTICA real (sembrado por RolePermissionSeeder de producción) completa store->submit->confirm->cancel', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [$serviceRequest, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $vehicle = Vehicle::factory()->create(['organization_id' => $gestor->id]);
    $personnel = TransportPersonnel::factory()->create(['organization_id' => $gestor->id]);

    // Actor SOLO con el rol LOGÍSTICA real -- SIN ADMINISTRADOR, sin
    // permisos fabricados a mano.
    $actor = tsActor(['transport_schedules.create'], $gestor->id);

    expect($actor->hasRole('LOGÍSTICA'))->toBeTrue()
        ->and($actor->hasRole('ADMINISTRADOR'))->toBeFalse();

    $response = $this->actingAs($actor)->postJson('/api/admin/transport-schedules', tsStorePayload($serviceRequest, $item, $vehicle, $personnel, $branch))
        ->assertCreated();

    $schedule = TransportSchedule::query()->findOrFail($response->json('transport_schedule.id'));

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'PEND');

    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CONF');

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/cancel")
        ->assertOk()
        ->assertJsonPath('transport_schedule.transport_status.code', 'CANC');
});

// ---- Vista "Programación por Localidad": index() filtros date/locality_id + localitySummary() ----

/**
 * Regresión de timezone explícita (el riesgo de correctitud más alto de
 * este lote): 23:30 hora Bogotá del 15 de marzo == 04:30 UTC del 16 de
 * marzo (Bogotá es UTC-5 fijo, sin horario de verano). Filtrar por
 * `date=2026-03-15` (día calendario en Bogotá) DEBE incluir esta
 * programación; filtrar por `date=2026-03-16` (el día en que cae en UTC)
 * NO debe incluirla -- si `bogotaDayRangeUtc()` comparara sin convertir a
 * UTC explícitamente, este test fallaría al revés.
 */
test('index() filtra por date usando el día calendario en America/Bogota (23:30 Bogota = 04:30 UTC del día siguiente)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $locality = Locality::factory()->create();
    $branch = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $locality->id]);
    $destination = Branch::factory()->create(['organization_id' => $gestor->id]);
    [, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);

    $scheduledAt = Carbon::parse('2026-03-15 23:30:00', 'America/Bogota');
    $schedule = tsCreateSchedule($gestor, $branch, $destination, $item, $scheduledAt);

    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $sameDay = $this->actingAs($actor)->getJson('/api/admin/transport-schedules?date=2026-03-15')->assertOk();
    expect(collect($sameDay->json('data'))->pluck('id'))->toContain($schedule->id);

    $nextDayUtc = $this->actingAs($actor)->getJson('/api/admin/transport-schedules?date=2026-03-16')->assertOk();
    expect(collect($nextDayUtc->json('data'))->pluck('id'))->not->toContain($schedule->id);
});

test('index() filtra por locality_id vía la localidad de la sede de origen (source_branch_id -> locality_id)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $localityA = Locality::factory()->create();
    $localityB = Locality::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $localityA->id]);
    $branchB = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $localityB->id]);
    $destination = Branch::factory()->create(['organization_id' => $gestor->id]);

    [, $itemA] = tsAcceptedItemFixture($generator, $gestor, $branchA);
    [, $itemB] = tsAcceptedItemFixture($generator, $gestor, $branchB);

    $scheduleA = tsCreateSchedule($gestor, $branchA, $destination, $itemA, now());
    $scheduleB = tsCreateSchedule($gestor, $branchB, $destination, $itemB, now());

    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $response = $this->actingAs($actor)->getJson("/api/admin/transport-schedules?locality_id={$localityA->id}")->assertOk();
    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($scheduleA->id)->not->toContain($scheduleB->id);
});

test('index() combina date + locality_id (intersección, no unión)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $localityA = Locality::factory()->create();
    $localityB = Locality::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $localityA->id]);
    $branchB = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $localityB->id]);
    $destination = Branch::factory()->create(['organization_id' => $gestor->id]);

    [, $itemMatch] = tsAcceptedItemFixture($generator, $gestor, $branchA);
    [, $itemWrongLocality] = tsAcceptedItemFixture($generator, $gestor, $branchB);
    [, $itemWrongDate] = tsAcceptedItemFixture($generator, $gestor, $branchA);

    $targetDate = Carbon::parse('2026-05-10 09:00:00', 'America/Bogota');
    $otherDate = Carbon::parse('2026-05-11 09:00:00', 'America/Bogota');

    $match = tsCreateSchedule($gestor, $branchA, $destination, $itemMatch, $targetDate);
    $wrongLocality = tsCreateSchedule($gestor, $branchB, $destination, $itemWrongLocality, $targetDate);
    $wrongDate = tsCreateSchedule($gestor, $branchA, $destination, $itemWrongDate, $otherDate);

    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/transport-schedules?date=2026-05-10&locality_id={$localityA->id}")
        ->assertOk();

    $ids = collect($response->json('data'))->pluck('id');

    expect($ids)->toContain($match->id)
        ->not->toContain($wrongLocality->id)
        ->not->toContain($wrongDate->id);
});

test('index() con locality_id retorna vacío sin error cuando la sede de origen no tiene locality_id (p. ej. Medellín/Cali)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branchWithoutLocality = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => null]);
    $destination = Branch::factory()->create(['organization_id' => $gestor->id]);
    [, $item] = tsAcceptedItemFixture($generator, $gestor, $branchWithoutLocality);

    tsCreateSchedule($gestor, $branchWithoutLocality, $destination, $item, now());

    $unrelatedLocality = Locality::factory()->create();
    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $response = $this->actingAs($actor)
        ->getJson("/api/admin/transport-schedules?locality_id={$unrelatedLocality->id}")
        ->assertOk();

    expect($response->json('total'))->toBe(0);
});

test('index() con date/locality_id preserva el aislamiento tenant-vs-platform-staff', function () {
    $generatorA = tsGeneratorOrganization();
    $gestorA = tsGestorOrganization();
    $locality = Locality::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $generatorA->id, 'locality_id' => $locality->id]);
    $destinationA = Branch::factory()->create(['organization_id' => $gestorA->id]);
    [, $itemA] = tsAcceptedItemFixture($generatorA, $gestorA, $branchA);

    $generatorB = tsGeneratorOrganization();
    $gestorB = tsGestorOrganization();
    $branchB = Branch::factory()->create(['organization_id' => $generatorB->id, 'locality_id' => $locality->id]);
    $destinationB = Branch::factory()->create(['organization_id' => $gestorB->id]);
    [, $itemB] = tsAcceptedItemFixture($generatorB, $gestorB, $branchB);

    $date = Carbon::parse('2026-05-10 09:00:00', 'America/Bogota');
    $scheduleA = tsCreateSchedule($gestorA, $branchA, $destinationA, $itemA, $date);
    tsCreateSchedule($gestorB, $branchB, $destinationB, $itemB, $date);

    $actorA = tsActor(['transport_schedules.read'], $gestorA->id);

    $response = $this->actingAs($actorA)
        ->getJson("/api/admin/transport-schedules?date=2026-05-10&locality_id={$locality->id}")
        ->assertOk();

    expect($response->json('total'))->toBe(1)
        ->and(collect($response->json('data'))->pluck('id'))->toContain($scheduleA->id);
});

// ---- localitySummary(): conteo agrupado por locality_id ----

test('localitySummary() agrupa conteos por locality_id para la fecha dada (incluye CANC/FIN)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $localityA = Locality::factory()->create();
    $localityB = Locality::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $localityA->id]);
    $branchB = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => $localityB->id]);
    $destination = Branch::factory()->create(['organization_id' => $gestor->id]);

    [, $item1] = tsAcceptedItemFixture($generator, $gestor, $branchA);
    [, $item2] = tsAcceptedItemFixture($generator, $gestor, $branchA);
    [, $item3] = tsAcceptedItemFixture($generator, $gestor, $branchB);

    $date = Carbon::parse('2026-05-10 10:00:00', 'America/Bogota');
    tsCreateSchedule($gestor, $branchA, $destination, $item1, $date);
    tsCreateSchedule($gestor, $branchA, $destination, $item2, $date, 'CANC');
    tsCreateSchedule($gestor, $branchB, $destination, $item3, $date);

    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/transport-schedules/locality-summary?date=2026-05-10')
        ->assertOk();

    $data = collect($response->json('data'))->keyBy('locality_id');

    expect($data[$localityA->id]['count'])->toBe(2)
        ->and($data[$localityB->id]['count'])->toBe(1);
});

test('localitySummary() respeta el aislamiento tenant; platform staff ve todas y puede filtrar por organization_id', function () {
    $generatorA = tsGeneratorOrganization();
    $gestorA = tsGestorOrganization();
    $locality = Locality::factory()->create();
    $branchA = Branch::factory()->create(['organization_id' => $generatorA->id, 'locality_id' => $locality->id]);
    $destinationA = Branch::factory()->create(['organization_id' => $gestorA->id]);
    [, $itemA] = tsAcceptedItemFixture($generatorA, $gestorA, $branchA);

    $generatorB = tsGeneratorOrganization();
    $gestorB = tsGestorOrganization();
    $branchB = Branch::factory()->create(['organization_id' => $generatorB->id, 'locality_id' => $locality->id]);
    $destinationB = Branch::factory()->create(['organization_id' => $gestorB->id]);
    [, $itemB] = tsAcceptedItemFixture($generatorB, $gestorB, $branchB);

    $date = Carbon::parse('2026-05-10 10:00:00', 'America/Bogota');
    tsCreateSchedule($gestorA, $branchA, $destinationA, $itemA, $date);
    tsCreateSchedule($gestorB, $branchB, $destinationB, $itemB, $date);

    $actorA = tsActor(['transport_schedules.read'], $gestorA->id);
    $onlyA = $this->actingAs($actorA)->getJson('/api/admin/transport-schedules/locality-summary?date=2026-05-10')->assertOk();
    expect(collect($onlyA->json('data'))->keyBy('locality_id')[$locality->id]['count'])->toBe(1);

    $platformActor = tsPlatformStaffActor(['transport_schedules.read']);
    $allView = $this->actingAs($platformActor)->getJson('/api/admin/transport-schedules/locality-summary?date=2026-05-10')->assertOk();
    expect(collect($allView->json('data'))->keyBy('locality_id')[$locality->id]['count'])->toBe(2);

    $filteredView = $this->actingAs($platformActor)
        ->getJson("/api/admin/transport-schedules/locality-summary?date=2026-05-10&organization_id={$gestorA->id}")
        ->assertOk();
    expect(collect($filteredView->json('data'))->keyBy('locality_id')[$locality->id]['count'])->toBe(1);
});

test('localitySummary() rechaza (403) sin el permiso transport_schedules.read', function () {
    $actor = tsActor();

    $this->actingAs($actor)
        ->getJson('/api/admin/transport-schedules/locality-summary?date=2026-05-10')
        ->assertForbidden();
});

test('localitySummary() exige date en formato Y-m-d (422 sin date o con formato inválido)', function () {
    $gestor = tsGestorOrganization();
    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $this->actingAs($actor)
        ->getJson('/api/admin/transport-schedules/locality-summary')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date');

    $this->actingAs($actor)
        ->getJson('/api/admin/transport-schedules/locality-summary?date=15-03-2026')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('date');
});

test('localitySummary() ignora programaciones cuya sede de origen no tiene locality_id (no contamina el resumen)', function () {
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branchWithoutLocality = Branch::factory()->create(['organization_id' => $generator->id, 'locality_id' => null]);
    $destination = Branch::factory()->create(['organization_id' => $gestor->id]);
    [, $item] = tsAcceptedItemFixture($generator, $gestor, $branchWithoutLocality);

    $date = Carbon::parse('2026-05-10 10:00:00', 'America/Bogota');
    tsCreateSchedule($gestor, $branchWithoutLocality, $destination, $item, $date);

    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/transport-schedules/locality-summary?date=2026-05-10')
        ->assertOk();

    expect($response->json('data'))->toBe([]);
});

/**
 * Verificación explícita de orden de rutas (D-PRG, ver `routes/api.php`):
 * `GET transport-schedules/locality-summary` debe resolver a
 * `localitySummary()`, NO ser capturada por el route-model-binding de
 * `GET transport-schedules/{schedule}` -- si lo fuera, Laravel intentaría
 * resolver un `TransportSchedule` con id/uuid literal `"locality-summary"`
 * y esta respuesta sería un 404 (`ModelNotFoundException`) o un 500, nunca
 * un 200 con la forma `{"data": [...]}`.
 */
test('GET transport-schedules/locality-summary no es capturada por el route-model-binding de {schedule}', function () {
    $gestor = tsGestorOrganization();
    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $response = $this->actingAs($actor)
        ->getJson('/api/admin/transport-schedules/locality-summary?date=2026-05-10')
        ->assertOk();

    expect($response->json())->toHaveKey('data');
});

// ---- Spec 012 (FR-033, research R1 "Guardas en pantallas viejas", T053) ----

/** Programación que es la recolección de un recorrido (TRIP) del planificador. */
function tsCollectionRouteSchedule(): array
{
    $generator = tsGeneratorOrganization();
    $gestor = tsGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $schedule = tsCreateSchedule($gestor, $branch, Branch::factory()->create(['organization_id' => $gestor->id]), $item, Carbon::now()->addDay(), 'PEND');

    $route = TransportRoute::factory()->trip()->create(['organization_id' => $gestor->id]);
    TransportRouteStop::factory()->pickup()->create(['transport_route_id' => $route->id, 'transport_schedule_id' => $schedule->id, 'stop_sequence' => 1]);

    return [$schedule, $route, tsActor(['transport_schedules.update'], $gestor->id), $gestor];
}

test('spec 012 FR-033: update, submit, confirm, cancel y route sobre una recolección de recorrido -> 422 (se gestiona desde el planificador)', function () {
    [$schedule, , $actor, $gestor] = tsCollectionRouteSchedule();
    $group = TransportRoute::factory()->create(['organization_id' => $gestor->id]);

    $this->actingAs($actor)->putJson("/api/admin/transport-schedules/{$schedule->id}", ['observations' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('transport_schedule');
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/submit")->assertUnprocessable()->assertJsonValidationErrors('transport_schedule');
    linkScheduleCrewAccounts($schedule); // Spec 014 (T070, aclaración 34)
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/confirm")->assertUnprocessable()->assertJsonValidationErrors('transport_schedule');
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/cancel")->assertUnprocessable()->assertJsonValidationErrors('transport_schedule');
    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$schedule->id}/route", ['transport_route_id' => $group->id])->assertUnprocessable()->assertJsonValidationErrors('transport_schedule');

    expect($schedule->fresh()->transportStatus->code)->toBe('PEND')
        ->and(UnloadRequest::query()->count())->toBe(0);
});

test('spec 012 FR-033: assignToRoute rechaza una ruta TRIP del planificador', function () {
    [, $route, $actor, $gestor] = tsCollectionRouteSchedule();
    $generator = tsGeneratorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    [, $item] = tsAcceptedItemFixture($generator, $gestor, $branch);
    $loose = tsCreateSchedule($gestor, $branch, Branch::factory()->create(['organization_id' => $gestor->id]), $item, Carbon::now()->addDay());

    $this->actingAs($actor)->postJson("/api/admin/transport-schedules/{$loose->id}/route", ['transport_route_id' => $route->id])
        ->assertUnprocessable()->assertJsonValidationErrors('transport_route_id');
});

test('spec 012 FR-033: GET /transport-schedules/{id} trae collection_route', function () {
    [$schedule, $route, $actor] = tsCollectionRouteSchedule();

    $this->actingAs($actor)->getJson("/api/admin/transport-schedules/{$schedule->id}")
        ->assertOk()
        ->assertJsonPath('transport_schedule.collection_route', ['id' => $route->id, 'route_code' => $route->route_code]);

    [$loose] = [tsCreateSchedule(Organization::query()->find($schedule->organization_id), $schedule->sourceBranch, $schedule->destinationBranch, WasteServiceRequestItem::query()->firstOrFail(), Carbon::now()->addDay())];
    $this->actingAs($actor)->getJson("/api/admin/transport-schedules/{$loose->id}")->assertOk()->assertJsonPath('transport_schedule.collection_route', null);
});

test('spec 012 FR-033: GET /transport-schedules marca collection_route por fila y filtra con in_collection_route', function () {
    [$schedule, $route, , $gestor] = tsCollectionRouteSchedule();
    $loose = tsCreateSchedule($gestor, $schedule->sourceBranch, $schedule->destinationBranch, WasteServiceRequestItem::query()->firstOrFail(), Carbon::now()->addDay());
    $group = TransportRoute::factory()->create(['organization_id' => $gestor->id]);
    $grouped = tsCreateSchedule($gestor, $schedule->sourceBranch, $schedule->destinationBranch, WasteServiceRequestItem::query()->firstOrFail(), Carbon::now()->addDay());
    TransportRouteStop::factory()->create(['transport_route_id' => $group->id, 'transport_schedule_id' => $grouped->id, 'stop_sequence' => 1]);
    $actor = tsActor(['transport_schedules.read'], $gestor->id);

    $rows = collect($this->actingAs($actor)->getJson('/api/admin/transport-schedules')->assertOk()->json('data'))->keyBy('id');
    expect($rows)->toHaveCount(3)
        ->and($rows[$schedule->id]['collection_route'])->toBe(['id' => $route->id, 'route_code' => $route->route_code])
        ->and($rows[$loose->id]['collection_route'])->toBeNull()
        ->and($rows[$grouped->id]['collection_route'])->toBeNull();

    $outside = collect($this->actingAs($actor)->getJson('/api/admin/transport-schedules?in_collection_route=0')->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
    expect($outside)->toBe(collect([$loose->id, $grouped->id])->sort()->values()->all());

    $inside = $this->actingAs($actor)->getJson('/api/admin/transport-schedules?in_collection_route=1')->assertOk()->json('data');
    expect(collect($inside)->pluck('id')->all())->toBe([$schedule->id]);

    $this->actingAs($actor)->getJson('/api/admin/transport-schedules?in_collection_route=x')->assertUnprocessable()->assertJsonValidationErrors('in_collection_route');
});
