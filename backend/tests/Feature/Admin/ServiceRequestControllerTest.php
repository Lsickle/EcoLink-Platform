<?php

use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\BusinessRole;
use App\Models\CancellationReason;
use App\Models\CarteraStatus;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationCarteraStatus;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Models\WorkflowLog;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\CancellationReasonSeeder;
use Database\Seeders\CarteraStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceItemStatusSeeder;
use Database\Seeders\ServiceRequestWorkflowSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Illuminate\Support\Facades\Notification;

// Fase 1b del Módulo Solicitudes de Servicio (D-S01/D-S02/D-S04/D-S06/D-S09/
// D-S12/D-S25/D-S27) -- controller + ServiceRequestApprovalService.
// RespelStatusSeeder se necesita porque WasteTreatmentApproval::technical_status/
// commercial_status son atributos virtuales que resuelven `respel_statuses`
// (ver docblock del modelo).
beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(ServiceStatusSeeder::class);
    $this->seed(ServiceItemStatusSeeder::class);
    $this->seed(CancellationReasonSeeder::class);
    $this->seed(CarteraStatusSeeder::class);
    $this->seed(ServiceRequestWorkflowSeeder::class);
});

function srActor(array $codes = [], ?int $tenantOrganizationId = null): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $tenantOrganizationId]);

    if ($codes !== []) {
        $role = Role::factory()->create();

        foreach ($codes as $code) {
            $permission = Permission::query()->firstOrCreate(['code' => $code], [
                'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1] ?? $code,
                'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
            ]);
            RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
        }

        UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);
    }

    return $actor;
}

function srPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return srActor($codes, $platform->id);
}

/**
 * Organización con business_role GENERATOR REAL (el mismo sembrado por
 * BusinessRoleSeeder/consumido por ServiceRequestWorkflowSeeder) -- NO un
 * business_role ad-hoc de factory, porque las transiciones de workflow
 * (DRAFT->SUBMITTED, CANCELLED) están autorizadas exactamente contra ESE id.
 */
function srGeneratorOrganization(): Organization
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
 * Mismo criterio que srGeneratorOrganization(), business_role GESTOR real.
 */
function srGestorOrganization(): Organization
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
 * Residuo del Generador + aprobación VIABLE (ambos ejes APPROVED) de un
 * Gestor concreto -- building block reutilizado por casi todos los tests.
 *
 * Crea además la relación comercial Generador->Gestor: desde el destinatario
 * único (2026-08-18) `store()` exige que la contraparte elegida tenga vínculo
 * ACTIVO con el Generador, y sin él ningún test podría crear una solicitud.
 */
function srViableItemFixture(Organization $generator, Organization $gestor): array
{
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    srLinkGeneratorTo($generator, $gestor);

    return [$waste, $approval];
}

/**
 * Relación comercial ACTIVA Generador->Gestor, idempotente (varios fixtures
 * pueden pedir el mismo par dentro de un test).
 */
function srLinkGeneratorTo(Organization $generator, Organization $gestor): void
{
    GeneratorGestorRelationship::query()->firstOrCreate([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
    ]);
}

function srItemPayload(Waste $waste, ?WasteTreatmentApproval $approval = null): array
{
    return [
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval?->id,
        'estimated_quantity' => 50,
        'measurement_unit_id' => MeasurementUnit::factory()->create()->id,
    ];
}

// ---- store(): creación + validaciones anti-IDOR + cartera bilateral ----

test('store crea la cabecera en DRAFT + ítems, con item_status PENDING', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $actor = srActor(['service_requests.create'], $generator->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $response->assertJsonPath('service_request.organization_id', $generator->id)
        ->assertJsonPath('service_request.service_status.code', 'DRAFT')
        ->assertJsonPath('service_request.items.0.waste_treatment_approval_id', $approval->id)
        ->assertJsonPath('service_request.items.0.waste_id', $waste->id);

    $item = WasteServiceRequestItem::query()->where('waste_id', $waste->id)->firstOrFail();
    expect($item->itemStatus->code)->toBe('PENDING');
});

test('store rechaza un waste_id que NO pertenece a la organización actora (IDOR)', function () {
    $generator = srGeneratorOrganization();
    // Destinatario válido: sin él saltaría primero la validación de
    // contraparte y este test dejaría de ejercer el IDOR que le da nombre.
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);

    $otherOrganization = Organization::factory()->create();
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $otherOrganization->id]);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_id');
});

test('store rechaza un waste_treatment_approval_id que pertenece a OTRO residuo (IDOR de aprobación ajena)', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste] = srViableItemFixture($generator, $gestor);

    // Aprobación viable, pero de un residuo DISTINTO.
    [, $foreignApproval] = srViableItemFixture($generator, $gestor);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $foreignApproval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_treatment_approval_id');
});

// El eje COMERCIAL dejó de bloquear (2026-08-14): se resuelve fuera de la
// plataforma y no debe frenar el flujo. Este test antes exigía AMBOS ejes;
// ahora fija lo contrario -- con el eje técnico aprobado basta.
test('store ACEPTA una aprobación con el eje comercial sin resolver', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'technical_status' => 'APPROVED',
        'commercial_status' => 'DRAFT',
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();
});

test('store rechaza una aprobación con el eje TÉCNICO sin aprobar', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'technical_status' => 'PENDING',
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_treatment_approval_id');
});

// APROBADO es lo ÚNICO que habilita una Solicitud de Servicio: un residuo
// Clasificado, aunque ya tenga tratamiento asignado, todavía no sirve.
test('store rechaza un residuo que aún NO está Aprobado', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);
    $waste = Waste::factory()->create(['status' => Waste::STATUS_CLASSIFIED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'technical_status' => 'APPROVED',
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_id');
});

// Spec 011 (FR-014): en el flujo directo el destinatario ES el Gestor; el
// error se reporta en el destinatario, ya no en el ítem.
test('store rechaza cuando la cartera Generador<->Gestor está bloqueada (D-S04/D-S12)', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);

    $blockedStatus = CarteraStatus::query()->where('code', 'EN_COBRO')->firstOrFail();
    OrganizationCarteraStatus::query()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
        'cartera_status_id' => $blockedStatus->id,
        'is_active' => true,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('counterparty_organization_id');

    expect(WasteServiceRequest::query()->count())->toBe(0);
});

test('store permite crear cuando la cartera está en un estado que NO bloquea (ej. AL_DIA)', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);

    $okStatus = CarteraStatus::query()->where('code', 'AL_DIA')->firstOrFail();
    OrganizationCarteraStatus::query()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
        'cartera_status_id' => $okStatus->id,
        'is_active' => true,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();
});

test('store rechaza si la organización actora NO tiene la capacidad can_generate_waste', function () {
    $nonGenerator = Organization::factory()->create();
    // El 403 lo produce la Policy, antes de cualquier validación de cuerpo:
    // este destinatario solo existe para que el payload esté completo.
    $gestor = srGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $nonGenerator->id]);
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $nonGenerator->id]);

    $actor = srActor(['service_requests.create'], $nonGenerator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste)],
    ])->assertForbidden();
});

// ---- submit(): validación de campos completos + transición automática ----

// PREMISA CAMBIADA (2026-08-18). Este test creaba una solicitud con un ítem
// SIN aprobación y comprobaba que `submit()` la frenaba después. Eso ya no se
// puede montar: con destinatario único, la evaluación es lo que DICE a quién se
// atribuye el residuo, así que `store()` la exige de entrada.
//
// De paso cierra un callejón sin salida real: el ítem sin aprobación se
// aceptaba al crear, `submit()` lo rechazaba, y como `update()` no sincroniza
// ítems, esa solicitud no podía enviarse NUNCA. La validación de `submit()` se
// conserva como guarda de las solicitudes anteriores al cambio.
test('store exige la evaluación de tratamiento en cada ítem (antes se aceptaba y la solicitud quedaba imposible de enviar)', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [['waste_id' => $waste->id]],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_treatment_approval_id');

    expect(WasteServiceRequest::query()->where('organization_id', $generator->id)->exists())->toBeFalse();
});

test('submit con campos completos transiciona DIRECTO a UNDER_REVIEW (SUBMITTED->UNDER_REVIEW es automática)', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $serviceRequest = WasteServiceRequest::query()->where('organization_id', $generator->id)->firstOrFail();

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'UNDER_REVIEW');
});

// ---- approveItem()/rejectItem(): SOLO el Gestor dueño de ESE ítem ----

/**
 * Solicitud en UNDER_REVIEW con ítems de DOS Gestores distintos.
 *
 * Se monta directamente en base de datos (2026-08-18): por API ya no es
 * construible, porque el destinatario único prohíbe mezclar Gestores. Sigue
 * haciendo falta para probar D-S25 -- que solo el Gestor dueño de un ítem puede
 * evaluarlo -- sobre las solicitudes ANTERIORES al cambio, que sí podían
 * mezclarlos y son exactamente donde esa regla protege algo.
 */
function srSubmittedRequestWithTwoGestores(Organization $generator, Organization $gestorA, Organization $gestorB): WasteServiceRequest
{
    [$wasteA, $approvalA] = srViableItemFixture($generator, $gestorA);
    [$wasteB, $approvalB] = srViableItemFixture($generator, $gestorB);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $branch->id,
        'counterparty_organization_id' => null,
        'gestor_organization_id' => null,
    ]);

    // `service_status_id` no es fillable (ver docblock del modelo).
    $serviceRequest->forceFill([
        'service_status_id' => ServiceStatus::query()->where('code', 'UNDER_REVIEW')->value('id'),
    ])->save();

    foreach ([[$wasteA, $approvalA], [$wasteB, $approvalB]] as $index => [$waste, $approval]) {
        WasteServiceRequestItem::factory()->create([
            'service_request_id' => $serviceRequest->id,
            'item_sequence' => $index + 1,
            'waste_id' => $waste->id,
            'waste_treatment_approval_id' => $approval->id,
        ]);
    }

    return $serviceRequest->fresh();
}

/**
 * Spec 011: solicitud VIEJA (sin destinatario) en UNDER_REVIEW con un solo
 * Gestor -- decide la organización de la evaluación de sus ítems (R2).
 */
function srSubmittedLegacyRequestWithOneGestor(Organization $generator, Organization $gestor): WasteServiceRequest
{
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $branch->id,
        'counterparty_organization_id' => null,
        'gestor_organization_id' => null,
    ]);

    $serviceRequest->forceFill([
        'service_status_id' => ServiceStatus::query()->where('code', 'UNDER_REVIEW')->value('id'),
    ])->save();

    WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'item_sequence' => 1,
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
    ]);

    return $serviceRequest->fresh();
}

/**
 * Solicitud nueva DIRECTA (Generador -> Gestor) enviada por API, con
 * `$itemsCount` residuos. Devuelve [$serviceRequest, $generator, $gestor].
 */
function srDirectSubmittedRequest(int $itemsCount = 1): array
{
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $items = [];

    for ($index = 0; $index < $itemsCount; $index++) {
        [$waste, $approval] = srViableItemFixture($generator, $gestor);
        $items[] = srItemPayload($waste, $approval);
    }

    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = test()->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => $items,
    ])->assertCreated()->json('service_request.id');

    test()->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    return [WasteServiceRequest::query()->findOrFail($id), $generator, $gestor];
}

// D-S25 (aislamiento entre Gestores) reescrito a la decisión completa (spec
// 011): antes se probaba sobre `items/{item}/approve`, retirado.
test('spec 011 (D-S25): en una solicitud ANTERIOR, solo el Gestor de la evaluación decide; otro Gestor recibe 403', function () {
    $generator = srGeneratorOrganization();
    $gestorA = srGestorOrganization();
    $gestorB = srGestorOrganization();

    $serviceRequest = srSubmittedLegacyRequestWithOneGestor($generator, $gestorA);

    $foreignActor = srActor(['service_requests.evaluate', 'service_requests.read'], $gestorB->id);
    $this->actingAs($foreignActor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertForbidden();

    $ownActor = srActor(['service_requests.evaluate', 'service_requests.read'], $gestorA->id);
    $this->actingAs($ownActor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED')
        ->assertJsonPath('service_request.items.0.item_status.code', 'ACCEPTED');
});

test('spec 011 FR-002: reject exige reason (motivo de rechazo)', function () {
    [$serviceRequest, , $gestor] = srDirectSubmittedRequest();
    $actor = srActor(['service_requests.evaluate'], $gestor->id);

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject")
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", [
        'reason' => 'No cumple con la caracterización requerida.',
    ])->assertOk()->assertJsonPath('service_request.service_status.code', 'REJECTED');
});

// Reemplaza el "recálculo de cabecera" por ítem (D-S01): la decisión es una
// sola, sobre la solicitud completa.
test('spec 011 FR-005: aprobar una solicitud de 2 residuos la deja APPROVED con AMBOS ítems ACCEPTED', function () {
    [$serviceRequest, , $gestor] = srDirectSubmittedRequest(itemsCount: 2);

    $this->actingAs(srActor(['service_requests.evaluate'], $gestor->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('APPROVED')
        ->and($serviceRequest->items()->with('itemStatus')->get()->pluck('itemStatus.code')->unique()->all())->toBe(['ACCEPTED']);
});

test('spec 011 FR-006: rechazar una solicitud de 2 residuos la deja REJECTED de inmediato', function () {
    [$serviceRequest, , $gestor] = srDirectSubmittedRequest(itemsCount: 2);

    $this->actingAs(srActor(['service_requests.evaluate'], $gestor->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'Excede la capacidad autorizada.'])
        ->assertOk();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('REJECTED');
});

// ---- cancel(): motivo obligatorio ----

test('cancel exige cancellation_reason_id y transiciona a CANCELLED', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.cancel'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $serviceRequest = WasteServiceRequest::query()->where('organization_id', $generator->id)->firstOrFail();

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel")
        ->assertUnprocessable()->assertJsonValidationErrors('cancellation_reason_id');

    $reason = CancellationReason::query()->where('code', 'OTHER')->firstOrFail();

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => $reason->id,
        'cancellation_details' => 'El cliente desistió del servicio.',
    ])->assertOk()->assertJsonPath('service_request.service_status.code', 'CANCELLED');

    expect($serviceRequest->fresh()->cancelled_by)->toBe($actor->id);
});

// ---- index(): visibilidad NO simétrica ----

test('index: el Generador ve SUS solicitudes; el Gestor destinatario la ve desde que se envía (no en Borrador); un Gestor ajeno NO', function () {
    $generator = srGeneratorOrganization();
    $gestorA = srGestorOrganization();
    $gestorB = srGestorOrganization();

    [$waste, $approval] = srViableItemFixture($generator, $gestorA);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creator = srActor(['service_requests.create', 'service_requests.read', 'service_requests.update'], $generator->id);

    $response = $this->actingAs($creator)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestorA->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $serviceRequestId = $response->json('service_request.id');

    $generatorView = $this->actingAs($creator)->getJson('/api/admin/service-requests')->assertOk();
    expect(collect($generatorView->json('data'))->pluck('id'))->toContain($serviceRequestId);

    // Spec 011 (research R3): el destinatario no ve los Borradores.
    $gestorAActor = srActor(['service_requests.read'], $gestorA->id);
    expect(collect($this->actingAs($gestorAActor)->getJson('/api/admin/service-requests')->assertOk()->json('data'))->pluck('id'))
        ->not->toContain($serviceRequestId);

    $this->actingAs($creator)->postJson("/api/admin/service-requests/{$serviceRequestId}/submit")->assertOk();

    $gestorAView = $this->actingAs($gestorAActor)->getJson('/api/admin/service-requests')->assertOk();
    expect(collect($gestorAView->json('data'))->pluck('id'))->toContain($serviceRequestId);

    $gestorBActor = srActor(['service_requests.read'], $gestorB->id);
    $gestorBView = $this->actingAs($gestorBActor)->getJson('/api/admin/service-requests')->assertOk();
    expect(collect($gestorBView->json('data'))->pluck('id'))->not->toContain($serviceRequestId);
});

test('show: un Gestor SIN ítems asignados en la solicitud recibe 403 (IDOR)', function () {
    $generator = srGeneratorOrganization();
    $gestorA = srGestorOrganization();
    $gestorB = srGestorOrganization();

    [$waste, $approval] = srViableItemFixture($generator, $gestorA);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creator = srActor(['service_requests.create'], $generator->id);

    $response = $this->actingAs($creator)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestorA->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $serviceRequestId = $response->json('service_request.id');

    $unrelatedActor = srActor(['service_requests.read'], $gestorB->id);
    $this->actingAs($unrelatedActor)->getJson("/api/admin/service-requests/{$serviceRequestId}")->assertForbidden();
});

test('platform staff ve TODAS las solicitudes y puede filtrar por organization_id', function () {
    $generatorA = srGeneratorOrganization();
    $generatorB = srGeneratorOrganization();
    $gestor = srGestorOrganization();

    [$wasteA, $approvalA] = srViableItemFixture($generatorA, $gestor);
    [$wasteB, $approvalB] = srViableItemFixture($generatorB, $gestor);

    $branchA = Branch::factory()->create(['organization_id' => $generatorA->id]);
    $branchB = Branch::factory()->create(['organization_id' => $generatorB->id]);

    $creatorA = srActor(['service_requests.create'], $generatorA->id);
    $creatorB = srActor(['service_requests.create'], $generatorB->id);

    $responseA = $this->actingAs($creatorA)->postJson('/api/admin/service-requests', [
        'branch_id' => $branchA->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($wasteA, $approvalA)],
    ])->assertCreated();

    $this->actingAs($creatorB)->postJson('/api/admin/service-requests', [
        'branch_id' => $branchB->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($wasteB, $approvalB)],
    ])->assertCreated();

    $platformActor = srPlatformStaffActor(['service_requests.read']);

    $allView = $this->actingAs($platformActor)->getJson('/api/admin/service-requests')->assertOk();
    expect($allView->json('total'))->toBe(2);

    $filteredView = $this->actingAs($platformActor)
        ->getJson("/api/admin/service-requests?organization_id={$generatorA->id}")
        ->assertOk();

    $ids = collect($filteredView->json('data'))->pluck('id');
    expect($ids)->toContain($responseA->json('service_request.id'))->toHaveCount(1);
});

// ---- Revisión de seguridad 2026-07-19: WorkflowLog de transiciones de cabecera ----

test('submit() escribe un WorkflowLog para DRAFT->SUBMITTED y otro para la automática SUBMITTED->UNDER_REVIEW', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $serviceRequest = WasteServiceRequest::query()->findOrFail($response->json('service_request.id'));

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")->assertOk();

    $logs = WorkflowLog::query()
        ->where('process_type', 'SERVICE_REQUEST')
        ->where('process_id', $serviceRequest->id)
        ->orderBy('id')
        ->get();

    expect($logs)->toHaveCount(2);

    expect($logs[0]->previous_status)->toBe('DRAFT')
        ->and($logs[0]->new_status)->toBe('SUBMITTED')
        ->and($logs[0]->user_id)->toBe($actor->id)
        ->and($logs[0]->tenant_organization_id)->toBe($generator->id)
        ->and($logs[0]->source)->toBe('api');

    expect($logs[1]->previous_status)->toBe('SUBMITTED')
        ->and($logs[1]->new_status)->toBe('UNDER_REVIEW')
        ->and($logs[1]->tenant_organization_id)->toBe($generator->id);
});

test('cancel() escribe un WorkflowLog de la transición hacia CANCELLED', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.cancel'], $generator->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $serviceRequest = WasteServiceRequest::query()->findOrFail($response->json('service_request.id'));
    $reason = CancellationReason::query()->where('code', 'OTHER')->firstOrFail();

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => $reason->id,
        'cancellation_details' => 'El cliente desistió del servicio.',
    ])->assertOk();

    $log = WorkflowLog::query()
        ->where('process_type', 'SERVICE_REQUEST')
        ->where('process_id', $serviceRequest->id)
        ->where('new_status', 'CANCELLED')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->previous_status)->toBe('DRAFT')
        ->and($log->user_id)->toBe($actor->id)
        ->and($log->tenant_organization_id)->toBe($generator->id);
});

test('spec 011: la aprobación de la solicitud completa escribe su propio WorkflowLog', function () {
    [$serviceRequest, $generator, $gestor] = srDirectSubmittedRequest(itemsCount: 2);

    $this->actingAs(srActor(['service_requests.evaluate'], $gestor->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();

    $log = WorkflowLog::query()
        ->where('process_type', 'SERVICE_REQUEST')
        ->where('process_id', $serviceRequest->id)
        ->where('new_status', 'APPROVED')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->previous_status)->toBe('UNDER_REVIEW')
        ->and($log->tenant_organization_id)->toBe($generator->id);
});

test('spec 011: el rechazo de la solicitud completa escribe su propio WorkflowLog', function () {
    [$serviceRequest, $generator, $gestor] = srDirectSubmittedRequest(itemsCount: 2);

    $this->actingAs(srActor(['service_requests.evaluate'], $gestor->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'Excede la capacidad autorizada.'])
        ->assertOk();

    $log = WorkflowLog::query()
        ->where('process_type', 'SERVICE_REQUEST')
        ->where('process_id', $serviceRequest->id)
        ->where('new_status', 'REJECTED')
        ->first();

    expect($log)->not->toBeNull()
        ->and($log->previous_status)->toBe('UNDER_REVIEW')
        ->and($log->tenant_organization_id)->toBe($generator->id);
});

// ---- Revisión de seguridad 2026-07-19: restricción cross-Gestor en show() ----

// PREMISA CAMBIADA (2026-08-18): una solicitud NUEVA ya no puede mezclar
// Gestores, así que el escenario que este test montaba por API es ahora
// imposible de crear. La regla lo sustituye: en vez de ocultar los ítems del
// competidor, se impide que compartan documento.
test('store rechaza mezclar en una misma solicitud residuos que trata más de un Gestor', function () {
    $generator = srGeneratorOrganization();
    $gestorA = srGestorOrganization();
    $gestorB = srGestorOrganization();

    [$wasteA, $approvalA] = srViableItemFixture($generator, $gestorA);
    [$wasteB, $approvalB] = srViableItemFixture($generator, $gestorB);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creator = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($creator)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestorA->id,
        'items' => [srItemPayload($wasteA, $approvalA), srItemPayload($wasteB, $approvalB)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.1.waste_id');
});

// La vista reducida NO se retira: sigue protegiendo las solicitudes anteriores
// al destinatario único, que sí podían mezclar Gestores. Se monta directamente
// en base de datos porque por API ya no es construible (ver test de arriba).
test('show(): en una solicitud ANTERIOR al destinatario único, un Gestor sigue sin ver los ítems de otro', function () {
    $generator = srGeneratorOrganization();
    $gestorA = srGestorOrganization();
    $gestorB = srGestorOrganization();

    [$wasteOwn, $approvalOwn] = srViableItemFixture($generator, $gestorA);
    [$wasteOther, $approvalOther] = srViableItemFixture($generator, $gestorB);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $branch->id,
        // Sin destinatario: exactamente la forma de las filas viejas.
        'counterparty_organization_id' => null,
        'gestor_organization_id' => null,
    ]);

    foreach ([[$wasteOwn, $approvalOwn], [$wasteOther, $approvalOther]] as $index => [$waste, $approval]) {
        WasteServiceRequestItem::factory()->create([
            'service_request_id' => $serviceRequest->id,
            'item_sequence' => $index + 1,
            'waste_id' => $waste->id,
            'waste_treatment_approval_id' => $approval->id,
        ]);
    }

    $gestorAActor = srActor(['service_requests.read'], $gestorA->id);

    $show = $this->actingAs($gestorAActor)
        ->getJson("/api/admin/service-requests/{$serviceRequest->id}")
        ->assertOk();

    $items = collect($show->json('service_request.items'));
    $ownItem = $items->firstWhere('waste_id', $wasteOwn->id);

    expect($items)->toHaveCount(2)
        ->and($ownItem)->not->toBeNull()
        ->and($ownItem['waste_treatment_approval_id'])->toBe($approvalOwn->id);

    $foreignItem = $items->firstWhere(fn ($item) => ($item['id'] ?? null) !== $ownItem['id']);

    expect($foreignItem)->not->toHaveKey('waste_id')
        ->and($foreignItem)->not->toHaveKey('waste_treatment_approval_id')
        ->and($foreignItem)->not->toHaveKey('estimated_quantity')
        ->and($show->json('service_request.other_items_count'))->toBe(1);
});

test('show(): el Generador dueño y platform staff siguen viendo el detalle COMPLETO de TODOS los ítems', function () {
    $generator = srGeneratorOrganization();
    // Los dos residuos van al MISMO Gestor: desde el destinatario único
    // (2026-08-18) una solicitud no puede mezclarlos.
    $gestorA = srGestorOrganization();

    [$wasteA, $approvalA] = srViableItemFixture($generator, $gestorA);
    [$wasteB, $approvalB] = srViableItemFixture($generator, $gestorA);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creator = srActor(['service_requests.create', 'service_requests.read'], $generator->id);

    $response = $this->actingAs($creator)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestorA->id,
        'items' => [srItemPayload($wasteA, $approvalA), srItemPayload($wasteB, $approvalB)],
    ])->assertCreated();

    $serviceRequestId = $response->json('service_request.id');

    $generatorShow = $this->actingAs($creator)->getJson("/api/admin/service-requests/{$serviceRequestId}")->assertOk();
    expect(collect($generatorShow->json('service_request.items'))->pluck('waste_id'))
        ->toContain($wasteA->id, $wasteB->id);
    expect($generatorShow->json('service_request.other_items_count'))->toBeNull();

    $platformActor = srPlatformStaffActor(['service_requests.read']);
    $platformShow = $this->actingAs($platformActor)->getJson("/api/admin/service-requests/{$serviceRequestId}")->assertOk();
    expect(collect($platformShow->json('service_request.items'))->pluck('waste_id'))
        ->toContain($wasteA->id, $wasteB->id);
});

// ---- Revisión de seguridad 2026-07-19: arreglos baratos ----

test('store rechaza más de 100 ítems', function () {
    $generator = srGeneratorOrganization();
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);
    $measurementUnitId = MeasurementUnit::factory()->create()->id;
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);

    // El tope de 100 lo aplica `$request->validate()`, antes de cualquier
    // comprobación de destinatario: este solo completa el payload.
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);
    $items = array_fill(0, 101, ['waste_id' => $waste->id, 'estimated_quantity' => 50, 'measurement_unit_id' => $measurementUnitId]);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => $items,
    ])->assertUnprocessable()->assertJsonValidationErrors('items');
});

test('store rechaza una aprobación con is_active=false aunque ambos ejes estén APPROVED', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'is_active' => false,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_treatment_approval_id');
});

test('spec 011 FR-008: approve/reject registran la organización que decidió en el metadata del SecurityLog', function () {
    [$approvedRequest, , $gestorA] = srDirectSubmittedRequest();
    [$rejectedRequest, , $gestorB] = srDirectSubmittedRequest();

    $this->actingAs(srActor(['service_requests.evaluate'], $gestorA->id))
        ->postJson("/api/admin/service-requests/{$approvedRequest->id}/approve")->assertOk();
    $this->actingAs(srActor(['service_requests.evaluate'], $gestorB->id))
        ->postJson("/api/admin/service-requests/{$rejectedRequest->id}/reject", ['reason' => 'Excede la capacidad autorizada.'])
        ->assertOk();

    $approvedLog = SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_APPROVED')->firstOrFail();
    $rejectedLog = SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_REJECTED')->firstOrFail();

    expect($approvedLog->metadata['decider_organization_id'])->toBe($gestorA->id)
        ->and($rejectedLog->metadata['decider_organization_id'])->toBe($gestorB->id);
});

// ---------------------------------------------------------------------------
// Destinatario único (2026-08-18). `D-S01` permitía dirigir una solicitud a
// VARIOS Gestores a la vez; con varios no hay a quién notificar ni quién es
// dueño del siguiente paso, y se mezclaban en un documento residuos de Gestores
// que compiten entre sí.
//
// La atribución la decide `CommercialCounterpartyService::resolveForApproval()`:
// si hubo intermediario, gana el intermediario.
// ---------------------------------------------------------------------------

/** Subgestor con business_role real y capacidad de transporte. */
function srSubgestorOrganization(): Organization
{
    $organization = Organization::factory()->create();
    $subgestor = BusinessRole::query()->where('code', 'SUBGESTOR')->firstOrFail();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $subgestor->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

test('vía DIRECTA: la contraparte y el Gestor son la misma organización', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $response->assertJsonPath('service_request.counterparty_organization_id', $gestor->id)
        ->assertJsonPath('service_request.gestor_organization_id', $gestor->id);
});

// El caso que describió el usuario: el Generador solo tiene trato con el
// Subgestor, que registró la evaluación a nombre de un Gestor DE REFERENCIA.
test('vía DELEGADA: la contraparte es el Subgestor y el Gestor de referencia queda detrás', function () {
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestorExterno = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestorExterno->id,
        'waste_id' => $waste->id,
        'delegated_by_organization_id' => $subgestor->id,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    // T033 (hallazgo 1): la respuesta al Generador lleva la máscara de la
    // spec 006; el Gestor real queda guardado en la base.
    $response->assertJsonPath('service_request.counterparty_organization_id', $subgestor->id)
        ->assertJsonPath('service_request.gestor_organization_id', $subgestor->id);

    expect(WasteServiceRequest::query()->findOrFail($response->json('service_request.id'))->gestor_organization_id)->toBe($gestorExterno->id);
});

// Reenviado y delegado comparten la misma lógica comercial: el Generador nunca
// tuvo trato con el Gestor final.
test('vía REENVIADA: la contraparte también es el Subgestor', function () {
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestor = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'forwarded_by_organization_id' => $subgestor->id,
    ]);
    // Spec 008 (FR-007): en una cadena hace falta también la técnica del
    // Subgestor; antes bastaba la del Gestor.
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    // T033 (hallazgo 1): la respuesta al Generador lleva la máscara de la
    // spec 006; el Gestor real queda guardado en la base.
    $id = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()
        ->assertJsonPath('service_request.counterparty_organization_id', $subgestor->id)
        ->assertJsonPath('service_request.gestor_organization_id', $subgestor->id)
        ->json('service_request.id');

    expect(WasteServiceRequest::query()->findOrFail($id)->gestor_organization_id)->toBe($gestor->id);
});

// Gana el intermediario aunque exista relación directa con el Gestor que
// evaluó: la relación comercial de ESE residuo pasó por el Subgestor.
test('un residuo evaluado vía Subgestor NO se le puede solicitar al Gestor directamente', function () {
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'forwarded_by_organization_id' => $subgestor->id,
    ]);
    // Spec 008 (FR-007): la cadena completa, para que el 422 sea por el
    // destinatario y no por la técnica del Subgestor que falta.
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_id');
});

test('no se puede elegir una contraparte sin relación comercial activa', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);

    // Un tercero con el que no hay ningún vínculo.
    $ajeno = srGestorOrganization();

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $ajeno->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('counterparty_organization_id');
});

test('una relación REVOCADA ya no habilita como contraparte', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);

    // `is_active` no es fillable en las relaciones comerciales: solo cambia por
    // la lógica de revocación del controller.
    GeneratorGestorRelationship::query()
        ->where('generator_organization_id', $generator->id)
        ->where('gestor_organization_id', $gestor->id)
        ->first()
        ->forceFill(['is_active' => false])->save();

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('counterparty_organization_id');
});

test('el destinatario queda registrado en la auditoría de creación', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $log = SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_CREATED')->firstOrFail();
    expect($log->metadata['counterparty_organization_id'])->toBe($gestor->id)
        ->and($log->metadata['gestor_organization_id'])->toBe($gestor->id);
});

// Cambiar el destinatario de una solicitud ya creada invalidaría sus ítems, que
// están atados a las evaluaciones de ESA contraparte.
test('update NO acepta cambiar el destinatario', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    $otro = srGestorOrganization();
    srLinkGeneratorTo($generator, $otro);
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $response = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();

    $id = $response->json('service_request.id');

    $this->actingAs($actor)->putJson("/api/admin/service-requests/{$id}", [
        'counterparty_organization_id' => $otro->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('counterparty_organization_id');

    expect(WasteServiceRequest::query()->find($id)->counterparty_organization_id)->toBe($gestor->id);
});

// ---- Visibilidad por destinatario ----

test('el Subgestor destinatario ve la solicitud y su detalle COMPLETO', function () {
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestorExterno = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestorExterno->id,
        'waste_id' => $waste->id,
        'delegated_by_organization_id' => $subgestor->id,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    // Spec 011 (FR-016): el envío revalida el vínculo Subgestor <-> Gestor.
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $gestorExterno->id,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creator = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = $this->actingAs($creator)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    // Spec 011 (research R3): el destinatario la ve desde que se envía.
    $this->actingAs($creator)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    // Antes esto era imposible: la visibilidad se derivaba del
    // `organization_id` de la evaluación, que aquí es el Gestor externo.
    $subgestorActor = srActor(['service_requests.read'], $subgestor->id);

    expect(collect($this->actingAs($subgestorActor)->getJson('/api/admin/service-requests')->assertOk()->json('data'))->pluck('id'))
        ->toContain($id);

    $show = $this->actingAs($subgestorActor)->getJson("/api/admin/service-requests/{$id}")->assertOk();
    expect($show->json('service_request.items.0.waste_id'))->toBe($waste->id)
        ->and($show->json('service_request.other_items_count'))->toBeNull();
});

// ---- counterparties(): alimenta el paso 1 del asistente ----

test('counterparties devuelve solo contrapartes con residuos listos', function () {
    $generator = srGeneratorOrganization();
    $conResiduos = srGestorOrganization();
    $sinResiduos = srGestorOrganization();

    srViableItemFixture($generator, $conResiduos);
    srLinkGeneratorTo($generator, $sinResiduos);

    $actor = srActor(['service_requests.read'], $generator->id);

    $counterparties = collect($this->actingAs($actor)
        ->getJson('/api/admin/service-requests/counterparties')
        ->assertOk()
        ->json('counterparties'));

    expect($counterparties->pluck('id'))->toContain($conResiduos->id)->not->toContain($sinResiduos->id)
        ->and($counterparties->firstWhere('id', $conResiduos->id)['ready_wastes_count'])->toBe(1)
        ->and($counterparties->firstWhere('id', $conResiduos->id)['role'])->toBe('GESTOR');
});

// Un residuo que no llegó a Aprobado no habilita a su contraparte: si no, el
// Generador elegiría un destinatario y encontraría el paso 2 vacío.
test('counterparties ignora los residuos que no están Aprobados', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srLinkGeneratorTo($generator, $gestor);

    $waste = Waste::factory()->create(['status' => Waste::STATUS_CLASSIFIED, 'organization_id' => $generator->id]);
    WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    $actor = srActor(['service_requests.read'], $generator->id);

    expect($this->actingAs($actor)->getJson('/api/admin/service-requests/counterparties')->assertOk()->json('counterparties'))
        ->toBe([]);
});

test('counterparties atribuye al Subgestor los residuos que él evaluó por delegación', function () {
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestorExterno = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestorExterno->id,
        'waste_id' => $waste->id,
        'delegated_by_organization_id' => $subgestor->id,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    $actor = srActor(['service_requests.read'], $generator->id);

    $counterparties = collect($this->actingAs($actor)
        ->getJson('/api/admin/service-requests/counterparties')
        ->assertOk()
        ->json('counterparties'));

    // El Gestor externo NO aparece: no hay relación comercial con él.
    expect($counterparties->pluck('id'))->toContain($subgestor->id)->not->toContain($gestorExterno->id)
        ->and($counterparties->firstWhere('id', $subgestor->id)['role'])->toBe('SUBGESTOR');
});

// ---------------------------------------------------------------------------
// El destinatario EVALÚA, no solo mira (2026-08-19).
//
// Con el destinatario en la cabecera, un Subgestor ya veía su solicitud pero no
// podía resolverla: `isEvaluableBy()` comparaba contra el `organization_id` de
// la evaluación, que en la vía DELEGADA es el Gestor DE REFERENCIA -- el que no
// tiene usuarios aquí. La solicitud le llegaba y se quedaba en un limbo.
// ---------------------------------------------------------------------------

/**
 * Solicitud enviada a un SUBGESTOR, con el Gestor de referencia detrás.
 * Devuelve [$serviceRequest, $subgestor, $gestorExterno].
 */
function srDelegatedSubmittedRequest(): array
{
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestorExterno = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestorExterno->id,
        'waste_id' => $waste->id,
        'delegated_by_organization_id' => $subgestor->id,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    // Spec 011 (FR-019): aprobar en la cadena exige el vínculo Subgestor <->
    // Gestor activo -- la vía delegada ya lo exige al registrar la evaluación
    // (`WasteTreatmentApprovalController::storeDelegatedForWaste()`).
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $gestorExterno->id,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = test()->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    test()->actingAs($actor)->postJson("/api/admin/service-requests/{$id}/submit")
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'UNDER_REVIEW');

    return [WasteServiceRequest::query()->findOrFail($id), $subgestor, $gestorExterno];
}

// Spec 011 (decisión del usuario 2026-11-09): la solicitud de residuos
// evaluados TODOS por delegación la decide solo el Subgestor, en un paso.
test('el SUBGESTOR destinatario aprueba su solicitud delegada en un solo paso (spec 011)', function () {
    [$serviceRequest, $subgestor] = srDelegatedSubmittedRequest();

    $subgestorActor = srActor(['service_requests.evaluate', 'service_requests.read'], $subgestor->id);

    $this->actingAs($subgestorActor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED');

    expect($serviceRequest->items()->firstOrFail()->itemStatus->code)->toBe('ACCEPTED');
});

test('el SUBGESTOR destinatario también puede rechazar', function () {
    [$serviceRequest, $subgestor] = srDelegatedSubmittedRequest();

    $subgestorActor = srActor(['service_requests.evaluate', 'service_requests.read'], $subgestor->id);

    $this->actingAs($subgestorActor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'Sin cupo esta semana.'])
        ->assertOk();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('REJECTED');
});

// Spec 011 (FR-004, FR-011): ya no "se gestiona entre los dos" a la vez. En
// la cadena REENVIADA, el Gestor que queda detrás decide el paso final, y solo
// después del Subgestor (la delegada es de un paso, decisión 2026-11-09).
test('el GESTOR que queda detrás decide el paso final, después del Subgestor (spec 011)', function () {
    // `scrScenario()` usa roles reales del seeder.
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    [$subgestor, $gestorExterno] = [$scenario['counterparty'], $scenario['gestor']];

    $gestorActor = srActor(['service_requests.evaluate', 'service_requests.read'], $gestorExterno->id);

    $this->actingAs($gestorActor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertForbidden();

    $this->actingAs(srActor(['service_requests.evaluate', 'service_requests.read'], $subgestor->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk();

    $this->actingAs($gestorActor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED');
});

// El acceso lo da SER el destinatario, no ser Subgestor.
test('un Subgestor AJENO a la solicitud sigue recibiendo 403', function () {
    [$serviceRequest] = srDelegatedSubmittedRequest();

    $ajeno = srSubgestorOrganization();
    $ajenoActor = srActor(['service_requests.evaluate', 'service_requests.read'], $ajeno->id);

    $this->actingAs($ajenoActor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertForbidden();
});

// D-S25 sigue protegiendo las solicitudes anteriores al destinatario único,
// que sí mezclaban Gestores. Spec 011 (R2): con la decisión completa, si sus
// ítems son de dos Gestores no hay decisor único -- ninguno puede aprobar la
// del otro (se cancelan o se recrean).
test('en una solicitud ANTERIOR con dos Gestores, ninguno decide la solicitud completa (spec 011)', function () {
    $generator = srGeneratorOrganization();
    $gestorA = srGestorOrganization();
    $gestorB = srGestorOrganization();

    $serviceRequest = srSubmittedRequestWithTwoGestores($generator, $gestorA, $gestorB);

    foreach ([$gestorA, $gestorB] as $gestor) {
        $this->actingAs(srActor(['service_requests.evaluate', 'service_requests.read'], $gestor->id))
            ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
            ->assertUnprocessable()->assertJsonValidationErrors('service_status');
    }

    $this->actingAs(srActor(['service_requests.evaluate', 'service_requests.read'], srGestorOrganization()->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertForbidden();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('UNDER_REVIEW');
});

// ---------------------------------------------------------------------------
// Notificaciones (2026-08-19). Hasta ahora el módulo no tenía ninguna: una
// solicitud enviada solo se descubría si alguien entraba a mirar. No se podía
// arreglar antes porque no había a quién avisar -- el destino se deducía de los
// tratamientos de cada ítem y podían ser varios Gestores.
// ---------------------------------------------------------------------------

test('al enviar, se avisa al DESTINATARIO y no al Generador', function () {
    Notification::fake();

    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    // Quien recibe el aviso es quien puede evaluar, no cualquiera del Gestor.
    $evaluador = srActor(['service_requests.evaluate'], $gestor->id);
    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = $this->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    Notification::assertNothingSent();

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    Notification::assertSentTo($evaluador, ServiceRequestSubmittedNotification::class);
    Notification::assertNotSentTo($creador, ServiceRequestSubmittedNotification::class);
});

// Se avisa a la CONTRAPARTE, no al Gestor detrás: es con quien el Generador
// tiene la relación comercial y quien gestiona la solicitud.
test('con Subgestor de por medio, el aviso va al Subgestor y no al Gestor externo', function () {
    Notification::fake();

    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestorExterno = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestorExterno->id,
        'waste_id' => $waste->id,
        'delegated_by_organization_id' => $subgestor->id,
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    // Spec 011 (FR-016): el envío revalida el vínculo Subgestor <-> Gestor.
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $gestorExterno->id,
    ]);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);
    $subgestorEvaluador = srActor(['service_requests.evaluate'], $subgestor->id);
    $gestorEvaluador = srActor(['service_requests.evaluate'], $gestorExterno->id);

    $id = $this->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    // El Gestor externo trata el residuo, pero la relación comercial es con el
    // Subgestor: el aviso va a quien gestiona la solicitud.
    Notification::assertSentTo($subgestorEvaluador, ServiceRequestSubmittedNotification::class);
    Notification::assertNotSentTo($gestorEvaluador, ServiceRequestSubmittedNotification::class);
});

test('al resolverse, se avisa al GENERADOR', function () {
    Notification::fake();

    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);
    $lector = srActor(['service_requests.read'], $generator->id);
    $evaluador = srActor(['service_requests.evaluate'], $gestor->id);

    $id = $this->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    $this->actingAs($evaluador)->postJson("/api/admin/service-requests/{$id}/approve")->assertOk();

    Notification::assertSentTo($lector, ServiceRequestDecidedNotification::class);
});

// Un rechazo también se avisa: sin esto, el Generador solo se enteraría
// entrando a mirar, que es justo lo que este cambio viene a quitar.
test('el rechazo también se avisa al Generador', function () {
    Notification::fake();

    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);
    $lector = srActor(['service_requests.read'], $generator->id);
    $evaluador = srActor(['service_requests.evaluate'], $gestor->id);

    $id = $this->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    $this->actingAs($evaluador)
        ->postJson("/api/admin/service-requests/{$id}/reject", ['reason' => 'Sin capacidad.'])
        ->assertOk();

    Notification::assertSentTo($lector, ServiceRequestDecidedNotification::class);
});

// Spec 011: ya no hay decisiones "a medias" por ítem (D-S01 retirado), pero la
// regla de fondo se conserva -- avisar a medias sería peor que no avisar: en la
// cadena, la aprobación del Subgestor no es la decisión final.
test('con la aprobación final todavía pendiente del Gestor NO se avisa al Generador de la decisión', function () {
    // `scrScenario()` usa roles reales del seeder.
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    Notification::fake();

    // Cadena REENVIADA: la delegada es de un paso (decisión 2026-11-09).
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $lector = srActor(['service_requests.read'], $serviceRequest->organization_id);

    $this->actingAs(srActor(['service_requests.evaluate'], $scenario['counterparty']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();

    Notification::assertNotSentTo($lector, ServiceRequestDecidedNotification::class);
});

// Respaldo al correo de la ORGANIZACIÓN: un Generador recién autoprovisionado
// por Carga Masiva nace con un correo placeholder que siempre rebota.
test('si el único destinatario tiene correo placeholder, se cae al correo de la organización', function () {
    Notification::fake();

    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    $gestor->forceFill(['email' => 'contacto@gestor.test'])->save();

    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $evaluador = srActor(['service_requests.evaluate'], $gestor->id);
    $evaluador->forceFill(['email' => 'placeholder@sin-correo.invalid'])->save();

    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = $this->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    Notification::assertNotSentTo($evaluador, ServiceRequestSubmittedNotification::class);
    Notification::assertSentOnDemand(
        ServiceRequestSubmittedNotification::class,
        fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === 'contacto@gestor.test',
    );
});

// ---------------------------------------------------------------------------
// Reapertura de una solicitud RECHAZADA (D-S23, endpoint agregado 2026-08-19).
//
// La transición `REJECTED -> DRAFT` llevaba sembrada en el workflow desde el
// lote original, pero sin endpoint: una solicitud rechazada era un punto final,
// y el correo de rechazo le promete al Generador que puede corregir y reenviar.
// ---------------------------------------------------------------------------

/**
 * Solicitud llevada hasta RECHAZADA. Devuelve [$serviceRequest, $generator,
 * $gestor, $creador].
 */
function srRejectedRequest(): array
{
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);
    $evaluador = srActor(['service_requests.evaluate'], $gestor->id);

    $id = test()->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    test()->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    test()->actingAs($evaluador)
        ->postJson("/api/admin/service-requests/{$id}/reject", ['reason' => 'Sin capacidad esta semana.'])
        ->assertOk();

    return [WasteServiceRequest::query()->findOrFail($id), $generator, $gestor, $creador];
}

test('el Generador reabre su solicitud rechazada y vuelve a Borrador', function () {
    [$serviceRequest, , , $creador] = srRejectedRequest();

    expect($serviceRequest->serviceStatus->code)->toBe('REJECTED');

    $this->actingAs($creador)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'DRAFT');

    expect(SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_REOPENED')->exists())->toBeTrue();
});

// Sin esto la solicitud reabierta seria OTRO callejon sin salida: volveria a
// Borrador con sus items ya decididos. Spec 011: con el rechazo de la solicitud
// completa los ítems ya quedan PENDING; se fuerza aquí un ítem REJECTED, como
// los que dejaba la decisión por ítem antes de la spec 011.
test('los ítems rechazados vuelven a Pendiente al reabrir', function () {
    [$serviceRequest, , , $creador] = srRejectedRequest();
    $item = $serviceRequest->items()->firstOrFail();
    $item->forceFill(['item_status_id' => ServiceItemStatus::query()->where('code', 'REJECTED')->value('id')])->save();

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")->assertOk();

    expect($item->fresh()->itemStatus->code)->toBe('PENDING');
});

// Spec 011 (FR-009, data-model.md): reabrir limpia el motivo de la cabecera
// (la solicitud vuelve a empezar), pero la trazabilidad de por qué se reabrió
// se conserva en `security_logs` (motivo) y `workflow_logs` (transición).
// Antes el motivo vivía en `observations` del ítem rechazado.
test('reabrir conserva la trazabilidad del motivo del rechazo', function () {
    [$serviceRequest, , , $creador] = srRejectedRequest();

    expect($serviceRequest->rejection_reason)->toBe('Sin capacidad esta semana.');

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")->assertOk();

    expect($serviceRequest->fresh()->rejection_reason)->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_REJECTED')->firstOrFail()->metadata['rejection_reason'])->toBe('Sin capacidad esta semana.')
        ->and(WorkflowLog::query()->where('process_id', $serviceRequest->id)->where('new_status', 'REJECTED')->exists())->toBeTrue();
});

// REEMPLAZA el supuesto anterior ("los ítems ya ACEPTADOS se conservan al
// reabrir"): spec 011 (FR-009) -- al reabrir se pierden TODAS las decisiones
// anteriores y la solicitud se vuelve a decidir completa.
test('spec 011 FR-009: al reabrir, también los ítems ACEPTADOS vuelven a Pendiente', function () {
    [$serviceRequest, , , $creador] = srRejectedRequest();
    $item = $serviceRequest->items()->firstOrFail();
    $item->forceFill(['item_status_id' => ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id')])->save();

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")->assertOk();

    expect($item->fresh()->itemStatus->code)->toBe('PENDING');
});

// El destinatario rechazó: la decisión de reintentar es de quien pide el
// servicio, no de quien lo negó.
test('el DESTINATARIO no puede reabrir', function () {
    [$serviceRequest, , $gestor] = srRejectedRequest();

    $gestorActor = srActor(['service_requests.update'], $gestor->id);

    $this->actingAs($gestorActor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")
        ->assertForbidden();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('REJECTED');
});

test('solo se puede reabrir una solicitud RECHAZADA', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creador = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = $this->actingAs($creador)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    // Sigue en DRAFT: no hay nada que reabrir.
    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$id}/reopen")
        ->assertUnprocessable()->assertJsonValidationErrors('service_status');
});

// Cierra el ciclo completo: lo que este endpoint venía a habilitar.
test('una solicitud reabierta se puede volver a enviar y resolver', function () {
    [$serviceRequest, , $gestor, $creador] = srRejectedRequest();

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")->assertOk();

    $this->actingAs($creador)->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'UNDER_REVIEW');

    $evaluador = srActor(['service_requests.evaluate'], $gestor->id);

    $this->actingAs($evaluador)->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('APPROVED');
});

// ---------------------------------------------------------------------------
// Permisos por lado del flujo (2026-08-19). Hasta hoy los cinco
// `service_requests.*` estaban SOLO en ADMINISTRADOR: el rol operativo no podía
// ni crear una solicitud, y el técnico ambiental no podía evaluarla.
//
// Estos tests usan los ROLES REALES sembrados por `RolePermissionSeeder`, no
// permisos ad-hoc: comprueban el reparto, no la mecánica del endpoint (que ya
// cubren los tests de arriba).
// ---------------------------------------------------------------------------

/** Usuario con un rol REAL del catálogo, sembrado con sus permisos reales. */
function srUserWithSeededRole(string $roleCode, int $organizationId): User
{
    $user = User::factory()->create(['tenant_organization_id' => $organizationId]);
    $role = Role::query()->where('code', $roleCode)->firstOrFail();
    UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id, 'is_active' => true]);

    return $user;
}

test('OPERACIONES puede crear y enviar una solicitud con los permisos reales del seeder', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $operaciones = srUserWithSeededRole('OPERACIONES', $generator->id);

    $id = $this->actingAs($operaciones)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($operaciones)->postJson("/api/admin/service-requests/{$id}/submit")
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'UNDER_REVIEW');
});

test('TECNICO_AMBIENTAL puede evaluar con los permisos reales del seeder', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);

    $operaciones = srUserWithSeededRole('OPERACIONES', $generator->id);
    $tecnico = srUserWithSeededRole('TECNICO_AMBIENTAL', $gestor->id);

    $id = $this->actingAs($operaciones)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($operaciones)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();

    $this->actingAs($tecnico)->postJson("/api/admin/service-requests/{$id}/approve")->assertOk();
});

// El caso que motivó dar `evaluate` también a OPERACIONES: el rol operativo de
// un SUBGESTOR destinatario. Sin esto, un Subgestor necesitaria ADMINISTRADOR
// para resolver las solicitudes que se le dirigen.
test('OPERACIONES de un SUBGESTOR destinatario puede evaluar', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    [$serviceRequest, $subgestor] = srDelegatedSubmittedRequest();

    $operacionesSubgestor = srUserWithSeededRole('OPERACIONES', $subgestor->id);

    $this->actingAs($operacionesSubgestor)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk();
});

// El permiso por si solo no basta: la Policy exige ademas SER el destinatario.
// Por eso conceder `evaluate` a OPERACIONES no abre nada en un Generador.
test('OPERACIONES de un tercero NO puede evaluar aunque tenga el permiso', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);

    [$serviceRequest] = srDirectSubmittedRequest();

    $ajeno = srGestorOrganization();
    $operacionesAjeno = srUserWithSeededRole('OPERACIONES', $ajeno->id);

    $this->actingAs($operacionesAjeno)
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertForbidden();
});

// El defecto que los tests NO vieron (detectado leyendo el correo real en
// Mailpit, 2026-08-19): el cuerpo decia "EcoTrata rechazada la solicitud".
// `aprobada`/`rechazada` son participios que concuerdan con "solicitud" (bien
// en el asunto: "fue rechazada"), no verbos conjugados. Hasta ahora los tests
// solo comprobaban que la notificacion se enviaba, no que se leyera bien.
test('el correo de decisión usa participio en el asunto y verbo en el cuerpo', function () {
    $serviceRequest = WasteServiceRequest::factory()->create(['request_code' => 'SR-9-TEST']);
    $destinatario = User::factory()->create();

    // Spec 011 (supuesto "Renombre"): los correos dicen "Solicitud de Cargue".
    $rechazo = (new ServiceRequestDecidedNotification($serviceRequest, 'EcoTrata S.A.S.', false))->toMail($destinatario);
    expect($rechazo->subject)->toBe('Su Solicitud de Cargue SR-9-TEST fue rechazada')
        ->and($rechazo->introLines[0])->toContain('"EcoTrata S.A.S." rechazó la Solicitud de Cargue')
        ->and($rechazo->introLines[0])->not->toContain('rechazada la Solicitud');

    $aprobacion = (new ServiceRequestDecidedNotification($serviceRequest, 'EcoTrata S.A.S.', true))->toMail($destinatario);
    expect($aprobacion->subject)->toBe('Su Solicitud de Cargue SR-9-TEST fue aprobada')
        ->and($aprobacion->introLines[0])->toContain('"EcoTrata S.A.S." aprobó la Solicitud de Cargue')
        ->and($aprobacion->introLines[0])->not->toContain('aprobada la Solicitud');
});

// Mismo criterio para el otro correo: singular/plural del conteo de residuos.
test('el correo de envío concuerda el número de residuos', function () {
    $serviceRequest = WasteServiceRequest::factory()->create(['request_code' => 'SR-9-TEST']);
    $destinatario = User::factory()->create();

    expect((new ServiceRequestSubmittedNotification($serviceRequest, 'Industrias S.A.S.', 1))->toMail($destinatario)->introLines[0])
        ->toContain('con 1 residuo.');

    expect((new ServiceRequestSubmittedNotification($serviceRequest, 'Industrias S.A.S.', 3))->toMail($destinatario)->introLines[0])
        ->toContain('con 3 residuos.');
});

// ---- Spec 005 (US2): residuos excluidos de la Sede Solicitante ----
//
// RN-056 ("Toda solicitud deberá pertenecer a una sucursal"): la Sede
// Solicitante decide qué residuos se pueden pedir. La validación vive en el
// mismo bucle anti-IDOR de los ítems (D-S06).

function srExcludeWasteFromBranch(Branch $branch, Waste $waste): void
{
    BranchWasteExclusion::factory()->create([
        'organization_id' => $branch->organization_id,
        'branch_id' => $branch->id,
        'waste_id' => $waste->id,
    ]);
}

test('spec 005 FR-011: eligible-wastes con branch_id omite los residuos excluidos de esa sede', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$excluded] = srViableItemFixture($generator, $gestor);
    [$applies] = srViableItemFixture($generator, $gestor);
    $branchA = Branch::factory()->create(['organization_id' => $generator->id]);
    $branchB = Branch::factory()->create(['organization_id' => $generator->id]);
    srExcludeWasteFromBranch($branchA, $excluded);
    $actor = srActor(['service_requests.read'], $generator->id);
    $url = "/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$gestor->id}";

    $ids = fn (string $query) => collect($this->actingAs($actor)->getJson($url.$query)->assertOk()->json('wastes'))
        ->pluck('waste.id')->sort()->values()->all();

    expect($ids("&branch_id={$branchA->id}"))->toBe([$applies->id])
        ->and($ids("&branch_id={$branchB->id}"))->toBe(collect([$excluded->id, $applies->id])->sort()->values()->all())
        // Sin branch_id: comportamiento anterior (research R5).
        ->and($ids(''))->toBe(collect([$excluded->id, $applies->id])->sort()->values()->all());
});

test('spec 005 FR-011: eligible-wastes rechaza un branch_id de otra organización (422)', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    srViableItemFixture($generator, $gestor);
    $foreignBranch = Branch::factory()->create();

    $this->actingAs(srActor(['service_requests.read'], $generator->id))
        ->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$gestor->id}&branch_id={$foreignBranch->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('branch_id');
});

test('spec 005 FR-012 (RN-056, D-S06): store rechaza un ítem cuyo residuo está excluido de la sede, nombrando residuo y sede', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$okWaste, $okApproval] = srViableItemFixture($generator, $gestor);
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $waste->forceFill(['name' => 'Aceite usado'])->save();
    $branch = Branch::factory()->create(['organization_id' => $generator->id, 'name' => 'Planta Norte']);
    srExcludeWasteFromBranch($branch, $waste);

    $response = $this->actingAs(srActor(['service_requests.create'], $generator->id))->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($okWaste, $okApproval), srItemPayload($waste, $approval)],
    ])->assertUnprocessable()->assertJsonValidationErrors('items.1.waste_id');

    expect($response->json('errors')['items.1.waste_id'][0])->toContain('Aceite usado')->toContain('Planta Norte')
        ->and(WasteServiceRequest::query()->count())->toBe(0);
});

test('spec 005 FR-013 (RN-056): update que cambia branch_id a una sede donde un ítem está excluido -> 422 y no cambia la sede', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branchA = Branch::factory()->create(['organization_id' => $generator->id]);
    $branchC = Branch::factory()->create(['organization_id' => $generator->id]);
    srExcludeWasteFromBranch($branchC, $waste);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branchA->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $this->actingAs($actor)->putJson("/api/admin/service-requests/{$id}", ['branch_id' => $branchC->id])
        ->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_id');

    expect(WasteServiceRequest::query()->find($id)->branch_id)->toBe($branchA->id);

    // Otros campos de cabecera sin cambio de sede siguen editándose.
    $this->actingAs($actor)->putJson("/api/admin/service-requests/{$id}", ['observations' => 'Recoger en bodega'])->assertOk();
});

test('spec 005 FR-012 (RN-056, D-S06): submit rechaza un borrador cuyo residuo se excluyó de la sede después de guardarlo', function () {
    $generator = srGeneratorOrganization();
    $gestor = srGestorOrganization();
    [$waste, $approval] = srViableItemFixture($generator, $gestor);
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.update'], $generator->id);

    $id = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $gestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    srExcludeWasteFromBranch($branch, $waste);

    $this->actingAs($actor)->postJson("/api/admin/service-requests/{$id}/submit")
        ->assertUnprocessable()->assertJsonValidationErrors('items.0.waste_id');

    expect(WasteServiceRequest::query()->find($id)->serviceStatus->code)->toBe('DRAFT');
});

test('spec 005 FR-014: una solicitud que ya salió de borrador no se afecta si el residuo se excluye después', function () {
    [$serviceRequest, $subgestor] = srDelegatedSubmittedRequest();
    $item = $serviceRequest->items()->firstOrFail();
    srExcludeWasteFromBranch($serviceRequest->branch, $item->waste);

    $this->actingAs(srActor(['service_requests.evaluate'], $subgestor->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk();

    // Spec 011: delegada, el Subgestor la aprueba en un paso; al decidir solo
    // se revisan los vínculos (FR-019), no las exclusiones de sede.
    expect($serviceRequest->items()->count())->toBe(1)
        ->and($item->fresh()->itemStatus->code)->toBe('ACCEPTED');
});

// ---------------------------------------------------------------------------
// Spec 008 (FR-007, R9, SC-005): una solicitud de servicio exige el residuo
// APR y la evaluación técnicamente completa -- con Subgestor, también su
// aprobación técnica. Lo comercial no se exige.
// ---------------------------------------------------------------------------

/**
 * Cadena Generador -> Subgestor -> Gestor con la técnica del Gestor aprobada y
 * la del Subgestor pendiente. Devuelve [$generator, $subgestor, $waste, $approval].
 */
function srChainPendingSubgestor(string $wasteStatus): array
{
    $generator = srGeneratorOrganization();
    $subgestor = srSubgestorOrganization();
    $gestor = srGestorOrganization();

    $waste = Waste::factory()->create(['status' => $wasteStatus, 'organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'forwarded_by_organization_id' => $subgestor->id,
        'technical_status' => 'APPROVED',
    ]);

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
    ]);

    return [$generator, $subgestor, $waste, $approval];
}

test('spec 008 FR-007: store rechaza una evaluación de cadena sin la aprobación técnica del Subgestor', function () {
    // Residuo APR por otra vía, pero la evaluación elegida no está completa.
    [$generator, $subgestor, $waste, $approval] = srChainPendingSubgestor(Waste::STATUS_APPROVED);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['items.0.waste_treatment_approval_id' => 'La evaluación indicada no tiene todas sus aprobaciones técnicas.']);
});

test('spec 008 SC-005: store rechaza un residuo Clasificado de una cadena con Subgestor', function () {
    [$generator, $subgestor, $waste, $approval] = srChainPendingSubgestor(Waste::STATUS_CLASSIFIED);

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertUnprocessable();
});

test('spec 008 FR-007: counterparties y eligible-wastes no ofrecen una evaluación de cadena sin la técnica del Subgestor', function () {
    [$generator, $subgestor, $waste, $approval] = srChainPendingSubgestor(Waste::STATUS_APPROVED);
    $actor = srActor(['service_requests.read'], $generator->id);

    expect($this->actingAs($actor)->getJson('/api/admin/service-requests/counterparties')->assertOk()->json('counterparties'))->toBe([])
        ->and($this->actingAs($actor)->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$subgestor->id}")->assertOk()->json('wastes'))->toBe([]);

    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    expect($this->actingAs($actor)->getJson('/api/admin/service-requests/counterparties')->assertOk()->json('counterparties.0.id'))->toBe($subgestor->id)
        ->and($this->actingAs($actor)->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$subgestor->id}")->assertOk()->json('wastes.0.waste.id'))->toBe($waste->id);
});

test('spec 008 FR-007/FR-010: store acepta una evaluación de cadena completa con lo comercial en Borrador', function () {
    [$generator, $subgestor, $waste, $approval] = srChainPendingSubgestor(Waste::STATUS_APPROVED);
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create'], $generator->id);

    $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated();
});

test('spec 008 SC-004: en el detalle de una solicitud el Generador recibe la comercial del Subgestor, nunca la del Gestor', function () {
    [$generator, $subgestor, $waste, $approval] = srChainPendingSubgestor(Waste::STATUS_APPROVED);
    $approval->forceFill([
        'intermediary_technical_status' => 'APPROVED',
        'commercial_status' => 'APPROVED',
        'unit_price' => 111.11,
        'intermediary_commercial_status' => 'NEGOTIATING',
        'intermediary_unit_price' => 555.55,
    ])->save();

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $actor = srActor(['service_requests.create', 'service_requests.read'], $generator->id);

    $id = $this->actingAs($actor)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    $item = $this->actingAs($actor)->getJson("/api/admin/service-requests/{$id}")->assertOk()
        ->json('service_request.items.0.waste_treatment_approval');

    expect($item['commercial_status'])->toBe('NEGOTIATING')
        ->and((float) $item['unit_price'])->toBe(555.55)
        ->and($item['technical_status'])->toBe('APPROVED')
        ->and(json_encode($item))->not->toContain('111.11');

    foreach (array_keys($item) as $key) {
        expect(str_starts_with($key, 'intermediary_'))->toBeFalse("El Generador no debe recibir {$key}");
    }
});

// Revisión de seguridad T031 (A1): el Gestor destino de una solicitud de una
// cadena no recibe los términos comerciales del Subgestor; el Subgestor sí.
test('T031 A1: en el detalle de una solicitud, el Gestor destino no recibe campos intermediary_* y el Subgestor sí', function () {
    [$generator, $subgestor, $waste, $approval] = srChainPendingSubgestor(Waste::STATUS_APPROVED);
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED', 'intermediary_unit_price' => 555.55])->save();

    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $creator = srActor(['service_requests.create', 'service_requests.update'], $generator->id);
    $id = $this->actingAs($creator)->postJson('/api/admin/service-requests', [
        'branch_id' => $branch->id,
        'counterparty_organization_id' => $subgestor->id,
        'items' => [srItemPayload($waste, $approval)],
    ])->assertCreated()->json('service_request.id');

    // Spec 011 (FR-011): el Gestor de la cadena ve la solicitud solo después
    // de que el Subgestor apruebe el primer paso.
    SubgestorGestorRelationship::factory()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $approval->organization_id,
    ]);
    $this->actingAs($creator)->postJson("/api/admin/service-requests/{$id}/submit")->assertOk();
    $this->actingAs(srActor(['service_requests.evaluate'], $subgestor->id))
        ->postJson("/api/admin/service-requests/{$id}/approve")->assertOk();

    $gestorItem = $this->actingAs(srActor(['service_requests.read'], $approval->organization_id))
        ->getJson("/api/admin/service-requests/{$id}")->assertOk()
        ->json('service_request.items.0.waste_treatment_approval');

    foreach (array_keys($gestorItem) as $key) {
        expect(str_starts_with($key, 'intermediary_'))->toBeFalse("El Gestor destino no debe recibir {$key}");
    }

    $this->actingAs(srActor(['service_requests.read'], $subgestor->id))
        ->getJson("/api/admin/service-requests/{$id}")->assertOk()
        ->assertJsonPath('service_request.items.0.waste_treatment_approval.intermediary_unit_price', '555.55');
});
