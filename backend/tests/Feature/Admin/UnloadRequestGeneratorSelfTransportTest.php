<?php

use App\Models\Branch;
use App\Models\BranchWasteExclusion;
use App\Models\BusinessRole;
use App\Models\CarteraStatus;
use App\Models\Department;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Municipality;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\OrganizationCarteraStatus;
use App\Models\PlantReceptionSchedule;
use App\Models\PlantReceptionScheduleNotificationRecipient;
use App\Models\SecurityLog;
use App\Models\SubgestorGestorRelationship;
use App\Models\TransportPersonnel;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Notifications\ReceptionScheduleNotification;
use App\Services\UnloadRequestWorkflowService;
use App\Services\WasteEligibilityService;
use Carbon\Carbon;
use Database\Seeders\BusinessRoleSeeder;
use Database\Seeders\CarteraStatusSeeder;
use Database\Seeders\MeasurementUnitSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;
use Database\Seeders\UnloadRequestWorkflowSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Spec 009 -- solicitud de descargue creada por el Generador (autotransporte,
// D-RCP-02). Cadena del quickstart: G (Generador) con vínculo a A (Gestor) y a
// S (Subgestor); S con vínculo a B (Gestor). Helpers propios con prefijo
// `gst` (no se reutilizan los de UnloadRequestControllerTest).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PermissionSeeder::class);
    $this->seed(RolePermissionSeeder::class);
    $this->seed(BusinessRoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(UnloadRequestWorkflowSeeder::class);
    $this->seed(CarteraStatusSeeder::class);
    $this->seed(MeasurementUnitSeeder::class);
});

function gstOrganization(string $businessRoleCode): Organization
{
    $organization = Organization::factory()->create();

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::query()->where('code', $businessRoleCode)->firstOrFail()->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization->fresh();
}

/**
 * Actor con el rol de sistema REAL que cubre `$codes` (LOGÍSTICA u
 * OPERACIONES), igual que en producción.
 *
 * @param  list<string>  $codes
 */
function gstActor(array $codes, ?int $tenantOrganizationId): User
{
    return actorWithSeededRoles(seededTransportSideRoleCodesFor($codes), $tenantOrganizationId);
}

/**
 * Solicitud manual del Generador hacia `$target`, con sede receptora
 * `$receivingBranch`. Se arma directo en BD: la creación por API es la US1.
 */
function gstRequest(Organization $generator, Organization $target, Branch $receivingBranch, string $statusCode = 'SUBMITTED'): UnloadRequest
{
    $request = UnloadRequest::factory()->create([
        'tenant_organization_id' => $generator->id,
        'carrier_organization_id' => $generator->id,
        'receiving_branch_id' => $receivingBranch->id,
        'origin_branch_id' => Branch::factory()->create(['organization_id' => $generator->id])->id,
        'service_modality' => UnloadRequest::MODALITY_SELF_TRANSPORT,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $statusCode)->value('id'),
    ]);

    $request->forceFill(['target_organization_id' => $target->id])->save();

    return $request->fresh();
}

// ---- Visibilidad por destinatario (T012, R14, FR-024) ----

test('spec 009 R14: index muestra al destinatario (Subgestor) una solicitud con sede de su Gestor', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $gestorBranch = Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id]);
    $request = gstRequest($generator, $subgestor, $gestorBranch);

    $this->actingAs(gstActor(['unload_requests.read'], $subgestor->id))
        ->getJson('/api/admin/unload-requests')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $request->id)
        ->assertJsonPath('data.0.target_organization.id', $subgestor->id)
        ->assertJsonPath('data.0.pending_decider_organization_id', $subgestor->id);
});

test('spec 009 R14: show muestra al destinatario el detalle con destinatario, sede de origen y decisor pendiente', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $gestorBranch = Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id]);
    $request = gstRequest($generator, $subgestor, $gestorBranch);

    $this->actingAs(gstActor(['unload_requests.read'], $subgestor->id))
        ->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('unload_request.target_organization.id', $subgestor->id)
        ->assertJsonPath('unload_request.target_organization.legal_name', $subgestor->legal_name)
        ->assertJsonPath('unload_request.origin_branch.id', $request->origin_branch_id)
        ->assertJsonPath('unload_request.pending_decider_organization_id', $subgestor->id)
        ->assertJsonPath('unload_request.intermediary_decided_by', null);
});

test('spec 009 FR-024: el Gestor de la sede receptora ve la solicitud desde que se envía', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $gestor = gstOrganization('GESTOR');
    $request = gstRequest($generator, $subgestor, Branch::factory()->create(['organization_id' => $gestor->id]));

    $this->actingAs(gstActor(['unload_requests.read'], $gestor->id))
        ->getJson('/api/admin/unload-requests')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $request->id);
});

test('spec 009 R14: el Generador (transportador) ve su solicitud con el destinatario', function () {
    $generator = gstOrganization('GENERATOR');
    $gestor = gstOrganization('GESTOR');
    gstRequest($generator, $gestor, Branch::factory()->create(['organization_id' => $gestor->id]), 'DRAFT');

    $this->actingAs(gstActor(['unload_requests.read'], $generator->id))
        ->getJson('/api/admin/unload-requests')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.target_organization.id', $gestor->id);
});

test('spec 009 R14: un tercero sin relación no ve la solicitud en index y recibe 403 en show', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $request = gstRequest($generator, $subgestor, Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id]));
    $outsider = gstActor(['unload_requests.read'], gstOrganization('GESTOR')->id);

    $this->actingAs($outsider)
        ->getJson('/api/admin/unload-requests')
        ->assertOk()
        ->assertJsonPath('total', 0);

    $this->actingAs($outsider)
        ->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertForbidden();
});

// Hallazgo ALTO (especialista-seguridad, 2026-07-20): un actor sin tenant no
// puede comparar contra NULL. La columna nueva también es NULLABLE.
test('spec 009 R14: el actor sin tenant sigue con lista vacía aunque haya solicitudes sin destinatario ni transportador', function () {
    UnloadRequest::factory()->create([
        'carrier_organization_id' => null,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id'),
    ]);

    $this->actingAs(gstActor(['unload_requests.read'], null))
        ->getJson('/api/admin/unload-requests')
        ->assertOk()
        ->assertJsonPath('total', 0);
});

test('spec 009 R3: index acepta el filtro status=INTERMEDIARY_APPROVED', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $gestorBranch = Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id]);
    $pending = gstRequest($generator, $subgestor, $gestorBranch, 'INTERMEDIARY_APPROVED');
    gstRequest($generator, $subgestor, $gestorBranch, 'SUBMITTED');

    $this->actingAs(gstActor(['unload_requests.read'], $subgestor->id))
        ->getJson('/api/admin/unload-requests?status=INTERMEDIARY_APPROVED')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $pending->id)
        ->assertJsonPath('data.0.unload_request_status.code', 'INTERMEDIARY_APPROVED');
});

// T044e (revisión de seguridad): el primer paso se muestra con la
// organización destinataria y la fecha, sin el usuario que lo aprobó.
test('spec 009 R3: show da la fecha del primer paso cuando el Subgestor ya aprobó, sin el usuario', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $request = gstRequest($generator, $subgestor, Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id]), 'INTERMEDIARY_APPROVED');
    $subgestorUser = User::factory()->create(['tenant_organization_id' => $subgestor->id]);
    $request->forceFill(['intermediary_decided_by' => $subgestorUser->id, 'intermediary_decided_at' => now()])->save();

    $response = $this->actingAs(gstActor(['unload_requests.read'], $generator->id))
        ->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('unload_request.target_organization.id', $subgestor->id);

    expect($response->json('unload_request'))->not->toHaveKey('intermediary_decided_by')
        ->and($response->json('unload_request.intermediary_decided_at'))->not->toBeNull();
});

// =====================================================================
// US1 -- el Generador crea y envía una solicitud de descargue a un Gestor
// =====================================================================

function gstLink(Organization $generator, Organization $counterparty, string $role = 'GESTOR'): void
{
    if ($role === 'GESTOR') {
        GeneratorGestorRelationship::query()->create([
            'generator_organization_id' => $generator->id,
            'gestor_organization_id' => $counterparty->id,
        ]);

        return;
    }

    GeneratorSubgestorRelationship::query()->create([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $counterparty->id,
    ]);
}

/** Residuo APR del Generador con evaluación directa técnicamente completa del Gestor. */
function gstEligibleWaste(Organization $generator, Organization $gestor, array $wasteAttributes = []): Waste
{
    $waste = Waste::factory()->create([
        'status' => Waste::STATUS_APPROVED,
        'organization_id' => $generator->id,
        ...$wasteAttributes,
    ]);

    WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
    ]);

    return $waste;
}

/**
 * Escenario 1 del quickstart: G vinculado a A, residuo de G aprobado por A,
 * sede propia de G, sede de A, vehículo y conductor activos de G.
 *
 * @return array{generator: Organization, gestor: Organization, originBranch: Branch, receivingBranch: Branch, waste: Waste, vehicle: Vehicle, personnel: TransportPersonnel}
 */
function gstScenario(): array
{
    $generator = gstOrganization('GENERATOR');
    $gestor = gstOrganization('GESTOR');
    gstLink($generator, $gestor);

    return [
        'generator' => $generator,
        'gestor' => $gestor,
        'originBranch' => Branch::factory()->create(['organization_id' => $generator->id]),
        'receivingBranch' => Branch::factory()->create(['organization_id' => $gestor->id]),
        'waste' => gstEligibleWaste($generator, $gestor),
        'vehicle' => Vehicle::factory()->create(['organization_id' => $generator->id]),
        'personnel' => TransportPersonnel::factory()->create(['organization_id' => $generator->id]),
    ];
}

function gstPayload(array $scenario, array $overrides = [], array $itemOverrides = []): array
{
    return array_replace([
        'target_organization_id' => $scenario['gestor']->id,
        'receiving_branch_id' => $scenario['receivingBranch']->id,
        'origin_branch_id' => $scenario['originBranch']->id,
        'estimated_arrival_at' => now()->addDays(2)->toIso8601String(),
        'priority' => 'NORMAL',
        'items' => [array_replace([
            'waste_id' => $scenario['waste']->id,
            'requested_quantity' => 120.5,
            'unit_of_measure' => 'KG',
            'packaging_type' => 'Caneca',
        ], $itemOverrides)],
    ], $overrides);
}

function gstCarrierActor(array $scenario): User
{
    return gstActor(['unload_requests.read', 'unload_requests.create', 'unload_requests.update'], $scenario['generator']->id);
}

/** Crea el Borrador por la API y lo devuelve. */
function gstDraft(array $scenario, array $overrides = []): UnloadRequest
{
    $response = test()->actingAs(gstCarrierActor($scenario))
        ->postJson('/api/admin/unload-requests', gstPayload($scenario, $overrides))
        ->assertCreated();

    return UnloadRequest::query()->findOrFail($response->json('unload_request.id'));
}

/** Borrador con vehículo y conductor, enviado por la API. */
function gstSubmitted(array $scenario): UnloadRequest
{
    $request = gstDraft($scenario, [
        'vehicle_id' => $scenario['vehicle']->id,
        'transport_personnel_id' => $scenario['personnel']->id,
    ]);

    test()->actingAs(gstCarrierActor($scenario))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertOk();

    return $request->fresh();
}

function gstBlockCartera(Organization $generator, Organization $counterparty): void
{
    OrganizationCarteraStatus::query()->create([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $counterparty->id,
        'cartera_status_id' => CarteraStatus::query()->where('code', 'EN_COBRO')->value('id'),
        'is_active' => true,
    ]);
}

// ---- T014: GET unload-requests/counterparties (FR-003, R9) ----

test('spec 009 FR-003: counterparties lista solo los Gestores y Subgestores con vínculo activo, con role y cartera_blocked', function () {
    $generator = gstOrganization('GENERATOR');
    $gestor = gstOrganization('GESTOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $revoked = gstOrganization('GESTOR');
    gstLink($generator, $gestor);
    gstLink($generator, $subgestor, 'SUBGESTOR');
    gstLink($generator, $revoked);
    GeneratorGestorRelationship::query()->where('gestor_organization_id', $revoked->id)->update(['is_active' => false]);
    gstOrganization('GESTOR');
    gstBlockCartera($generator, $subgestor);

    $response = $this->actingAs(gstActor(['unload_requests.create'], $generator->id))
        ->getJson('/api/admin/unload-requests/counterparties')
        ->assertOk();

    $counterparties = collect($response->json('counterparties'))->keyBy('id');

    expect($counterparties->keys()->sort()->values()->all())->toBe(collect([$gestor->id, $subgestor->id])->sort()->values()->all())
        ->and($counterparties[$gestor->id])->toMatchArray(['legal_name' => $gestor->legal_name, 'tax_id' => $gestor->tax_id, 'role' => 'GESTOR', 'cartera_blocked' => false])
        ->and($counterparties[$subgestor->id])->toMatchArray(['role' => 'SUBGESTOR', 'cartera_blocked' => true]);
});

test('spec 009 R9: counterparties exige unload_requests.create', function () {
    $generator = gstOrganization('GENERATOR');

    $this->actingAs(gstActor(['unload_requests.decide'], $generator->id))
        ->getJson('/api/admin/unload-requests/counterparties')
        ->assertForbidden();
});

test('spec 009 R9: el personal de EcoLink consulta los destinatarios de un Generador con organization_id', function () {
    $generator = gstOrganization('GENERATOR');
    $gestor = gstOrganization('GESTOR');
    gstLink($generator, $gestor);
    $platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $platform->id))
        ->getJson("/api/admin/unload-requests/counterparties?organization_id={$generator->id}")
        ->assertOk()
        ->assertJsonCount(1, 'counterparties')
        ->assertJsonPath('counterparties.0.id', $gestor->id);
});

// ---- T015: GET unload-requests/receiving-branches, destinatario Gestor (FR-004, FR-005, R8) ----

test('spec 009 FR-004/FR-005: receiving-branches da un solo grupo con las sedes activas del Gestor, con dirección, municipio y departamento', function () {
    $s = gstScenario();
    $department = Department::factory()->create();
    $municipality = Municipality::factory()->create(['department_id' => $department->id]);
    $s['receivingBranch']->forceFill(['address' => 'Cra 1 # 2-3', 'department_id' => $department->id, 'municipality_id' => $municipality->id])->save();
    Branch::factory()->create(['organization_id' => $s['gestor']->id, 'is_active' => false]);
    Branch::factory()->create(['organization_id' => $s['gestor']->id, 'status' => 'INACTIVE']);
    Branch::factory()->create(['organization_id' => $s['gestor']->id])->delete();

    $response = $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/receiving-branches?target_organization_id={$s['gestor']->id}")
        ->assertOk()
        ->assertJsonCount(1, 'groups')
        ->assertJsonPath('groups.0.organization.id', $s['gestor']->id)
        ->assertJsonPath('groups.0.organization.legal_name', $s['gestor']->legal_name)
        ->assertJsonPath('groups.0.organization.role', 'GESTOR')
        ->assertJsonPath('groups.0.organization.is_target', true)
        ->assertJsonCount(1, 'groups.0.branches');

    expect($response->json('groups.0.branches.0'))->toMatchArray([
        'id' => $s['receivingBranch']->id,
        'name' => $s['receivingBranch']->name,
        'address' => 'Cra 1 # 2-3',
        'municipality' => ['id' => $municipality->id, 'name' => $municipality->name],
        'department' => ['id' => $department->id, 'name' => $department->name],
    ]);
});

test('spec 009 FR-003: receiving-branches responde 422 si el destinatario no está vinculado', function () {
    $s = gstScenario();
    $stranger = gstOrganization('GESTOR');
    Branch::factory()->create(['organization_id' => $stranger->id]);

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/receiving-branches?target_organization_id={$stranger->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_organization_id');
});

// ---- T016: GET unload-requests/eligible-wastes (FR-009) ----

test('spec 009 FR-009: eligible-wastes da los residuos aprobados para el destinatario, con sus tratamientos', function () {
    $s = gstScenario();
    gstEligibleWaste($s['generator'], gstOrganization('GESTOR'));
    Waste::factory()->create(['organization_id' => $s['generator']->id, 'status' => Waste::STATUS_IN_REVIEW]);

    $response = $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$s['gestor']->id}&origin_branch_id={$s['originBranch']->id}")
        ->assertOk()
        ->assertJsonCount(1, 'wastes')
        ->assertJsonPath('wastes.0.waste.id', $s['waste']->id)
        ->assertJsonPath('wastes.0.waste.name', $s['waste']->name);

    expect($response->json('wastes.0.treatments'))->toBeArray()->toHaveCount(1)
        ->and($response->json('wastes.0'))->not->toHaveKey('approvals');
});

test('spec 009 FR-009 (spec 005): eligible-wastes omite los residuos excluidos de la sede de origen', function () {
    $s = gstScenario();
    BranchWasteExclusion::factory()->create([
        'organization_id' => $s['generator']->id,
        'branch_id' => $s['originBranch']->id,
        'waste_id' => $s['waste']->id,
    ]);

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$s['gestor']->id}&origin_branch_id={$s['originBranch']->id}")
        ->assertOk()
        ->assertJsonCount(0, 'wastes');
});

test('spec 009 FR-008: eligible-wastes responde 422 si la sede de origen no es propia', function () {
    $s = gstScenario();

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$s['gestor']->id}&origin_branch_id={$s['receivingBranch']->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('origin_branch_id');
});

test('spec 009 FR-003: eligible-wastes responde 422 si el destinatario no está vinculado', function () {
    $s = gstScenario();
    $stranger = gstOrganization('GESTOR');

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$stranger->id}&origin_branch_id={$s['originBranch']->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_organization_id');
});

test('spec 009 FR-011: eligible-wastes con una sede receptora ajena al destinatario responde 422', function () {
    $s = gstScenario();
    $foreignBranch = Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id]);

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$s['gestor']->id}&origin_branch_id={$s['originBranch']->id}&receiving_branch_id={$foreignBranch->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('receiving_branch_id');
});

// ---- T017: POST unload-requests (FR-003 a FR-016a, R5) ----

test('spec 009 FR-015/R5: store crea el Borrador en SELF_TRANSPORT con el Generador como transportador y el destinatario guardado', function () {
    $s = gstScenario();

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, [
            'service_modality' => UnloadRequest::MODALITY_COLLECTION,
            'carrier_organization_id' => $s['gestor']->id,
            'manifest_load_id' => 999,
            'transport_schedule_id' => 999,
        ]))
        ->assertCreated()
        ->assertJsonPath('unload_request.unload_request_status.code', 'DRAFT')
        ->assertJsonPath('unload_request.service_modality', UnloadRequest::MODALITY_SELF_TRANSPORT)
        ->assertJsonPath('unload_request.carrier_organization_id', $s['generator']->id)
        ->assertJsonPath('unload_request.target_organization.id', $s['gestor']->id)
        ->assertJsonPath('unload_request.origin_branch_id', $s['originBranch']->id)
        ->assertJsonPath('unload_request.manifest_load_id', null)
        ->assertJsonPath('unload_request.transport_schedule_id', null)
        ->assertJsonPath('unload_request.items.0.waste_id', $s['waste']->id)
        ->assertJsonPath('unload_request.items.0.unit_of_measure', 'KG')
        ->assertJsonPath('unload_request.items.0.packaging_type', 'Caneca');

    $request = UnloadRequest::query()->findOrFail($response->json('unload_request.id'));

    expect($request->tenant_organization_id)->toBe($s['generator']->id)
        ->and($request->target_organization_id)->toBe($s['gestor']->id)
        ->and((float) $request->items()->first()->requested_quantity)->toBe(120.5);

    expect(SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_CREATED')->exists())->toBeTrue();
});

test('spec 009 R4: un usuario con solo ADMINISTRADOR puede crear la solicitud', function () {
    $s = gstScenario();

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $s['generator']->id))
        ->postJson('/api/admin/unload-requests', gstPayload($s))
        ->assertCreated();
});

dataset('store: reglas que fallan con su clave', [
    'destinatario no vinculado (FR-003)' => [fn (array $s) => ['target_organization_id' => gstOrganization('GESTOR')->id], fn (array $s) => [], 'target_organization_id'],
    'sede receptora de otra organización (FR-005)' => [fn (array $s) => ['receiving_branch_id' => Branch::factory()->create(['organization_id' => gstOrganization('GESTOR')->id])->id], fn (array $s) => [], 'receiving_branch_id'],
    'sede receptora inactiva (FR-004)' => [fn (array $s) => ['receiving_branch_id' => Branch::factory()->create(['organization_id' => $s['gestor']->id, 'is_active' => false])->id], fn (array $s) => [], 'receiving_branch_id'],
    'sede de origen ajena (FR-008)' => [fn (array $s) => ['origin_branch_id' => $s['receivingBranch']->id], fn (array $s) => [], 'origin_branch_id'],
    'sede de origen inactiva (FR-008)' => [fn (array $s) => ['origin_branch_id' => Branch::factory()->create(['organization_id' => $s['generator']->id, 'status' => 'INACTIVE'])->id], fn (array $s) => [], 'origin_branch_id'],
    'sin sede de origen (FR-008)' => [fn (array $s) => ['origin_branch_id' => null], fn (array $s) => [], 'origin_branch_id'],
    'residuo ajeno (FR-009)' => [fn (array $s) => [], fn (array $s) => ['waste_id' => gstEligibleWaste(gstOrganization('GENERATOR'), $s['gestor'])->id], 'items.0.waste_id'],
    'residuo no elegible para el destinatario (FR-009)' => [fn (array $s) => [], fn (array $s) => ['waste_id' => gstEligibleWaste($s['generator'], gstOrganization('GESTOR'))->id], 'items.0.waste_id'],
    'residuo no aprobado (FR-009)' => [fn (array $s) => [], fn (array $s) => ['waste_id' => Waste::factory()->create(['organization_id' => $s['generator']->id, 'status' => Waste::STATUS_IN_REVIEW])->id], 'items.0.waste_id'],
    'cantidad 0 (FR-012)' => [fn (array $s) => [], fn (array $s) => ['requested_quantity' => 0], 'items.0.requested_quantity'],
    'sin unidad (FR-012)' => [fn (array $s) => [], fn (array $s) => ['unit_of_measure' => null], 'items.0.unit_of_measure'],
    'unidad inexistente (FR-012)' => [fn (array $s) => [], fn (array $s) => ['unit_of_measure' => 'NOPE'], 'items.0.unit_of_measure'],
    'fecha estimada en el pasado (FR-013)' => [fn (array $s) => ['estimated_arrival_at' => now()->subDay()->toIso8601String()], fn (array $s) => [], 'estimated_arrival_at'],
    'vehículo de otra organización (FR-014)' => [fn (array $s) => ['vehicle_id' => Vehicle::factory()->create(['organization_id' => $s['gestor']->id])->id], fn (array $s) => [], 'vehicle_id'],
    'vehículo inactivo (FR-014, R10)' => [fn (array $s) => ['vehicle_id' => Vehicle::factory()->create(['organization_id' => $s['generator']->id, 'is_active' => false])->id], fn (array $s) => [], 'vehicle_id'],
    'vehículo fuera de operación (FR-014, R10)' => [fn (array $s) => ['vehicle_id' => Vehicle::factory()->create(['organization_id' => $s['generator']->id, 'operational_status' => 'MAINTENANCE'])->id], fn (array $s) => [], 'vehicle_id'],
    'conductor de otra organización (FR-014)' => [fn (array $s) => ['transport_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $s['gestor']->id])->id], fn (array $s) => [], 'transport_personnel_id'],
    'conductor inactivo (FR-014)' => [fn (array $s) => ['transport_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $s['generator']->id, 'is_active' => false])->id], fn (array $s) => [], 'transport_personnel_id'],
]);

test('spec 009 FR-016: store responde 422 con la clave del campo que falla', function (Closure $header, Closure $item, string $errorKey) {
    $s = gstScenario();

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, $header($s), $item($s)))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorKey);

    expect(UnloadRequest::query()->count())->toBe(0);
})->with('store: reglas que fallan con su clave');

test('spec 009 R10: store rechaza un vehículo eliminado de la propia organización', function () {
    $s = gstScenario();
    $s['vehicle']->delete();

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, ['vehicle_id' => $s['vehicle']->id]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('vehicle_id');
});

test('spec 009 FR-009 (spec 005): store rechaza un residuo excluido de la sede de origen con el mensaje de la spec 005', function () {
    $s = gstScenario();
    BranchWasteExclusion::factory()->create([
        'organization_id' => $s['generator']->id,
        'branch_id' => $s['originBranch']->id,
        'waste_id' => $s['waste']->id,
    ]);

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.waste_id');

    expect($response->json('errors')['items.0.waste_id'][0])->toContain('está excluido de la sede');
});

test('spec 009 FR-016a: store responde 422 sobre target_organization_id si la cartera Generador-destinatario bloquea', function () {
    $s = gstScenario();
    gstBlockCartera($s['generator'], $s['gestor']);

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_organization_id');

    expect($response->json('errors.target_organization_id.0'))
        ->toBe('No es posible crear solicitudes de descargue para esta organización: el estado de cartera actual las bloquea.');
});

test('spec 009 FR-014: store acepta un vehículo y un conductor propios activos', function () {
    $s = gstScenario();

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, [
            'vehicle_id' => $s['vehicle']->id,
            'transport_personnel_id' => $s['personnel']->id,
        ]))
        ->assertCreated()
        ->assertJsonPath('unload_request.vehicle_id', $s['vehicle']->id)
        ->assertJsonPath('unload_request.transport_personnel_id', $s['personnel']->id);
});

test('spec 009 FR-013: store acepta la solicitud sin fecha estimada', function () {
    $s = gstScenario();

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, ['estimated_arrival_at' => null]))
        ->assertCreated();
});

test('spec 009: store exige unload_requests.create', function () {
    $s = gstScenario();

    $this->actingAs(gstActor(['unload_requests.decide'], $s['generator']->id))
        ->postJson('/api/admin/unload-requests', gstPayload($s))
        ->assertForbidden();
});

// ---- T018: PUT y DELETE unload-requests/{id} (FR-018, R11) ----

test('spec 009 FR-018: PUT reemplaza cabecera e ítems del Borrador', function () {
    $s = gstScenario();
    $request = gstDraft($s);
    $otherWaste = gstEligibleWaste($s['generator'], $s['gestor']);
    $otherOrigin = Branch::factory()->create(['organization_id' => $s['generator']->id]);

    $payload = gstPayload($s, ['origin_branch_id' => $otherOrigin->id, 'vehicle_id' => $s['vehicle']->id]);
    $payload['items'] = [
        ['waste_id' => $otherWaste->id, 'requested_quantity' => 10, 'unit_of_measure' => 'TON'],
        ['waste_id' => $s['waste']->id, 'requested_quantity' => 5, 'unit_of_measure' => 'KG'],
    ];

    $this->actingAs(gstCarrierActor($s))
        ->putJson("/api/admin/unload-requests/{$request->id}", $payload)
        ->assertOk()
        ->assertJsonPath('unload_request.origin_branch_id', $otherOrigin->id)
        ->assertJsonPath('unload_request.vehicle_id', $s['vehicle']->id)
        ->assertJsonCount(2, 'unload_request.items')
        ->assertJsonPath('unload_request.items.0.waste_id', $otherWaste->id)
        ->assertJsonPath('unload_request.items.0.line_number', 1);

    expect($request->items()->count())->toBe(2)
        ->and(SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_UPDATED')->exists())->toBeTrue();
});

test('spec 009 FR-016: PUT aplica las mismas reglas que store', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstCarrierActor($s))
        ->putJson("/api/admin/unload-requests/{$request->id}", gstPayload($s, [], ['requested_quantity' => 0]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.requested_quantity');

    expect($request->items()->count())->toBe(1);
});

test('spec 009 FR-018: PUT responde 403 a otra organización', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstActor(['unload_requests.update'], $s['gestor']->id))
        ->putJson("/api/admin/unload-requests/{$request->id}", gstPayload($s))
        ->assertForbidden();
});

test('spec 009 FR-018: PUT y DELETE responden 422 fuera de Borrador', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    $this->actingAs(gstCarrierActor($s))
        ->putJson("/api/admin/unload-requests/{$request->id}", gstPayload($s))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unload_request_status');

    $this->actingAs(gstCarrierActor($s))
        ->deleteJson("/api/admin/unload-requests/{$request->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unload_request_status');

    expect($request->fresh())->not->toBeNull();
});

test('spec 009 FR-018: DELETE hace soft delete del Borrador', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstCarrierActor($s))
        ->deleteJson("/api/admin/unload-requests/{$request->id}")
        ->assertNoContent();

    expect(UnloadRequest::query()->find($request->id))->toBeNull()
        ->and(UnloadRequest::withTrashed()->find($request->id))->not->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_DELETED')->exists())->toBeTrue();
});

test('spec 009 FR-018: DELETE responde 403 a otra organización', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstActor(['unload_requests.update'], $s['gestor']->id))
        ->deleteJson("/api/admin/unload-requests/{$request->id}")
        ->assertForbidden();
});

// ---- T019: submit (FR-017) ----

test('spec 009 FR-017: submit responde 422 sin vehículo y sin conductor', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['vehicle_id', 'transport_personnel_id']);

    expect($request->fresh()->unloadRequestStatus->code)->toBe('DRAFT');
});

test('spec 009 FR-017: submit con vehículo y conductor válidos deja la solicitud Enviada y el Gestor la ve', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    expect($request->unloadRequestStatus->code)->toBe('SUBMITTED')
        ->and($request->submitted_at)->not->toBeNull();

    $this->actingAs(gstActor(['unload_requests.read'], $s['gestor']->id))
        ->getJson('/api/admin/unload-requests')
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.pending_decider_organization_id', $s['gestor']->id);
});

dataset('submit: revalidación', [
    'residuo que dejó de estar APR' => [fn (array $s) => $s['waste']->forceFill(['status' => Waste::STATUS_IN_REVIEW])->save(), 'items.0.waste_id'],
    'vínculo con el destinatario revocado' => [fn (array $s) => GeneratorGestorRelationship::query()->where('gestor_organization_id', $s['gestor']->id)->update(['is_active' => false]), 'target_organization_id'],
    'cartera bloqueada (FR-016a)' => [fn (array $s) => gstBlockCartera($s['generator'], $s['gestor']), 'target_organization_id'],
    'vehículo que dejó de estar activo' => [fn (array $s) => $s['vehicle']->forceFill(['is_active' => false])->save(), 'vehicle_id'],
    'conductor que dejó de estar activo' => [fn (array $s) => $s['personnel']->forceFill(['is_active' => false])->save(), 'transport_personnel_id'],
    'residuo excluido de la sede de origen' => [fn (array $s) => BranchWasteExclusion::factory()->create(['organization_id' => $s['generator']->id, 'branch_id' => $s['originBranch']->id, 'waste_id' => $s['waste']->id]), 'items.0.waste_id'],
]);

test('spec 009 FR-017: submit revalida y no envía si algo dejó de cumplirse', function (Closure $breakIt, string $errorKey) {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);

    $breakIt($s);

    $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorKey);

    expect($request->fresh()->unloadRequestStatus->code)->toBe('DRAFT');
})->with('submit: revalidación');

test('spec 009 R4: un usuario con solo ADMINISTRADOR puede enviar', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $s['generator']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'SUBMITTED');
});

// ---- T020: decisión en un paso (FR-019, FR-023) ----

test('spec 009 FR-019: el Gestor dueño de la sede aprueba en un paso', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    $this->actingAs(gstActor(['unload_requests.decide'], $s['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'APPROVED');
});

test('spec 009 FR-019: el Gestor dueño de la sede rechaza con motivo', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    $this->actingAs(gstActor(['unload_requests.decide'], $s['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'Sin cupo esta semana'])
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'REJECTED');

    expect($request->fresh()->rejection_reason)->toBe('Sin cupo esta semana');
});

test('spec 009 R4: un usuario con solo ADMINISTRADOR del Gestor puede decidir', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $s['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'APPROVED');
});

test('spec 009 FR-019: el Generador no decide su propia solicitud', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $s['generator']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertForbidden();
});

test('spec 009 FR-023: no se aprueba si se revocó el vínculo Generador-Gestor; rechazar sí se permite', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);
    GeneratorGestorRelationship::query()->where('gestor_organization_id', $s['gestor']->id)->update(['is_active' => false]);
    $gestorActor = gstActor(['unload_requests.decide'], $s['gestor']->id);

    $this->actingAs($gestorActor)
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_organization_id');

    expect($request->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED');

    $this->actingAs($gestorActor)
        ->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'Vínculo terminado'])
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'REJECTED');
});

// =====================================================================
// US2 / US3 -- el Generador lleva residuos a un Subgestor
// =====================================================================

/**
 * Residuo APR de G evaluado por `$gestor` en cadena con `$subgestor`
 * (reenviado o delegado), con las dos técnicas aprobadas (spec 008).
 */
function gstChainWaste(Organization $generator, Organization $subgestor, Organization $gestor, string $via = 'forwarded'): Waste
{
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED, 'organization_id' => $generator->id]);

    $approval = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        ($via === 'forwarded' ? 'forwarded_by_organization_id' : 'delegated_by_organization_id') => $subgestor->id,
    ]);
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    return $waste;
}

function gstLinkSubgestorGestor(Organization $subgestor, Organization $gestor, bool $active = true): void
{
    SubgestorGestorRelationship::query()->create([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $gestor->id,
    ])->forceFill(['is_active' => $active])->save();
}

/**
 * Cadena del quickstart: G vinculado a S; S vinculado a B. Un residuo de G
 * evaluado por B en cadena con S, sedes de S y de B, sede de origen,
 * vehículo y conductor de G.
 *
 * @return array{generator: Organization, subgestor: Organization, gestor: Organization, originBranch: Branch, subgestorBranch: Branch, gestorBranch: Branch, waste: Waste, vehicle: Vehicle, personnel: TransportPersonnel}
 */
function gstChainScenario(): array
{
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    $gestor = gstOrganization('GESTOR');
    gstLink($generator, $subgestor, 'SUBGESTOR');
    gstLinkSubgestorGestor($subgestor, $gestor);

    return [
        'generator' => $generator,
        'subgestor' => $subgestor,
        'gestor' => $gestor,
        'originBranch' => Branch::factory()->create(['organization_id' => $generator->id]),
        'subgestorBranch' => Branch::factory()->create(['organization_id' => $subgestor->id]),
        'gestorBranch' => Branch::factory()->create(['organization_id' => $gestor->id]),
        'waste' => gstChainWaste($generator, $subgestor, $gestor),
        'vehicle' => Vehicle::factory()->create(['organization_id' => $generator->id]),
        'personnel' => TransportPersonnel::factory()->create(['organization_id' => $generator->id]),
    ];
}

function gstChainPayload(array $c, Branch $receivingBranch, array $overrides = []): array
{
    return array_replace([
        'target_organization_id' => $c['subgestor']->id,
        'receiving_branch_id' => $receivingBranch->id,
        'origin_branch_id' => $c['originBranch']->id,
        'items' => [['waste_id' => $c['waste']->id, 'requested_quantity' => 50, 'unit_of_measure' => 'KG']],
    ], $overrides);
}

/** Crea y envía por la API una solicitud de la cadena hacia `$receivingBranch`. */
function gstChainSubmitted(array $c, Branch $receivingBranch): UnloadRequest
{
    $actor = gstActor(['unload_requests.create', 'unload_requests.update'], $c['generator']->id);

    $response = test()->actingAs($actor)->postJson('/api/admin/unload-requests', gstChainPayload($c, $receivingBranch, [
        'vehicle_id' => $c['vehicle']->id,
        'transport_personnel_id' => $c['personnel']->id,
    ]))->assertCreated();

    $request = UnloadRequest::query()->findOrFail($response->json('unload_request.id'));
    test()->actingAs($actor)->postJson("/api/admin/unload-requests/{$request->id}/submit")->assertOk();

    return $request->fresh();
}

// ---- T034: US2, destinatario Subgestor en su propia sede ----

test('spec 009 US2: receiving-branches con un Subgestor sin Gestores vinculados da solo su grupo (is_target)', function () {
    $generator = gstOrganization('GENERATOR');
    $subgestor = gstOrganization('SUBGESTOR');
    gstLink($generator, $subgestor, 'SUBGESTOR');
    $branch = Branch::factory()->create(['organization_id' => $subgestor->id]);

    $this->actingAs(gstActor(['unload_requests.create'], $generator->id))
        ->getJson("/api/admin/unload-requests/receiving-branches?target_organization_id={$subgestor->id}")
        ->assertOk()
        ->assertJsonCount(1, 'groups')
        ->assertJsonPath('groups.0.organization.id', $subgestor->id)
        ->assertJsonPath('groups.0.organization.role', 'SUBGESTOR')
        ->assertJsonPath('groups.0.organization.is_target', true)
        ->assertJsonPath('groups.0.branches.0.id', $branch->id);
});

test('spec 009 US2 (FR-009): eligible-wastes con el Subgestor solo da los residuos atribuibles a él', function () {
    $c = gstChainScenario();
    gstEligibleWaste($c['generator'], $c['gestor']);

    $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$c['subgestor']->id}&origin_branch_id={$c['originBranch']->id}&receiving_branch_id={$c['subgestorBranch']->id}")
        ->assertOk()
        ->assertJsonCount(1, 'wastes')
        ->assertJsonPath('wastes.0.waste.id', $c['waste']->id);
});

test('spec 009 US2 (FR-019): en una sede del Subgestor decide el Subgestor en un paso', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['subgestorBranch']);

    expect($request->requiresIntermediaryApproval())->toBeFalse()
        ->and($request->pendingDeciderOrganizationId())->toBe($c['subgestor']->id);

    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'APPROVED');

    expect($request->fresh()->intermediary_decided_by)->toBeNull();
});

test('spec 009 US2 (FR-016a): con la cartera Generador-Subgestor bloqueada no se crea', function () {
    $c = gstChainScenario();
    gstBlockCartera($c['generator'], $c['subgestor']);

    $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->postJson('/api/admin/unload-requests', gstChainPayload($c, $c['subgestorBranch']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('target_organization_id');
});

// ---- T036: US3, sedes de los Gestores de la cadena (FR-006) ----

test('spec 009 FR-006: receiving-branches con un Subgestor suma un grupo por cada Gestor con vínculo activo', function () {
    $c = gstChainScenario();
    $revokedGestor = gstOrganization('GESTOR');
    gstLinkSubgestorGestor($c['subgestor'], $revokedGestor, active: false);
    Branch::factory()->create(['organization_id' => $revokedGestor->id]);
    Branch::factory()->create(['organization_id' => $c['gestor']->id, 'is_active' => false]);

    $response = $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->getJson("/api/admin/unload-requests/receiving-branches?target_organization_id={$c['subgestor']->id}")
        ->assertOk()
        ->assertJsonCount(2, 'groups')
        ->assertJsonPath('groups.0.organization.id', $c['subgestor']->id)
        ->assertJsonPath('groups.0.organization.is_target', true)
        ->assertJsonPath('groups.1.organization.id', $c['gestor']->id)
        ->assertJsonPath('groups.1.organization.legal_name', $c['gestor']->legal_name)
        ->assertJsonPath('groups.1.organization.role', 'GESTOR')
        ->assertJsonPath('groups.1.organization.is_target', false)
        ->assertJsonCount(1, 'groups.1.branches')
        ->assertJsonPath('groups.1.branches.0.id', $c['gestorBranch']->id);

    expect(json_encode($response->json()))->not->toContain($revokedGestor->legal_name);
});

test('spec 009 FR-005: con un Gestor como destinatario no se agregan grupos de cadena', function () {
    $s = gstScenario();
    $other = gstOrganization('GESTOR');
    gstLinkSubgestorGestor($s['gestor'], $other);
    Branch::factory()->create(['organization_id' => $other->id]);

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/receiving-branches?target_organization_id={$s['gestor']->id}")
        ->assertOk()
        ->assertJsonCount(1, 'groups');
});

// ---- T037: US3, filtro FR-010 ----

test('spec 009 FR-010: eligible-wastes con una sede del Gestor B solo da lo que B evaluó en cadena con S', function () {
    $c = gstChainScenario();
    $otherGestor = gstOrganization('GESTOR');
    gstLinkSubgestorGestor($c['subgestor'], $otherGestor);
    gstChainWaste($c['generator'], $c['subgestor'], $otherGestor);
    $delegated = gstChainWaste($c['generator'], $c['subgestor'], $c['gestor'], 'delegated');
    gstEligibleWaste($c['generator'], $c['gestor']);

    $response = $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$c['subgestor']->id}&origin_branch_id={$c['originBranch']->id}&receiving_branch_id={$c['gestorBranch']->id}")
        ->assertOk()
        ->assertJsonCount(2, 'wastes');

    expect(collect($response->json('wastes'))->pluck('waste.id')->sort()->values()->all())
        ->toBe(collect([$c['waste']->id, $delegated->id])->sort()->values()->all());
});

test('spec 009 FR-010: store con una sede de B rechaza un residuo de S evaluado por otro Gestor', function () {
    $c = gstChainScenario();
    $otherGestor = gstOrganization('GESTOR');
    gstLinkSubgestorGestor($c['subgestor'], $otherGestor);
    $foreign = gstChainWaste($c['generator'], $c['subgestor'], $otherGestor);

    $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->postJson('/api/admin/unload-requests', gstChainPayload($c, $c['gestorBranch'], [
            'items' => [['waste_id' => $foreign->id, 'requested_quantity' => 5, 'unit_of_measure' => 'KG']],
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.waste_id');
});

test('spec 009 FR-020: store con una sede de B crea una solicitud de dos pasos que decide primero S', function () {
    $c = gstChainScenario();

    $response = $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->postJson('/api/admin/unload-requests', gstChainPayload($c, $c['gestorBranch']))
        ->assertCreated()
        ->assertJsonPath('unload_request.target_organization.id', $c['subgestor']->id);

    expect(UnloadRequest::query()->findOrFail($response->json('unload_request.id'))->requiresIntermediaryApproval())->toBeTrue();
});

test('spec 009 FR-006: una sede de un Gestor con vínculo revocado no se acepta', function () {
    $c = gstChainScenario();
    SubgestorGestorRelationship::query()->where('gestor_organization_id', $c['gestor']->id)->update(['is_active' => false]);

    $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->postJson('/api/admin/unload-requests', gstChainPayload($c, $c['gestorBranch']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('receiving_branch_id');
});

// ---- T038: US3, aprobación en dos pasos ----

test('spec 009 SC-003: B no puede aprobar ni rechazar mientras falte el paso de S', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $gestorActor = gstActor(['unload_requests.decide'], $c['gestor']->id);

    $this->actingAs($gestorActor)->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertForbidden();
    $this->actingAs($gestorActor)->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'x'])->assertForbidden();

    expect($request->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED');
});

test('spec 009 FR-020/FR-021: S aprueba su paso y queda Pendiente del Gestor; luego B confirma y queda Aprobada', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $subgestorActor = gstActor(['unload_requests.decide'], $c['subgestor']->id);
    $gestorActor = gstActor(['unload_requests.decide'], $c['gestor']->id);

    $this->actingAs($subgestorActor)
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'INTERMEDIARY_APPROVED');

    $request->refresh();
    expect($request->intermediary_decided_by)->toBe($subgestorActor->id)
        ->and($request->intermediary_decided_at)->not->toBeNull()
        ->and($request->decided_by)->toBeNull()
        ->and($request->pendingDeciderOrganizationId())->toBe($c['gestor']->id);

    // S no decide el segundo paso.
    $this->actingAs($subgestorActor)->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertForbidden();
    $this->actingAs($subgestorActor)->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'x'])->assertForbidden();

    $this->actingAs($gestorActor)
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'APPROVED');

    expect($request->fresh()->decided_by)->toBe($gestorActor->id);
});

test('spec 009 FR-022: S rechaza en SUBMITTED con motivo', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);

    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'No hay cupo en la cadena'])
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'REJECTED');

    expect($request->fresh()->rejection_reason)->toBe('No hay cupo en la cadena');
});

test('spec 009 FR-022: B rechaza en INTERMEDIARY_APPROVED con motivo, y el Generador lo ve', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();

    $this->actingAs(gstActor(['unload_requests.decide'], $c['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'Planta en mantenimiento'])
        ->assertOk()
        ->assertJsonPath('unload_request.unload_request_status.code', 'REJECTED');

    $this->actingAs(gstActor(['unload_requests.read'], $c['generator']->id))
        ->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('unload_request.rejection_reason', 'Planta en mantenimiento');
});

test('spec 009 FR-023: con el vínculo S-B revocado no se aprueba en ningún paso; rechazar sí', function () {
    $c = gstChainScenario();
    $first = gstChainSubmitted($c, $c['gestorBranch']);
    $second = gstChainSubmitted($c, $c['gestorBranch']);
    $subgestorActor = gstActor(['unload_requests.decide'], $c['subgestor']->id);
    $gestorActor = gstActor(['unload_requests.decide'], $c['gestor']->id);
    $this->actingAs($subgestorActor)->postJson("/api/admin/unload-requests/{$second->id}/approve")->assertOk();

    SubgestorGestorRelationship::query()->where('gestor_organization_id', $c['gestor']->id)->update(['is_active' => false]);

    $this->actingAs($subgestorActor)->postJson("/api/admin/unload-requests/{$first->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('receiving_branch_id');
    $this->actingAs($gestorActor)->postJson("/api/admin/unload-requests/{$second->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('receiving_branch_id');

    $this->actingAs($subgestorActor)->postJson("/api/admin/unload-requests/{$first->id}/reject", ['rejection_reason' => 'Vínculo terminado'])->assertOk();
    $this->actingAs($gestorActor)->postJson("/api/admin/unload-requests/{$second->id}/reject", ['rejection_reason' => 'Vínculo terminado'])->assertOk();
});

test('spec 009 FR-023: con el vínculo Generador-Subgestor revocado B no confirma', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();

    GeneratorSubgestorRelationship::query()->where('subgestor_organization_id', $c['subgestor']->id)->update(['is_active' => false]);

    $this->actingAs(gstActor(['unload_requests.decide'], $c['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('target_organization_id');
});

test('spec 009 FR-027: aprobada en dos pasos, B propone la cita de recepción en su sede', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();
    $this->actingAs(gstActor(['unload_requests.decide'], $c['gestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();

    $this->actingAs(gstActor(['unload_requests.decide', 'plant_reception_schedules.manage'], $c['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/reception-schedule", [
            'scheduled_date' => now()->addDays(2)->toDateString(),
            'scheduled_start_at' => now()->addDays(2)->setTime(8, 0)->toIso8601String(),
            'scheduled_end_at' => now()->addDays(2)->setTime(10, 0)->toIso8601String(),
        ])
        ->assertCreated()
        ->assertJsonPath('plant_reception_schedule.receiving_branch_id', $c['gestorBranch']->id);
});

test('spec 009 R4: un usuario con solo ADMINISTRADOR decide los dos pasos', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $c['subgestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()->assertJsonPath('unload_request.unload_request_status.code', 'INTERMEDIARY_APPROVED');

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $c['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/approve")
        ->assertOk()->assertJsonPath('unload_request.unload_request_status.code', 'APPROVED');
});

// ---- T039: la excepción a la spec 006 (US8) queda solo en receiving-branches (FR-007, SC-004) ----

test('spec 009 FR-007/SC-004: los demás endpoints del Generador siguen sin nombrar al Gestor de su Subgestor', function () {
    $c = gstChainScenario();
    $generatorAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $c['generator']->id);
    $hiddenName = $c['gestor']->legal_name;

    $responses = [
        $this->actingAs($generatorAdmin)->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$c['subgestor']->id}")->assertOk(),
        $this->actingAs($generatorAdmin)->getJson("/api/admin/wastes/{$c['waste']->id}/treatment-approvals")->assertOk(),
        $this->actingAs($generatorAdmin)->getJson('/api/admin/treatment-approvals')->assertOk(),
        $this->actingAs($generatorAdmin)->getJson('/api/admin/unload-requests/counterparties')->assertOk(),
        $this->actingAs($generatorAdmin)->getJson("/api/admin/unload-requests/eligible-wastes?target_organization_id={$c['subgestor']->id}&origin_branch_id={$c['originBranch']->id}&receiving_branch_id={$c['gestorBranch']->id}")->assertOk(),
    ];

    foreach ($responses as $response) {
        expect($response->getContent())->not->toContain($hiddenName);
    }

    // Solo la pantalla de creación de descargue lo muestra (FR-006).
    expect($this->actingAs($generatorAdmin)
        ->getJson("/api/admin/unload-requests/receiving-branches?target_organization_id={$c['subgestor']->id}")
        ->assertOk()->getContent())->toContain($hiddenName);
});

// =====================================================================
// Fase 5b -- auxiliar opcional (decisión 13, FR-014a)
// =====================================================================

test('spec 009 FR-014a: store acepta un auxiliar propio, activo y distinto del conductor, y show lo carga', function () {
    $s = gstScenario();
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $s['generator']->id]);

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, [
            'transport_personnel_id' => $s['personnel']->id,
            'assistant_personnel_id' => $assistant->id,
        ]))
        ->assertCreated()
        ->assertJsonPath('unload_request.assistant_personnel_id', $assistant->id);

    $this->actingAs(gstCarrierActor($s))
        ->getJson("/api/admin/unload-requests/{$response->json('unload_request.id')}")
        ->assertOk()
        ->assertJsonPath('unload_request.assistant_personnel.id', $assistant->id)
        ->assertJsonPath('unload_request.assistant_personnel.person.id', $assistant->person_id);
});

dataset('auxiliar inválido', [
    'de otra organización' => [fn (array $s) => TransportPersonnel::factory()->create(['organization_id' => $s['gestor']->id])->id],
    'inactivo' => [fn (array $s) => TransportPersonnel::factory()->create(['organization_id' => $s['generator']->id, 'is_active' => false])->id],
    'igual al conductor' => [fn (array $s) => $s['personnel']->id],
]);

test('spec 009 FR-014a: store rechaza un auxiliar inválido sobre assistant_personnel_id', function (Closure $assistant) {
    $s = gstScenario();

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, [
            'transport_personnel_id' => $s['personnel']->id,
            'assistant_personnel_id' => $assistant($s),
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('assistant_personnel_id');

    expect($response->json('errors.assistant_personnel_id.0'))->toContain('auxiliar');
})->with('auxiliar inválido');

test('spec 009 FR-014a: update valida el auxiliar con las mismas reglas', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstCarrierActor($s))
        ->putJson("/api/admin/unload-requests/{$request->id}", gstPayload($s, [
            'transport_personnel_id' => $s['personnel']->id,
            'assistant_personnel_id' => $s['personnel']->id,
        ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('assistant_personnel_id');
});

test('spec 009 FR-014a: el auxiliar no es obligatorio para enviar, pero si quedó inactivo el envío falla', function () {
    $s = gstScenario();
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $s['generator']->id]);
    $withoutAssistant = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);
    $withAssistant = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id, 'assistant_personnel_id' => $assistant->id]);

    $this->actingAs(gstCarrierActor($s))->postJson("/api/admin/unload-requests/{$withoutAssistant->id}/submit")->assertOk();

    $assistant->forceFill(['is_active' => false])->save();

    $this->actingAs(gstCarrierActor($s))->postJson("/api/admin/unload-requests/{$withAssistant->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('assistant_personnel_id');
});

// =====================================================================
// T044 -- hallazgos de especialista-seguridad (T043)
// =====================================================================

/** Solicitud de la cadena (US3) aprobada en los dos pasos, lista para la cita. */
function gstChainApproved(array $c): UnloadRequest
{
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    test()->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();
    test()->actingAs(gstActor(['unload_requests.decide'], $c['gestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();

    return $request->fresh();
}

function gstScheduleActor(Organization $organization): User
{
    return gstActor(['plant_reception_schedules.read', 'plant_reception_schedules.manage'], $organization->id);
}

function gstSlot(): array
{
    return [
        'scheduled_date' => now()->addDays(3)->toDateString(),
        'scheduled_start_at' => now()->addDays(3)->setTime(9, 0)->toIso8601String(),
        'scheduled_end_at' => now()->addDays(3)->setTime(11, 0)->toIso8601String(),
    ];
}

/** Propone la cita como `$proposer` y devuelve el id de la franja. */
function gstPropose(UnloadRequest $request, User $proposer): int
{
    return test()->actingAs($proposer)
        ->postJson("/api/admin/unload-requests/{$request->id}/reception-schedule", gstSlot())
        ->assertCreated()
        ->json('plant_reception_schedule.id');
}

// ---- T044a (hallazgo A, decisión 14): ver vs. operar la cita ----

test('spec 009 decisión 14: receptionScheduleSideOf separa el lado que pide del que recibe', function () {
    $c = gstChainScenario();
    $request = gstChainApproved($c);
    $user = fn (Organization $organization) => User::factory()->create(['tenant_organization_id' => $organization->id]);

    expect($request->receptionScheduleSideOf($user($c['generator'])))->toBe(UnloadRequest::SIDE_REQUESTING)
        ->and($request->receptionScheduleSideOf($user($c['subgestor'])))->toBe(UnloadRequest::SIDE_REQUESTING)
        ->and($request->receptionScheduleSideOf($user($c['gestor'])))->toBe(UnloadRequest::SIDE_RECEIVING)
        ->and($request->receptionScheduleSideOf($user(gstOrganization('GESTOR'))))->toBeNull()
        ->and($request->receptionScheduleSideOf(User::factory()->create(['tenant_organization_id' => null])))->toBeNull();
});

// Spec 010 (decisión 10, FR-024): la decisión 14 de la spec 009 queda
// reemplazada -- solo la planta (el Gestor dueño de la sede) programa la cita;
// el Generador y el Subgestor ya no proponen, contraproponen, confirman ni
// reprograman. El Subgestor de la cadena ve la cita Programada en el detalle
// y en la agenda, y recibe el correo (decisiones 10 y 14 de la spec 010).

dataset('lado que pide', ['Generador' => ['generator'], 'Subgestor' => ['subgestor']]);

test('spec 010 decisión 10: el lado que pide (Generador o Subgestor) no crea la cita (403)', function (string $side) {
    $c = gstChainScenario();
    $request = gstChainApproved($c);

    $this->actingAs(gstScheduleActor($c[$side]))
        ->postJson("/api/admin/unload-requests/{$request->id}/reception-schedule", gstSlot())
        ->assertForbidden();
})->with('lado que pide');

test('spec 010 decisión 10: el Gestor dueño de la sede crea la cita en Borrador con su rol', function () {
    $c = gstChainScenario();
    $request = gstChainApproved($c);

    $scheduleId = gstPropose($request, gstScheduleActor($c['gestor']));

    expect(PlantReceptionSchedule::query()->findOrFail($scheduleId))
        ->proposed_by_role->toBe(PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR)
        ->status->toBe(PlantReceptionSchedule::STATUS_DRAFT);
});

test('spec 010 decisión 10, FR-024: el lado que pide no mueve, no notifica ni quita la cita (403)', function (string $side) {
    $c = gstChainScenario();
    $request = gstChainApproved($c);
    $scheduleId = gstPropose($request, gstScheduleActor($c['gestor']));
    Notification::fake();

    $this->actingAs(gstScheduleActor($c[$side]))->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", gstSlot())->assertForbidden();
    $this->actingAs(gstScheduleActor($c[$side]))->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/notify")->assertForbidden();
    $this->actingAs(gstScheduleActor($c[$side]))->deleteJson("/api/admin/plant-reception-schedules/{$scheduleId}")->assertForbidden();

    Notification::assertNothingSent();
})->with('lado que pide');

test('spec 009 decisión 14: un tercero sin relación recibe 403 al ver, crear y mover la cita', function () {
    $c = gstChainScenario();
    $request = gstChainApproved($c);
    $scheduleId = gstPropose($request, gstScheduleActor($c['gestor']));
    $outsider = gstScheduleActor(gstOrganization('GESTOR'));

    $this->actingAs($outsider)->getJson("/api/admin/unload-requests/{$request->id}/reception-schedule")->assertForbidden();
    $this->actingAs($outsider)->postJson("/api/admin/unload-requests/{$request->id}/reception-schedule", gstSlot())->assertForbidden();
    $this->actingAs($outsider)->patchJson("/api/admin/plant-reception-schedules/{$scheduleId}", gstSlot())->assertForbidden();
});

test('spec 010 decisiones 10 y 14: el Subgestor no ve el Borrador; notificada, la ve en el detalle y en la agenda y recibe el correo', function () {
    Notification::fake();
    $c = gstChainScenario();
    $request = gstChainApproved($c);
    $subgestorActor = gstScheduleActor($c['subgestor']);
    $scheduleId = gstPropose($request, gstScheduleActor($c['gestor']));
    $agenda = "/api/admin/plant-reception-schedules?receiving_branch_id={$c['gestorBranch']->id}";

    // FR-003: en Borrador, nada.
    $this->actingAs($subgestorActor)->getJson($agenda)->assertOk()->assertJsonCount(0, 'data');
    $this->actingAs($subgestorActor)->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()->assertJsonPath('unload_request.active_reception_schedule', null);

    $this->actingAs(gstScheduleActor($c['gestor']))->postJson("/api/admin/plant-reception-schedules/{$scheduleId}/notify")->assertOk();

    $this->actingAs($subgestorActor)->getJson($agenda)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $scheduleId);
    $this->actingAs($subgestorActor)->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('unload_request.active_reception_schedule.id', $scheduleId)
        ->assertJsonPath('unload_request.active_reception_schedule.status', PlantReceptionSchedule::STATUS_SCHEDULED);
    $this->actingAs($subgestorActor)->getJson("/api/admin/unload-requests/{$request->id}/reception-schedule")
        ->assertOk()->assertJsonPath('plant_reception_schedule.id', $scheduleId);

    // Decisión 14 (spec 010): figura como destinatario del Subgestor.
    $recipient = PlantReceptionScheduleNotificationRecipient::query()->where('user_id', $subgestorActor->id)->sole();
    expect($recipient->source)->toBe(PlantReceptionScheduleNotificationRecipient::SOURCE_INTERMEDIARY);
    Notification::assertSentOnDemand(ReceptionScheduleNotification::class, fn ($notification, $channels, $notifiable) => $notifiable->routes['mail'] === $subgestorActor->email);

    // Sin acciones: el historial de envíos es solo de la planta.
    $this->actingAs($subgestorActor)->getJson("/api/admin/plant-reception-schedules/{$scheduleId}/notifications")->assertForbidden();
});

// ---- T044b (hallazgo B, decisión 15, Ley 1581) ----

test('spec 009 decisión 15: show no expone datos personales del conductor ni del auxiliar, ni el vehículo completo', function () {
    $s = gstScenario();
    $assistant = TransportPersonnel::factory()->create(['organization_id' => $s['generator']->id]);
    foreach ([$s['personnel']->person, $assistant->person] as $person) {
        $person->forceFill([
            'birth_date' => '1990-01-01', 'gender' => 'M', 'email' => fake()->unique()->safeEmail(),
            'phone' => '3001234567', 'address' => 'Calle Privada 1',
        ])->save();
    }
    $request = gstDraft($s, [
        'vehicle_id' => $s['vehicle']->id,
        'transport_personnel_id' => $s['personnel']->id,
        'assistant_personnel_id' => $assistant->id,
    ]);
    $this->actingAs(gstCarrierActor($s))->postJson("/api/admin/unload-requests/{$request->id}/submit")->assertOk();

    $response = $this->actingAs(gstActor(['unload_requests.read'], $s['gestor']->id))
        ->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('unload_request.transport_personnel.person.full_name', $s['personnel']->person->full_name)
        ->assertJsonPath('unload_request.transport_personnel.person.document_number', $s['personnel']->person->document_number)
        ->assertJsonPath('unload_request.transport_personnel.license_number', $s['personnel']->license_number)
        ->assertJsonPath('unload_request.vehicle.plate_number', $s['vehicle']->plate_number);

    foreach (['transport_personnel', 'assistant_personnel'] as $key) {
        $person = $response->json("unload_request.{$key}.person");
        expect(array_keys($person))->toEqualCanonicalizing(['id', 'full_name', 'document_type', 'document_number']);
        expect(array_keys($response->json("unload_request.{$key}")))
            ->toEqualCanonicalizing(['id', 'person_id', 'license_number', 'license_category', 'license_expiration_date', 'has_hazmat_permit', 'person']);
    }

    expect(array_keys($response->json('unload_request.vehicle')))
        ->toEqualCanonicalizing(['id', 'plate_number', 'vehicle_type_id', 'operational_status', 'vehicle_type'])
        ->and($response->getContent())->not->toContain('Calle Privada 1')->not->toContain('3001234567')->not->toContain('1990-01-01');
});

// ---- T044c (hallazgo E, FR-024): Borradores ----

test('spec 009 FR-024: el destinatario y la receptora no ven los Borradores; el transportador sí', function () {
    $c = gstChainScenario();
    $draft = $this->actingAs(gstActor(['unload_requests.create'], $c['generator']->id))
        ->postJson('/api/admin/unload-requests', gstChainPayload($c, $c['gestorBranch']))
        ->assertCreated()
        ->json('unload_request.id');

    foreach ([$c['subgestor'], $c['gestor']] as $organization) {
        $actor = gstActor(['unload_requests.read'], $organization->id);
        $this->actingAs($actor)->getJson('/api/admin/unload-requests')->assertOk()->assertJsonPath('total', 0);
        $this->actingAs($actor)->getJson("/api/admin/unload-requests/{$draft}")->assertForbidden();
    }

    $this->actingAs(gstActor(['unload_requests.read'], $c['generator']->id))
        ->getJson("/api/admin/unload-requests/{$draft}")
        ->assertOk();
});

// ---- T044d (hallazgos C y D): bloqueo de la fila y nueva lectura del estado ----

test('spec 009 T044d: transition responde 409 si el estado cambió después de leer la solicitud', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);
    $stale = UnloadRequest::query()->with('unloadRequestStatus')->findOrFail($request->id);

    // Otro proceso la decide mientras tanto.
    DB::table('unload_requests')->where('id', $request->id)
        ->update(['unload_request_status_id' => UnloadRequestStatus::query()->where('code', 'REJECTED')->value('id')]);

    expect(fn () => UnloadRequestWorkflowService::transition($stale, gstActor(['unload_requests.decide'], $s['gestor']->id), 'APPROVED'))
        ->toThrow(fn (HttpException $exception) => expect($exception->getStatusCode())->toBe(409));

    expect($request->fresh()->unloadRequestStatus->code)->toBe('REJECTED');
});

test('spec 009 T044d: transition re-evalúa la regla del llamador sobre la fila bloqueada', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    expect(fn () => UnloadRequestWorkflowService::transition(
        $request, gstActor(['unload_requests.decide'], $s['gestor']->id), 'APPROVED',
        whileLocked: fn (UnloadRequest $locked) => abort(403, 'Ya no decide.'),
    ))->toThrow(HttpException::class);

    expect($request->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED');
});

test('spec 009 T044d: el rechazo guarda el motivo en la misma escritura que el estado', function () {
    $s = gstScenario();
    $request = gstSubmitted($s);

    $result = UnloadRequestWorkflowService::transition(
        $request, gstActor(['unload_requests.decide'], $s['gestor']->id), 'REJECTED',
        attributes: ['rejection_reason' => 'Sin cupo'],
    );

    expect($result->unloadRequestStatus->code)->toBe('REJECTED')
        ->and($result->rejection_reason)->toBe('Sin cupo');
});

test('spec 009 T044d (F): isAccessibleBy no compara contra una organización receptora NULL', function () {
    $request = new UnloadRequest;
    $request->setRelation('receivingBranch', null);
    $request->setRelation('unloadRequestStatus', UnloadRequestStatus::query()->where('code', 'SUBMITTED')->first());

    expect($request->isAccessibleBy(User::factory()->create(['tenant_organization_id' => null])))->toBeFalse();
});

// ---- T044e (hallazgos G, H, I y endurecimiento) ----

test('spec 009 T044e: aprobar y rechazar quedan auditados con from, to, organización decisora y motivo', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();
    $this->actingAs(gstActor(['unload_requests.decide'], $c['gestor']->id))
        ->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'Planta llena'])->assertOk();

    $approval = SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_INTERMEDIARY_APPROVED')->firstOrFail();
    $rejection = SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_REJECTED')->firstOrFail();

    expect($approval->metadata)->toMatchArray(['from' => 'SUBMITTED', 'to' => 'INTERMEDIARY_APPROVED', 'decider_organization_id' => $c['subgestor']->id])
        ->and($rejection->metadata)->toMatchArray([
            'from' => 'INTERMEDIARY_APPROVED', 'to' => 'REJECTED',
            'decider_organization_id' => $c['gestor']->id, 'rejection_reason' => 'Planta llena',
        ]);
});

test('spec 009 T044e: store ignora metadata', function () {
    $s = gstScenario();

    $id = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, ['metadata' => ['inyectado' => true]]))
        ->assertCreated()
        ->json('unload_request.id');

    expect(UnloadRequest::query()->findOrFail($id)->metadata)->not->toHaveKey('inyectado');
});

dataset('store: endurecimiento', [
    'prioridad fuera del catálogo' => [['priority' => 'URGENTISIMA'], [], 'priority'],
    'cantidad que no cabe en decimal(18,3)' => [[], ['requested_quantity' => 1e16], 'items.0.requested_quantity'],
]);

test('spec 009 T044e: store valida prioridad y tope de cantidad', function (array $header, array $item, string $errorKey) {
    $s = gstScenario();

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, $header, $item))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($errorKey);
})->with('store: endurecimiento');

test('spec 009 T044e: store acepta las prioridades que manda el frontend', function () {
    $s = gstScenario();

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, ['priority' => 'HIGH']))
        ->assertCreated()
        ->assertJsonPath('unload_request.priority', 'HIGH');
});

test('spec 009 T044e: index valida per_page (1..100) y receiving_branch_id', function () {
    $actor = gstActor(['unload_requests.read'], gstOrganization('GENERATOR')->id);

    $this->actingAs($actor)->getJson('/api/admin/unload-requests?per_page=500')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    $this->actingAs($actor)->getJson('/api/admin/unload-requests?per_page=0')->assertUnprocessable()->assertJsonValidationErrors('per_page');
    $this->actingAs($actor)->getJson('/api/admin/unload-requests?receiving_branch_id=abc')->assertUnprocessable()->assertJsonValidationErrors('receiving_branch_id');
    $this->actingAs($actor)->getJson('/api/admin/unload-requests?per_page=100')->assertOk();
});

test('spec 009 T044e: los campos del transportador no se asignan en masa', function () {
    $request = (new UnloadRequest)->fill([
        'tenant_organization_id' => 1, 'carrier_organization_id' => 1, 'service_modality' => 'COLLECTION',
        'manifest_load_id' => 1, 'transport_schedule_id' => 1, 'created_by' => 1, 'updated_by' => 1,
    ]);

    foreach (['tenant_organization_id', 'carrier_organization_id', 'service_modality', 'manifest_load_id', 'transport_schedule_id', 'created_by', 'updated_by'] as $attribute) {
        expect($request->getAttribute($attribute))->toBeNull();
    }
});

test('spec 009 T044e: store exige que la organización del actor sea Generadora', function () {
    $s = gstScenario();
    $s['generator']->businessRoles()->updateExistingPivot(
        BusinessRole::query()->where('code', 'GENERATOR')->value('id'), ['is_active' => false],
    );

    $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('carrier_organization_id');
});

test('spec 009 T044e: el primer paso se muestra con la organización y la fecha, sin el usuario', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $this->actingAs(gstActor(['unload_requests.decide'], $c['subgestor']->id))->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();

    $response = $this->actingAs(gstActor(['unload_requests.read'], $c['generator']->id))
        ->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('unload_request.target_organization.id', $c['subgestor']->id);

    expect($response->json('unload_request'))->not->toHaveKey('intermediary_decided_by')
        ->and($response->json('unload_request.intermediary_decided_at'))->not->toBeNull();

    $index = $this->actingAs(gstActor(['unload_requests.read'], $c['generator']->id))->getJson('/api/admin/unload-requests')->assertOk();
    expect($index->json('data.0'))->not->toHaveKey('intermediary_decided_by');
});

// =====================================================================
// Segunda pasada de seguridad -- N1, N2, N3
// =====================================================================

/**
 * Simula una petición concurrente: la PRIMERA lectura de la solicitud
 * (route model binding) la ve en Borrador, y justo después otra petición la
 * envía. La relectura con bloqueo debe ver el estado nuevo.
 */
function gstSubmitBehindTheScenes(UnloadRequest $request): void
{
    $reads = 0;
    $submittedId = UnloadRequestStatus::query()->where('code', 'SUBMITTED')->value('id');

    UnloadRequest::retrieved(function (UnloadRequest $model) use (&$reads, $request, $submittedId) {
        if ($model->id === $request->id && ++$reads === 1) {
            DB::table('unload_requests')->where('id', $request->id)->update(['unload_request_status_id' => $submittedId]);
        }
    });
}

test('spec 009 N1: destroy relee el estado con bloqueo y no borra una solicitud que se envió mientras tanto', function () {
    $s = gstScenario();
    $request = gstDraft($s);
    gstSubmitBehindTheScenes($request);

    $this->actingAs(gstCarrierActor($s))
        ->deleteJson("/api/admin/unload-requests/{$request->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('unload_request_status');

    expect(UnloadRequest::query()->find($request->id))->not->toBeNull()
        ->and(SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_DELETED')->exists())->toBeFalse();
});

test('spec 009 N2: UNLOAD_REQUEST_UPDATED registra el antes y el después de destinatario, sedes e ítems', function () {
    $c = gstChainScenario();
    $actor = gstActor(['unload_requests.create', 'unload_requests.update'], $c['generator']->id);
    $id = $this->actingAs($actor)
        ->postJson('/api/admin/unload-requests', gstChainPayload($c, $c['subgestorBranch']))
        ->assertCreated()
        ->json('unload_request.id');
    $before = UnloadRequest::query()->findOrFail($id);

    $otherGestor = gstOrganization('GESTOR');
    gstLink($c['generator'], $otherGestor);
    $otherBranch = Branch::factory()->create(['organization_id' => $otherGestor->id]);
    $otherOrigin = Branch::factory()->create(['organization_id' => $c['generator']->id]);
    $first = gstEligibleWaste($c['generator'], $otherGestor);
    $second = gstEligibleWaste($c['generator'], $otherGestor);

    $this->actingAs($actor)->putJson("/api/admin/unload-requests/{$id}", [
        'target_organization_id' => $otherGestor->id,
        'receiving_branch_id' => $otherBranch->id,
        'origin_branch_id' => $otherOrigin->id,
        'items' => [
            ['waste_id' => $first->id, 'requested_quantity' => 1, 'unit_of_measure' => 'KG'],
            ['waste_id' => $second->id, 'requested_quantity' => 2, 'unit_of_measure' => 'KG'],
        ],
    ])->assertOk();

    $log = SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_UPDATED')->firstOrFail();

    expect($log->metadata)->toMatchArray([
        'unload_request_id' => $id,
        'target_organization_id' => $otherGestor->id,
        'before' => [
            'target_organization_id' => $c['subgestor']->id,
            'receiving_branch_id' => $c['subgestorBranch']->id,
            'origin_branch_id' => $before->origin_branch_id,
            'items_count' => 1,
        ],
        'after' => [
            'target_organization_id' => $otherGestor->id,
            'receiving_branch_id' => $otherBranch->id,
            'origin_branch_id' => $otherOrigin->id,
            'items_count' => 2,
        ],
    ]);
});

test('spec 009 N3: la auditoría de la decisión registra la organización por la que se decidió, aparte del tenant del actor', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $platform = Organization::query()->where('is_platform_tenant', true)->firstOrFail();
    $platformAdmin = actorWithSeededRoles(['ADMINISTRADOR'], $platform->id);

    // EcoLink decide el primer paso (por el Subgestor) y luego rechaza el segundo (por el Gestor).
    $this->actingAs($platformAdmin)->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();
    $this->actingAs($platformAdmin)->postJson("/api/admin/unload-requests/{$request->id}/reject", ['rejection_reason' => 'Revisión EcoLink'])->assertOk();

    $approval = SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_INTERMEDIARY_APPROVED')->firstOrFail();
    $rejection = SecurityLog::query()->where('event_type', 'UNLOAD_REQUEST_REJECTED')->firstOrFail();

    expect($approval->metadata)->toMatchArray([
        'decider_organization_id' => $c['subgestor']->id,
        'actor_tenant_organization_id' => $platform->id,
    ])->and($rejection->metadata)->toMatchArray([
        'decider_organization_id' => $c['gestor']->id,
        'actor_tenant_organization_id' => $platform->id,
    ]);
});

// =====================================================================
// /code-review del backend de la spec 009
// =====================================================================

// ---- 1. Fecha estimada (FR-013) ----

test('spec 009 FR-013: una fecha con offset se guarda en UTC y vuelve en ISO con zona', function () {
    $s = gstScenario();
    $local = now()->addDays(3)->setTime(8, 0)->format('Y-m-d\TH:i:s').'-05:00';

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson('/api/admin/unload-requests', gstPayload($s, ['estimated_arrival_at' => $local]))
        ->assertCreated();

    $expectedUtc = Carbon::parse($local)->utc();
    $stored = DB::table('unload_requests')->where('id', $response->json('unload_request.id'))->value('estimated_arrival_at');

    expect(Carbon::parse($stored)->equalTo($expectedUtc))->toBeTrue()
        ->and(Carbon::parse($response->json('unload_request.estimated_arrival_at'))->equalTo($expectedUtc))->toBeTrue()
        ->and($response->json('unload_request.estimated_arrival_at'))->toMatch('/(Z|[+-]\d{2}:\d{2})$/');
});

test('spec 009 FR-013: update deja guardar el Borrador con una fecha pasada que no se tocó', function () {
    $s = gstScenario();
    $request = gstDraft($s);
    $past = now()->subDay();
    DB::table('unload_requests')->where('id', $request->id)->update(['estimated_arrival_at' => $past]);
    $stored = $request->fresh()->estimated_arrival_at->toIso8601String();

    $this->actingAs(gstCarrierActor($s))
        ->putJson("/api/admin/unload-requests/{$request->id}", gstPayload($s, ['estimated_arrival_at' => $stored, 'priority' => 'HIGH']))
        ->assertOk()
        ->assertJsonPath('unload_request.priority', 'HIGH');
});

test('spec 009 FR-013: update rechaza cambiar la fecha a una pasada', function () {
    $s = gstScenario();
    $request = gstDraft($s);

    $this->actingAs(gstCarrierActor($s))
        ->putJson("/api/admin/unload-requests/{$request->id}", gstPayload($s, ['estimated_arrival_at' => now()->subHours(2)->toIso8601String()]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('estimated_arrival_at');
});

test('spec 009 FR-013: submit rechaza una fecha estimada que ya pasó, con un mensaje claro', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);
    DB::table('unload_requests')->where('id', $request->id)->update(['estimated_arrival_at' => now()->subHour()]);

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('estimated_arrival_at');

    expect($response->json('errors.estimated_arrival_at.0'))->toContain('Actualícela');
});

test('spec 009 FR-013: submit sin fecha estimada sí se envía', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id, 'estimated_arrival_at' => null]);

    $this->actingAs(gstCarrierActor($s))->postJson("/api/admin/unload-requests/{$request->id}/submit")->assertOk();
});

// ---- 2. Residuo eliminado o que dejó de estar Aprobado ----

test('spec 009: submit distingue un residuo propio eliminado después de crear el Borrador', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);
    $s['waste']->delete();

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.waste_id');

    expect($response->json('errors')['items.0.waste_id'][0])->toContain('fue eliminado')->not->toContain('no pertenece');
});

test('spec 009: submit distingue un residuo propio que dejó de estar Aprobado', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);
    $s['waste']->forceFill(['status' => Waste::STATUS_IN_REVIEW])->save();

    $response = $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable();

    expect($response->json('errors')['items.0.waste_id'][0])->toContain('ya no está Aprobado');
});

// ---- 3. submit revalida la unidad y la capacidad de Generador ----

test('spec 009 FR-017: submit rechaza un ítem cuya unidad de medida se desactivó', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);
    DB::table('measurement_units')->where('code', 'KG')->update(['is_active' => false]);

    $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.unit_of_measure');
});

test('spec 009 FR-017: submit rechaza si el transportador dejó de ser Generador', function () {
    $s = gstScenario();
    $request = gstDraft($s, ['vehicle_id' => $s['vehicle']->id, 'transport_personnel_id' => $s['personnel']->id]);
    $s['generator']->businessRoles()->updateExistingPivot(
        BusinessRole::query()->where('code', 'GENERATOR')->value('id'), ['is_active' => false],
    );

    $this->actingAs(gstCarrierActor($s))
        ->postJson("/api/admin/unload-requests/{$request->id}/submit")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('carrier_organization_id');
});

// ---- 4. intermediary_decided_by: oculto solo para quien no es EcoLink ----

test('spec 009: intermediary_decided_by no está oculto en el modelo (otros módulos lo siguen viendo)', function () {
    $request = UnloadRequest::factory()->make();
    $request->setRawAttributes([...$request->getAttributes(), 'intermediary_decided_by' => 5]);

    expect($request->toArray())->toHaveKey('intermediary_decided_by', 5);
});

test('spec 009: el personal de EcoLink sí ve intermediary_decided_by en show e index', function () {
    $c = gstChainScenario();
    $request = gstChainSubmitted($c, $c['gestorBranch']);
    $subgestorActor = gstActor(['unload_requests.decide'], $c['subgestor']->id);
    $this->actingAs($subgestorActor)->postJson("/api/admin/unload-requests/{$request->id}/approve")->assertOk();
    $platformAdmin = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));

    $this->actingAs($platformAdmin)->getJson("/api/admin/unload-requests/{$request->id}")
        ->assertOk()->assertJsonPath('unload_request.intermediary_decided_by', $subgestorActor->id);

    $index = $this->actingAs($platformAdmin)->getJson('/api/admin/unload-requests')->assertOk();
    expect(collect($index->json('data'))->firstWhere('id', $request->id)['intermediary_decided_by'])->toBe($subgestorActor->id);
});

// ---- 5. counterparties sin N+1 ----

test('spec 009: counterparties hace las mismas consultas con 1 o con 6 destinatarios (sin N+1 de cartera)', function () {
    $countQueries = function (int $counterpartiesCount) {
        $generator = gstOrganization('GENERATOR');
        foreach (range(1, $counterpartiesCount) as $i) {
            $gestor = gstOrganization('GESTOR');
            gstLink($generator, $gestor);
            if ($i % 2 === 0) {
                gstBlockCartera($generator, $gestor);
            }
        }
        $actor = gstActor(['unload_requests.create'], $generator->id);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = test()->actingAs($actor)->getJson('/api/admin/unload-requests/counterparties')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        expect(collect($response->json('counterparties'))->where('cartera_blocked', true))->toHaveCount(intdiv($counterpartiesCount, 2));

        return $count;
    };

    expect($countQueries(6))->toBe($countQueries(1));
});

test('spec 009: carteraBlockedCounterpartyIds devuelve solo los pares bloqueados y activos', function () {
    $generator = gstOrganization('GENERATOR');
    $blocked = gstOrganization('GESTOR');
    $clear = gstOrganization('GESTOR');
    gstBlockCartera($generator, $blocked);

    expect((new WasteEligibilityService)->carteraBlockedCounterpartyIds($generator->id, [$blocked->id, $clear->id]))
        ->toBe([$blocked->id]);
});
