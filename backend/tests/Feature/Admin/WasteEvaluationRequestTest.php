<?php

use App\Models\Branch;
use App\Models\BranchTreatment;
use App\Models\BusinessRole;
use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\Treatment;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteHazardCharacteristic;
use App\Models\WasteStream;
use App\Models\WasteTreatmentApproval;
use App\Services\WasteEvaluationStatusService;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkflowSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;
use App\Models\SubgestorGestorRelationship;
use App\Notifications\WasteEvaluationAssignedNotification;
use App\Notifications\WasteEvaluationDeclinedNotification;
use App\Notifications\WasteEvaluationRequestedNotification;
use App\Notifications\WasteRejectedNotification;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;

// Spec 006 -- Solicitar la evaluación a un Gestor o Subgestor sin escoger
// tratamiento. Tabla nueva `waste_evaluation_requests` (research R1): la
// solicitud nace sin tratamiento y el Gestor destinatario lo asigna.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(WorkflowSeeder::class);
});

function werActor(array $codes = [], ?int $tenantOrganizationId = null): User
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

function werPlatformStaffActor(array $codes = []): User
{
    $platform = Organization::query()->where('is_platform_tenant', true)->first()
        ?? Organization::factory()->create(['is_platform_tenant' => true]);

    return werActor($codes, $platform->id);
}

/** Organización con el rol de negocio indicado (GESTOR trata residuos, SUBGESTOR transporta). */
function werOrganizationWithRole(string $kind, bool $operatesInPlatform = true): Organization
{
    $organization = Organization::factory()->create();
    $businessRole = BusinessRole::factory()->create($kind === 'GESTOR'
        ? ['can_treat_waste' => true]
        : ['can_transport_waste' => true, 'can_treat_waste' => false]);

    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => $businessRole->id,
        'assigned_at' => now(),
        'is_active' => true,
        'operates_in_platform' => $operatesInPlatform,
    ]);

    return $organization->fresh();
}

function werLinkGestor(Organization $generator, Organization $gestor, bool $active = true): void
{
    GeneratorGestorRelationship::query()->forceCreate([
        'generator_organization_id' => $generator->id,
        'gestor_organization_id' => $gestor->id,
        'authorized_at' => now(),
        'is_active' => $active,
    ]);
}

function werLinkSubgestor(Organization $generator, Organization $subgestor, bool $active = true): void
{
    GeneratorSubgestorRelationship::query()->forceCreate([
        'generator_organization_id' => $generator->id,
        'subgestor_organization_id' => $subgestor->id,
        'authorized_at' => now(),
        'is_active' => $active,
    ]);
}

function werBranchTreatmentFor(Organization $gestor, array $attributes = []): BranchTreatment
{
    return BranchTreatment::factory()->create([
        'organization_id' => $gestor->id,
        'branch_id' => Branch::factory()->create(['organization_id' => $gestor->id])->id,
        'treatment_id' => Treatment::factory()->create()->id,
        ...$attributes,
    ]);
}

function werRequest(Waste $waste, Organization $recipient, array $attributes = []): WasteEvaluationRequest
{
    return WasteEvaluationRequest::factory()->create([
        'waste_id' => $waste->id,
        'requested_by_organization_id' => $waste->organization_id,
        'recipient_organization_id' => $recipient->id,
        ...$attributes,
    ]);
}

// ---- T002: tabla, UNIQUE parcial y relaciones (FR-004, R1) ----

test('spec 006 R1: la tabla waste_evaluation_requests existe con sus columnas', function () {
    expect(Schema::hasTable('waste_evaluation_requests'))->toBeTrue()
        ->and(Schema::hasColumns('waste_evaluation_requests', [
            'id', 'uuid', 'waste_id', 'requested_by_organization_id', 'recipient_organization_id', 'recipient_role',
            'parent_request_id', 'status', 'waste_treatment_approval_id', 'decline_reason', 'declined_by',
            'declined_at', 'created_by', 'created_at', 'updated_at',
        ]))->toBeTrue();
});

test('spec 006 FR-004: una segunda solicitud ACTIVA al mismo destinatario falla en la base; una declinada no bloquea', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_DECLARED]);
    $gestor = werOrganizationWithRole('GESTOR');

    $declined = werRequest($waste, $gestor, ['status' => WasteEvaluationRequest::STATUS_DECLINED]);
    $pending = werRequest($waste, $gestor);

    expect($declined->exists)->toBeTrue()->and($pending->exists)->toBeTrue();
    expect(fn () => werRequest($waste, $gestor, ['status' => WasteEvaluationRequest::STATUS_FORWARDED]))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('spec 006 R1: relaciones del modelo (waste, recipient, requester, parent, children, treatmentApproval)', function () {
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $subgestor = werOrganizationWithRole('SUBGESTOR');
    $gestor = werOrganizationWithRole('GESTOR');
    $approval = WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'organization_id' => $gestor->id]);

    $root = werRequest($waste, $subgestor, ['recipient_role' => WasteEvaluationRequest::ROLE_SUBGESTOR, 'status' => WasteEvaluationRequest::STATUS_FORWARDED]);
    $child = werRequest($waste, $gestor, [
        'requested_by_organization_id' => $subgestor->id,
        'parent_request_id' => $root->id,
        'status' => WasteEvaluationRequest::STATUS_ASSIGNED,
        'waste_treatment_approval_id' => $approval->id,
    ]);

    expect($child->waste->id)->toBe($waste->id)
        ->and($child->recipient->id)->toBe($gestor->id)
        ->and($child->requester->id)->toBe($subgestor->id)
        ->and($child->parent->id)->toBe($root->id)
        ->and($root->children->pluck('id')->all())->toBe([$child->id])
        ->and($child->treatmentApproval->id)->toBe($approval->id);
});

// ---- T004: "trabajo activo" y regreso a Declarado (R4, FR-014) ----

function werService(): WasteEvaluationStatusService
{
    return app(WasteEvaluationStatusService::class);
}

test('spec 006 R4: una solicitud PENDING o FORWARDED cuenta como trabajo activo; ASSIGNED o DECLINED no', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_IN_REVIEW]);
    $gestor = werOrganizationWithRole('GESTOR');
    $other = werOrganizationWithRole('GESTOR');

    expect(werService()->hasActiveEvaluationWork($waste))->toBeFalse();

    werRequest($waste, $gestor, ['status' => WasteEvaluationRequest::STATUS_DECLINED]);
    werRequest($waste, $other, ['status' => WasteEvaluationRequest::STATUS_ASSIGNED]);
    expect(werService()->hasActiveEvaluationWork($waste))->toBeFalse();

    werRequest($waste, $gestor);
    expect(werService()->hasActiveEvaluationWork($waste))->toBeTrue();
});

test('spec 006 R4: una evaluación activa no rechazada cuenta como trabajo activo; una rechazada o inactiva no', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_IN_REVIEW]);

    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'technical_status' => 'REJECTED']);
    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'technical_status' => 'PENDING', 'is_active' => false]);
    expect(werService()->hasActiveEvaluationWork($waste))->toBeFalse();

    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'technical_status' => 'PENDING']);
    expect(werService()->hasActiveEvaluationWork($waste))->toBeTrue();
});

test('spec 006 R4/FR-014: sin trabajo activo ni tratamiento viable, el residuo vuelve a Declarado', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_IN_REVIEW]);
    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'technical_status' => 'REJECTED']);
    $actor = werActor();

    expect(werService()->returnToDeclaredIfIdle(request(), $actor, $waste, 'Sin evaluaciones en curso.'))->toBeTrue()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('spec 006 R4/FR-014: con otra solicitud pendiente el residuo sigue En Revisión', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_IN_REVIEW]);
    werRequest($waste, werOrganizationWithRole('GESTOR'));

    expect(werService()->returnToDeclaredIfIdle(request(), werActor(), $waste, 'x'))->toBeFalse()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('spec 006 R4: con una evaluación técnica aprobada el residuo no vuelve a Declarado', function () {
    $waste = Waste::factory()->create(['status' => Waste::STATUS_CLASSIFIED]);
    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'technical_status' => 'APPROVED']);

    werService()->returnToDeclaredIfIdle(request(), werActor(), $waste, 'x');

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

test('spec 006 R4: no toca un residuo Aprobado ni Suspendido', function (string $status) {
    $waste = Waste::factory()->create(['status' => $status]);

    werService()->returnToDeclaredIfIdle(request(), werActor(), $waste, 'x');

    expect($waste->fresh()->status)->toBe($status);
})->with([Waste::STATUS_APPROVED, Waste::STATUS_SUSPENDED]);

// Regresión (R4, confirmada por el usuario el 2026-11-05): antes un rechazo
// técnico devolvía el residuo a Declarado aunque otra evaluación siguiera
// pendiente.
test('spec 006 R4 (regresión): rejectTechnical con otra evaluación PENDING deja el residuo En Revisión', function () {
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $gestorA = werOrganizationWithRole('GESTOR');
    $gestorB = werOrganizationWithRole('GESTOR');
    $rejected = WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id, 'organization_id' => $gestorA->id,
        'branch_treatment_id' => werBranchTreatmentFor($gestorA)->id, 'technical_status' => 'PENDING',
    ]);
    WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id, 'organization_id' => $gestorB->id,
        'branch_treatment_id' => werBranchTreatmentFor($gestorB)->id, 'technical_status' => 'PENDING',
    ]);

    $this->actingAs(werActor(['treatment_approvals.evaluate'], $gestorA->id))
        ->postJson("/api/admin/treatment-approvals/{$rejected->id}/reject-technical", ['technical_notes' => 'No aplica.'])
        ->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('spec 006 R4: rejectTechnical con una solicitud pendiente a otro Gestor deja el residuo En Revisión', function () {
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $gestorA = werOrganizationWithRole('GESTOR');
    $rejected = WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id, 'organization_id' => $gestorA->id,
        'branch_treatment_id' => werBranchTreatmentFor($gestorA)->id, 'technical_status' => 'PENDING',
    ]);
    werRequest($waste, werOrganizationWithRole('GESTOR'));

    $this->actingAs(werActor(['treatment_approvals.evaluate'], $gestorA->id))
        ->postJson("/api/admin/treatment-approvals/{$rejected->id}/reject-technical", ['technical_notes' => 'No aplica.'])
        ->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

// ---- US1 (T008): el Generador solicita a una contraparte (FR-001 a FR-005) ----

/** Permisos del Generador que solicita (data-model.md: `wastes.update` + `treatment_approvals.create`). */
const WER_REQUESTER_PERMISSIONS = ['wastes.read', 'wastes.update', 'treatment_approvals.create', 'treatment_approvals.read'];

/**
 * Generador con un residuo Declarado, un Gestor directo y un Subgestor vinculados.
 *
 * @return array{generator: Organization, waste: Waste, gestor: Organization, subgestor: Organization, owner: User}
 */
function werGeneratorWithCounterparties(string $status = Waste::STATUS_DECLARED): array
{
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => $status]);
    $gestor = werOrganizationWithRole('GESTOR');
    $subgestor = werOrganizationWithRole('SUBGESTOR');
    werLinkGestor($generator, $gestor);
    werLinkSubgestor($generator, $subgestor);

    return [
        'generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'subgestor' => $subgestor,
        'owner' => werActor(WER_REQUESTER_PERMISSIONS, $generator->id),
    ];
}

test('spec 006 FR-001: las contrapartes del modal son los Gestores y Subgestores con relación activa, con NIT y papel, sin tratamientos', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'subgestor' => $subgestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    werBranchTreatmentFor($gestor);
    // Relación inactiva: no aparece.
    werLinkGestor($generator, werOrganizationWithRole('GESTOR'), active: false);
    // Gestor alcanzable solo vía el Subgestor: no aparece (decisión Q3).
    \App\Models\SubgestorGestorRelationship::query()->forceCreate([
        'subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => werOrganizationWithRole('GESTOR')->id, 'is_active' => true,
    ]);

    $response = $this->actingAs($owner)->getJson("/api/admin/wastes/{$waste->id}/evaluation-counterparties")->assertOk();

    $counterparties = collect($response->json('counterparties'))->keyBy('id');
    expect($counterparties->keys()->sort()->values()->all())->toBe(collect([$gestor->id, $subgestor->id])->sort()->values()->all())
        ->and($counterparties[$gestor->id])->toBe([
            'id' => $gestor->id, 'legal_name' => $gestor->legal_name, 'tax_id' => $gestor->tax_id,
            'role' => 'GESTOR', 'has_active_request' => false,
        ])
        ->and($counterparties[$subgestor->id]['role'])->toBe('SUBGESTOR');
});

test('spec 006 FR-001: una organización que es Gestor y Subgestor del mismo Generador aparece una vez, como Gestor', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    werLinkSubgestor($generator, $gestor);

    $response = $this->actingAs($owner)->getJson("/api/admin/wastes/{$waste->id}/evaluation-counterparties")->assertOk();

    $entries = collect($response->json('counterparties'))->where('id', $gestor->id);
    expect($entries)->toHaveCount(1)->and($entries->first()['role'])->toBe('GESTOR');
});

test('spec 006 FR-004: has_active_request marca la contraparte que ya tiene una solicitud activa', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'subgestor' => $subgestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    werRequest($waste, $gestor);

    $counterparties = collect($this->actingAs($owner)->getJson("/api/admin/wastes/{$waste->id}/evaluation-counterparties")->json('counterparties'))->keyBy('id');

    expect($counterparties[$gestor->id]['has_active_request'])->toBeTrue()
        ->and($counterparties[$subgestor->id]['has_active_request'])->toBeFalse();
});

test('spec 006 FR-002/FR-005: el Generador solicita a un Gestor sin tratamiento y el residuo pasa a En Revisión', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties();

    $response = $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $gestor->id,
    ])->assertCreated();

    $response->assertJsonPath('evaluation_request.status', 'PENDING')
        ->assertJsonPath('evaluation_request.recipient_role', 'GESTOR')
        ->assertJsonPath('evaluation_request.recipient_organization.id', $gestor->id)
        ->assertJsonPath('evaluation_request.waste_treatment_approval_id', null);

    $request = WasteEvaluationRequest::query()->sole();
    expect($request->requested_by_organization_id)->toBe($waste->organization_id)
        ->and($request->created_by)->toBe($owner->id)
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW)
        ->and(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();

    $log = SecurityLog::query()->where('event_type', 'WASTE_EVALUATION_REQUESTED')->sole();
    expect($log->metadata['waste_id'])->toBe($waste->id)
        ->and($log->metadata['waste_evaluation_request_id'])->toBe($request->id);
});

test('spec 006 FR-002: el Generador solicita a su Subgestor con papel SUBGESTOR', function () {
    ['waste' => $waste, 'subgestor' => $subgestor, 'owner' => $owner] = werGeneratorWithCounterparties();

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $subgestor->id,
    ])->assertCreated()->assertJsonPath('evaluation_request.recipient_role', 'SUBGESTOR');
});

test('spec 006 FR-002: enviar un tratamiento en la solicitud responde 422', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties();

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $gestor->id,
        'branch_treatment_id' => werBranchTreatmentFor($gestor)->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');

    expect(WasteEvaluationRequest::query()->exists())->toBeFalse();
});

test('spec 006 FR-003: una organización sin relación activa no puede ser destinataria (422)', function (string $case) {
    ['generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    $recipient = werOrganizationWithRole('GESTOR');
    match ($case) {
        'sin relación' => null,
        'relación inactiva' => werLinkGestor($generator, $recipient, active: false),
        'alcanzable solo vía Subgestor' => \App\Models\SubgestorGestorRelationship::query()->forceCreate([
            'subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $recipient->id, 'is_active' => true,
        ]),
    };

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $recipient->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('recipient_organization_id');
})->with(['sin relación', 'relación inactiva', 'alcanzable solo vía Subgestor']);

test('spec 006 FR-004: una segunda solicitud activa al mismo destinatario responde 422; a otro destinatario se permite', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'subgestor' => $subgestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    $url = "/api/admin/wastes/{$waste->id}/evaluation-requests";

    $this->actingAs($owner)->postJson($url, ['recipient_organization_id' => $gestor->id])->assertCreated();
    $this->actingAs($owner)->postJson($url, ['recipient_organization_id' => $gestor->id])
        ->assertUnprocessable()->assertJsonValidationErrors('recipient_organization_id');
    $this->actingAs($owner)->postJson($url, ['recipient_organization_id' => $subgestor->id])->assertCreated();

    expect(WasteEvaluationRequest::query()->count())->toBe(2)
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('spec 006 R3: no se puede solicitar sobre un residuo fuera de Declarado o En Revisión (422)', function (string $status) {
    ['waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties($status);

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $gestor->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('status');

    expect($waste->fresh()->status)->toBe($status);
})->with([Waste::STATUS_DRAFT, Waste::STATUS_CLASSIFIED, Waste::STATUS_APPROVED]);

test('spec 006: solo el dueño del residuo (o EcoLink) solicita; un Gestor vinculado o un ajeno recibe 403', function () {
    ['waste' => $waste, 'gestor' => $gestor] = werGeneratorWithCounterparties();
    $gestorUser = werActor(WER_REQUESTER_PERMISSIONS, $gestor->id);
    $foreign = werActor(WER_REQUESTER_PERMISSIONS, Organization::factory()->create()->id);

    foreach ([$gestorUser, $foreign] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/evaluation-counterparties")->assertForbidden();
        $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
            'recipient_organization_id' => $gestor->id,
        ])->assertForbidden();
    }
});

test('spec 006: el dueño sin treatment_approvals.create o sin wastes.update no puede solicitar (403)', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor] = werGeneratorWithCounterparties();

    foreach ([['wastes.update'], ['treatment_approvals.create']] as $codes) {
        $this->actingAs(werActor($codes, $generator->id))->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
            'recipient_organization_id' => $gestor->id,
        ])->assertForbidden();
    }
});

test('spec 006: el personal de EcoLink solicita en nombre del Generador dueño', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor] = werGeneratorWithCounterparties();

    $this->actingAs(werPlatformStaffActor(WER_REQUESTER_PERMISSIONS))->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $gestor->id,
    ])->assertCreated();

    expect(WasteEvaluationRequest::query()->sole()->requested_by_organization_id)->toBe($generator->id);
});

// ---- US2 (T013): el Gestor ve la solicitud y asigna el tratamiento (FR-006 a FR-009) ----

/** Permisos del Gestor que atiende (R5: ADMINISTRADOR y TÉCNICO AMBIENTAL). */
const WER_EVALUATOR_PERMISSIONS = ['treatment_approvals.read', 'treatment_approvals.evaluate'];

/**
 * Solicitud raíz PENDING del Generador a un Gestor directo.
 *
 * @return array{generator: Organization, waste: Waste, gestor: Organization, request: WasteEvaluationRequest, evaluator: User}
 */
function werPendingRequestToGestor(): array
{
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor] = werGeneratorWithCounterparties(Waste::STATUS_IN_REVIEW);
    $request = werRequest($waste, $gestor);

    return [
        'generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'request' => $request,
        'evaluator' => werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id),
    ];
}

test('spec 006 FR-006: el Gestor destinatario ve la solicitud en sus recibidas; otro Gestor no la ve', function () {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $otherGestor = werActor(WER_EVALUATOR_PERMISSIONS, werOrganizationWithRole('GESTOR')->id);

    $this->actingAs($evaluator)->getJson('/api/admin/evaluation-requests?scope=received')
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.id', $request->id)
        ->assertJsonPath('data.0.status', 'PENDING');

    $this->actingAs($otherGestor)->getJson('/api/admin/evaluation-requests?scope=received')
        ->assertOk()->assertJsonPath('total', 0);
});

test('spec 006: el Generador ve sus solicitudes enviadas, y los filtros status y per_page aplican', function () {
    ['generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor] = werGeneratorWithCounterparties(Waste::STATUS_IN_REVIEW);
    werRequest($waste, $subgestor, ['recipient_role' => WasteEvaluationRequest::ROLE_SUBGESTOR]);
    werRequest($waste, werOrganizationWithRole('GESTOR'), ['status' => WasteEvaluationRequest::STATUS_DECLINED]);
    $reader = werActor(['treatment_approvals.read'], $generator->id);

    $this->actingAs($reader)->getJson('/api/admin/evaluation-requests?scope=sent')->assertOk()->assertJsonPath('total', 2);
    $this->actingAs($reader)->getJson('/api/admin/evaluation-requests?scope=sent&status=PENDING')
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.recipient_organization.id', $subgestor->id);
    $this->actingAs($reader)->getJson('/api/admin/evaluation-requests?scope=sent&per_page=1000')
        ->assertOk()->assertJsonPath('per_page', 100);
    // Recibidas del Generador: ninguna.
    $this->actingAs($reader)->getJson('/api/admin/evaluation-requests?scope=received')->assertOk()->assertJsonPath('total', 0);
});

test('spec 006: el listado exige treatment_approvals.read y un scope válido', function () {
    ['gestor' => $gestor] = werPendingRequestToGestor();

    $this->actingAs(werActor(['treatment_approvals.evaluate'], $gestor->id))->getJson('/api/admin/evaluation-requests?scope=received')->assertForbidden();
    $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))->getJson('/api/admin/evaluation-requests?scope=otro')
        ->assertUnprocessable()->assertJsonValidationErrors('scope');
});

test('spec 006 FR-006/R8: el detalle trae los datos técnicos del residuo y muestra al Generador en una solicitud directa', function () {
    ['generator' => $generator, 'waste' => $waste, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $stream = WasteStream::factory()->create();
    $waste->wasteStreams()->sync([$stream->id => ['organization_id' => $waste->organization_id]]);
    WasteHazardCharacteristic::factory()->create(['waste_id' => $waste->id]);

    $response = $this->actingAs($evaluator)->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk();

    $response->assertJsonPath('evaluation_request.id', $request->id)
        ->assertJsonPath('evaluation_request.waste.id', $waste->id)
        ->assertJsonPath('evaluation_request.requested_by_organization.id', $generator->id)
        ->assertJsonPath('evaluation_request.waste.waste_stream_assignments.0.waste_stream.id', $stream->id);

    expect($response->json('evaluation_request.waste.waste_hazard_characteristics'))->toHaveCount(1)
        ->and($response->json('evaluation_request.waste'))->toHaveKeys([
            'quantity', 'measurement_unit', 'physical_state', 'waste_category', 'waste_un_codes', 'files',
        ]);
});

test('spec 006 R8: en un reenvío, el detalle de la solicitud hija no muestra al Generador al Gestor', function () {
    ['generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor] = werGeneratorWithCounterparties(Waste::STATUS_IN_REVIEW);
    $gestor = werOrganizationWithRole('GESTOR');
    $root = werRequest($waste, $subgestor, ['recipient_role' => WasteEvaluationRequest::ROLE_SUBGESTOR, 'status' => WasteEvaluationRequest::STATUS_FORWARDED]);
    $child = werRequest($waste, $gestor, ['requested_by_organization_id' => $subgestor->id, 'parent_request_id' => $root->id]);

    $response = $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->getJson("/api/admin/evaluation-requests/{$child->id}")->assertOk();

    expect($response->json('evaluation_request.waste'))->not->toHaveKey('organization')
        ->and($response->json('evaluation_request.waste'))->not->toHaveKey('organization_id')
        ->and($response->json('evaluation_request.requested_by_organization.id'))->toBe($subgestor->id)
        ->and(json_encode($response->json()))->not->toContain($generator->legal_name);
});

test('spec 006 FR-006: otro Gestor no puede ver ni asignar la solicitud (403); el solicitante y EcoLink sí la ven', function () {
    ['generator' => $generator, 'gestor' => $gestor, 'request' => $request] = werPendingRequestToGestor();
    $otherGestor = werActor(WER_EVALUATOR_PERMISSIONS, werOrganizationWithRole('GESTOR')->id);

    $this->actingAs($otherGestor)->getJson("/api/admin/evaluation-requests/{$request->id}")->assertForbidden();
    $this->actingAs($otherGestor)->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", [
        'branch_treatment_id' => werBranchTreatmentFor($gestor)->id,
    ])->assertForbidden();

    $this->actingAs(werActor(['treatment_approvals.read'], $generator->id))->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk();
    $this->actingAs(werPlatformStaffActor(['treatment_approvals.read']))->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk();
});

test('spec 006 FR-007: el Gestor asigna un tratamiento propio activo, se crea la evaluación y la solicitud queda ASSIGNED', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $branchTreatment = werBranchTreatmentFor($gestor);

    $response = $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertOk();

    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole();
    expect($approval->organization_id)->toBe($gestor->id)
        ->and($approval->branch_treatment_id)->toBe($branchTreatment->id)
        ->and($approval->technical_status)->toBe('PENDING')
        ->and($approval->forwarded_by_organization_id)->toBeNull()
        ->and($request->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($request->fresh()->waste_treatment_approval_id)->toBe($approval->id)
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);

    $response->assertJsonPath('evaluation_request.status', 'ASSIGNED')
        ->assertJsonPath('treatment_approval.id', $approval->id);

    expect(SecurityLog::query()->where('event_type', 'WASTE_EVALUATION_ASSIGNED')->where('metadata->waste_evaluation_request_id', $request->id)->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_CREATED')->exists())->toBeTrue();
});

test('spec 006 FR-007: asignar responde 422 con un tratamiento ajeno, inactivo o de una organización sin capacidad de tratar', function (string $case) {
    ['gestor' => $gestor, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $branchTreatment = match ($case) {
        'ajeno' => werBranchTreatmentFor(werOrganizationWithRole('GESTOR')),
        'inactivo' => werBranchTreatmentFor($gestor, ['is_active' => false]),
        'sin capacidad' => (function () use ($gestor) {
            $branchTreatment = werBranchTreatmentFor($gestor);
            OrganizationBusinessRole::query()->where('organization_id', $gestor->id)->update(['is_active' => false]);

            return $branchTreatment;
        })(),
    };

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", [
        'branch_treatment_id' => $branchTreatment->id,
    ])->assertUnprocessable()->assertJsonValidationErrors('branch_treatment_id');

    expect($request->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_PENDING)
        ->and(WasteTreatmentApproval::query()->exists())->toBeFalse();
})->with(['ajeno', 'inactivo', 'sin capacidad']);

test('spec 006 FR-007: asignar exige treatment_approvals.evaluate (403) y una solicitud PENDING (422)', function () {
    ['gestor' => $gestor, 'request' => $request] = werPendingRequestToGestor();
    $branchTreatment = werBranchTreatmentFor($gestor);

    $this->actingAs(werActor(['treatment_approvals.read', 'treatment_approvals.create'], $gestor->id))
        ->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", ['branch_treatment_id' => $branchTreatment->id])
        ->assertForbidden();

    $request->forceFill(['status' => WasteEvaluationRequest::STATUS_DECLINED])->save();
    $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", ['branch_treatment_id' => $branchTreatment->id])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

// Spec 008 (FR-001): antes Clasificado a la espera de "Aprobar Residuo"; una
// evaluación directa queda Aprobada con la técnica del Gestor.
test('spec 006 FR-009 / spec 008 FR-001: la evaluación creada sigue el flujo: la aprobación técnica directa deja el residuo Aprobado', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", [
        'branch_treatment_id' => werBranchTreatmentFor($gestor)->id,
    ])->assertOk();
    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole();

    $this->actingAs($evaluator)->postJson("/api/admin/treatment-approvals/{$approval->id}/approve-technical")->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('spec 006 (WF-WST-014): el Gestor destinatario de una solicitud pendiente puede pedir corrección con el residuo En Revisión; otro Gestor vinculado no', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'request' => $request] = werPendingRequestToGestor();
    $otherLinked = werOrganizationWithRole('GESTOR');
    werLinkGestor($generator, $otherLinked);

    $this->actingAs(werActor(['wastes.read', 'wastes.reject'], $gestor->id))
        ->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->assertJsonPath('waste.can_reject', true);
    $this->actingAs(werActor(['wastes.reject'], $otherLinked->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'x'])->assertForbidden();

    $this->actingAs(werActor(['wastes.reject'], $gestor->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Falta la ficha técnica'])
        ->assertOk()->assertJsonPath('waste.status', Waste::STATUS_DRAFT);
});

// ---- Formas de respuesta fijadas en contracts/api.md (2026-11-05, etapa 1) ----

/** Claves exactas de una solicitud serializada (listado y detalle). */
const WER_REQUEST_KEYS = [
    'id', 'uuid', 'waste_id', 'status', 'recipient_role', 'parent_request_id', 'waste_treatment_approval_id',
    'decline_reason', 'declined_at', 'created_at', 'waste', 'requested_by_organization', 'recipient_organization',
];

test('contrato etapa 1: el listado devuelve el paginado plano con la solicitud serializada exacta', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $response = $this->actingAs($evaluator)->getJson('/api/admin/evaluation-requests?scope=received')->assertOk();

    expect($response->json())->toHaveKeys(['data', 'current_page', 'last_page', 'per_page', 'total'])
        ->and(array_keys($response->json('data.0')))->toEqualCanonicalizing(WER_REQUEST_KEYS)
        ->and($response->json('data.0.waste'))->toBe(['id' => $waste->id, 'code' => $waste->code, 'name' => $waste->name])
        ->and($response->json('data.0.requested_by_organization'))->toBe(['id' => $generator->id, 'legal_name' => $generator->legal_name])
        ->and($response->json('data.0.recipient_organization'))->toBe(['id' => $gestor->id, 'legal_name' => $gestor->legal_name])
        ->and($response->json('data.0.id'))->toBe($request->id);
});

test('contrato etapa 1: el listado filtra por waste_id dentro del alcance del actor', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $otherWaste = Waste::factory()->create(['organization_id' => $waste->organization_id, 'status' => Waste::STATUS_IN_REVIEW]);
    werRequest($otherWaste, $gestor);
    // Una solicitud de otro destinatario sobre el mismo residuo no entra en "received" del Gestor.
    werRequest($waste, werOrganizationWithRole('GESTOR'));

    $this->actingAs($evaluator)->getJson("/api/admin/evaluation-requests?scope=received&waste_id={$waste->id}")
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.waste_id', $waste->id);
});

test('contrato etapa 1: el detalle devuelve la solicitud, el residuo con sus datos técnicos y files, y las abilities', function () {
    ['waste' => $waste, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $file = \App\Models\File::factory()->create([
        'entity_type' => 'WASTE', 'entity_id' => $waste->id, 'file_category' => 'SDS', 'is_active' => true,
    ]);

    $response = $this->actingAs($evaluator)->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk();

    expect(array_keys($response->json()))->toEqualCanonicalizing(['evaluation_request', 'abilities'])
        ->and(array_keys($response->json('evaluation_request')))->toEqualCanonicalizing(WER_REQUEST_KEYS)
        ->and($response->json('evaluation_request.waste.files'))->toBe([
            ['id' => $file->id, 'original_filename' => $file->original_filename, 'file_category' => 'SDS'],
        ])
        // Etapa 2: `can_decline` ya es real (antes iba fijo en false).
        ->and($response->json('abilities'))->toBe([
            'can_assign' => true, 'can_forward' => false, 'can_decline' => true, 'can_register_delegated' => false,
        ]);
});

test('contrato etapa 1: can_assign es false para quien no puede asignar (solicitante, o la solicitud ya no está pendiente)', function () {
    ['generator' => $generator, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $this->actingAs(werActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk()->assertJsonPath('abilities.can_assign', false);

    $request->forceFill(['status' => WasteEvaluationRequest::STATUS_DECLINED])->save();
    $this->actingAs($evaluator)
        ->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk()->assertJsonPath('abilities.can_assign', false);
});

test('contrato etapa 1: store devuelve { evaluation_request } y assign-treatment agrega treatment_approval:{id}', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties();

    $created = $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", [
        'recipient_organization_id' => $gestor->id,
    ])->assertCreated();
    expect(array_keys($created->json()))->toBe(['evaluation_request'])
        ->and(array_keys($created->json('evaluation_request')))->toEqualCanonicalizing(WER_REQUEST_KEYS);

    $assigned = $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->postJson("/api/admin/evaluation-requests/{$created->json('evaluation_request.id')}/assign-treatment", [
            'branch_treatment_id' => werBranchTreatmentFor($gestor)->id,
        ])->assertOk();

    $approvalId = WasteTreatmentApproval::query()->sole()->id;
    expect(array_keys($assigned->json()))->toEqualCanonicalizing(['evaluation_request', 'treatment_approval'])
        ->and($assigned->json('treatment_approval'))->toBe(['id' => $approvalId])
        ->and(array_keys($assigned->json('evaluation_request')))->toEqualCanonicalizing(WER_REQUEST_KEYS);
});

// =============================================================================
// ETAPA 2 (spec 006): US3 reenvío, archivos (R8), US4 ocultación, US5 declinar,
// US6 avisos y concurrencia.
// =============================================================================

function werLinkSubgestorToGestor(Organization $subgestor, Organization $gestor, bool $active = true): void
{
    SubgestorGestorRelationship::query()->forceCreate([
        'subgestor_organization_id' => $subgestor->id,
        'gestor_organization_id' => $gestor->id,
        'is_active' => $active,
    ]);
}

/**
 * Cadena Generador -> Subgestor S -> Gestor G (G opera en EcoLink y tiene
 * vínculo activo con S, pero NO con el Generador). Raíz PENDING a S.
 *
 * @return array{generator: Organization, waste: Waste, subgestor: Organization, gestor: Organization, root: WasteEvaluationRequest, subgestorUser: User}
 */
function werChain(): array
{
    $generator = Organization::factory()->create(['legal_name' => 'Generador Oculto S.A.S.']);
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $subgestor = werOrganizationWithRole('SUBGESTOR');
    $subgestor->forceFill(['legal_name' => 'Subgestor Visible S.A.S.'])->save();
    $gestor = werOrganizationWithRole('GESTOR');
    $gestor->forceFill(['legal_name' => 'Gestor Real Oculto S.A.S.'])->save();
    werLinkSubgestor($generator, $subgestor);
    werLinkSubgestorToGestor($subgestor, $gestor);
    $root = werRequest($waste, $subgestor, ['recipient_role' => WasteEvaluationRequest::ROLE_SUBGESTOR]);

    return [
        'generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor, 'gestor' => $gestor, 'root' => $root,
        'subgestorUser' => werActor(['treatment_approvals.read', 'treatment_approvals.create'], $subgestor->id),
    ];
}

/**
 * La cadena ya reenviada por API y asignada por G: devuelve la hija y la evaluación.
 *
 * @return array{child: WasteEvaluationRequest, approval: WasteTreatmentApproval}
 */
function werForwardAndAssign($test, array $chain): array
{
    $test->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])
        ->assertOk();
    $child = WasteEvaluationRequest::query()->where('parent_request_id', $chain['root']->id)->sole();

    $test->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $chain['gestor']->id))
        ->postJson("/api/admin/evaluation-requests/{$child->id}/assign-treatment", ['branch_treatment_id' => werBranchTreatmentFor($chain['gestor'])->id])
        ->assertOk();

    return ['child' => $child->fresh(), 'approval' => WasteTreatmentApproval::query()->where('waste_id', $chain['waste']->id)->where('organization_id', $chain['gestor']->id)->sole()];
}

// ---- US3 (T017): el Subgestor reenvía o usa la delegada (FR-010, FR-011) ----

test('spec 006 FR-010: el Subgestor reenvía eligiendo solo un Gestor vinculado que opera en EcoLink: raíz FORWARDED e hija PENDING', function () {
    ['waste' => $waste, 'subgestor' => $subgestor, 'gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();

    $response = $this->actingAs($subgestorUser)
        ->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id])
        ->assertOk();

    expect(array_keys($response->json()))->toBe(['evaluation_request'])
        ->and($response->json('evaluation_request.id'))->toBe($root->id)
        ->and($response->json('evaluation_request.status'))->toBe('FORWARDED');

    $child = WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->sole();
    expect($root->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_FORWARDED)
        ->and($child->status)->toBe(WasteEvaluationRequest::STATUS_PENDING)
        ->and($child->requested_by_organization_id)->toBe($subgestor->id)
        ->and($child->recipient_organization_id)->toBe($gestor->id)
        ->and($child->recipient_role)->toBe(WasteEvaluationRequest::ROLE_GESTOR)
        ->and($child->waste_id)->toBe($waste->id)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_EVALUATION_FORWARDED')->where('metadata->waste_evaluation_request_id', $root->id)->exists())->toBeTrue();
});

test('spec 006 FR-010: reenviar responde 422 a un Gestor sin vínculo activo con S o a un Gestor externo (que va por la delegada)', function (string $case) {
    ['subgestor' => $subgestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();
    $target = match ($case) {
        'sin vínculo' => werOrganizationWithRole('GESTOR'),
        'vínculo inactivo' => tap(werOrganizationWithRole('GESTOR'), fn ($gestor) => werLinkSubgestorToGestor($subgestor, $gestor, active: false)),
        'externo' => tap(werOrganizationWithRole('GESTOR', operatesInPlatform: false), fn ($gestor) => werLinkSubgestorToGestor($subgestor, $gestor)),
    };

    $response = $this->actingAs($subgestorUser)
        ->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $target->id])
        ->assertUnprocessable()->assertJsonValidationErrors('gestor_organization_id');

    if ($case === 'externo') {
        expect($response->json('errors.gestor_organization_id.0'))->toContain('delegada');
    }
    expect($root->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_PENDING)
        ->and(WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->exists())->toBeFalse();
})->with(['sin vínculo', 'vínculo inactivo', 'externo']);

test('spec 006 FR-010: reenviar exige ser el Subgestor destinatario con treatment_approvals.create (403) y una raíz PENDING (422)', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'root' => $root] = werChain();
    $url = "/api/admin/evaluation-requests/{$root->id}/forward";

    $this->actingAs(werActor(['treatment_approvals.read'], $subgestor->id))->postJson($url, ['gestor_organization_id' => $gestor->id])->assertForbidden();
    $this->actingAs(werActor(['treatment_approvals.create'], werOrganizationWithRole('SUBGESTOR')->id))->postJson($url, ['gestor_organization_id' => $gestor->id])->assertForbidden();

    $root->forceFill(['status' => WasteEvaluationRequest::STATUS_DECLINED])->save();
    $this->actingAs(werActor(['treatment_approvals.create'], $subgestor->id))->postJson($url, ['gestor_organization_id' => $gestor->id])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

test('spec 006 R2: G asigna en la hija: la evaluación nace con forwarded_by = S y raíz e hija quedan ASSIGNED enlazadas', function () {
    $chain = werChain();
    ['child' => $child, 'approval' => $approval] = werForwardAndAssign($this, $chain);

    expect($approval->organization_id)->toBe($chain['gestor']->id)
        ->and($approval->forwarded_by_organization_id)->toBe($chain['subgestor']->id)
        ->and($child->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($child->waste_treatment_approval_id)->toBe($approval->id)
        ->and($chain['root']->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($chain['root']->fresh()->waste_treatment_approval_id)->toBe($approval->id);
});

/**
 * Gestor externo (de referencia) vinculado al Subgestor de la cadena, y su tratamiento.
 */
function werExternalGestorFor(Organization $subgestor): BranchTreatment
{
    $external = werOrganizationWithRole('GESTOR', operatesInPlatform: false);
    werLinkSubgestorToGestor($subgestor, $external);

    return werBranchTreatmentFor($external);
}

test('spec 006 FR-011: la delegada con evaluation_request_id deja la raíz del Subgestor ASSIGNED, enlazada a la evaluación delegada', function () {
    ['waste' => $waste, 'subgestor' => $subgestor, 'root' => $root] = werChain();
    $branchTreatment = werExternalGestorFor($subgestor);
    $actor = werActor(['treatment_approvals.assign_delegated'], $subgestor->id);

    $this->actingAs($actor)->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => $branchTreatment->id,
        'technical_notes' => 'Evaluado por el Gestor en su plataforma.',
        'evaluation_request_id' => $root->id,
    ])->assertCreated();

    $approval = WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole();
    expect($approval->delegated_by_organization_id)->toBe($subgestor->id)
        ->and($root->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($root->fresh()->waste_treatment_approval_id)->toBe($approval->id)
        // Spec 008 (FR-005): antes Clasificado; la delegada deja Aprobado.
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED);
});

test('spec 006 FR-011: la delegada rechaza (422) una evaluation_request_id que no es una solicitud PENDING de ese residuo dirigida al Subgestor', function (string $case) {
    ['generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor, 'root' => $root] = werChain();
    $branchTreatment = werExternalGestorFor($subgestor);
    $requestId = match ($case) {
        'otro destinatario' => werRequest($waste, werOrganizationWithRole('GESTOR'))->id,
        'no pendiente' => tap($root)->forceFill(['status' => WasteEvaluationRequest::STATUS_DECLINED])->save() ? $root->id : null,
        'otro residuo' => werRequest(Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_IN_REVIEW]), $subgestor, ['recipient_role' => WasteEvaluationRequest::ROLE_SUBGESTOR])->id,
    };

    $this->actingAs(werActor(['treatment_approvals.assign_delegated'], $subgestor->id))
        ->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
            'branch_treatment_id' => $branchTreatment->id,
            'technical_notes' => 'x',
            'evaluation_request_id' => $requestId,
        ])->assertUnprocessable()->assertJsonValidationErrors('evaluation_request_id');

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
})->with(['otro destinatario', 'no pendiente', 'otro residuo']);

test('spec 006 US3-1: el Subgestor ve la raíz en sus recibidas y las abilities de reenviar y delegada en el detalle', function () {
    ['subgestor' => $subgestor, 'root' => $root] = werChain();
    $actor = werActor(['treatment_approvals.read', 'treatment_approvals.create', 'treatment_approvals.assign_delegated'], $subgestor->id);

    $this->actingAs($actor)->getJson('/api/admin/evaluation-requests?scope=received')
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.recipient_role', 'SUBGESTOR')->assertJsonPath('data.0.status', 'PENDING');

    $this->actingAs($actor)->getJson("/api/admin/evaluation-requests/{$root->id}")
        ->assertOk()
        ->assertJsonPath('abilities', ['can_assign' => false, 'can_forward' => true, 'can_decline' => true, 'can_register_delegated' => true]);

    // Sin assign_delegated no hay delegada; sin create no reenvía ni declina.
    $this->actingAs(werActor(['treatment_approvals.read', 'treatment_approvals.create'], $subgestor->id))
        ->getJson("/api/admin/evaluation-requests/{$root->id}")->assertJsonPath('abilities.can_register_delegated', false);
    $this->actingAs(werActor(['treatment_approvals.read'], $subgestor->id))
        ->getJson("/api/admin/evaluation-requests/{$root->id}")
        ->assertJsonPath('abilities', ['can_assign' => false, 'can_forward' => false, 'can_decline' => false, 'can_register_delegated' => false]);
});

// ---- R8: archivos del residuo para el destinatario de la solicitud ----

test('spec 006 R8: el Gestor destinatario de un reenvío accede a los archivos del residuo; otro Gestor recibe 403', function (string $childStatus) {
    ['waste' => $waste, 'subgestor' => $subgestor, 'gestor' => $gestor, 'root' => $root] = werChain();
    $root->forceFill(['status' => WasteEvaluationRequest::STATUS_FORWARDED])->save();
    // T029b M4: una solicitud ASSIGNED da acceso mientras su evaluación siga en curso.
    $approval = $childStatus === WasteEvaluationRequest::STATUS_ASSIGNED
        ? WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'organization_id' => $gestor->id, 'forwarded_by_organization_id' => $subgestor->id])
        : null;
    werRequest($waste, $gestor, ['requested_by_organization_id' => $subgestor->id, 'parent_request_id' => $root->id, 'status' => $childStatus, 'waste_treatment_approval_id' => $approval?->id]);
    $file = \App\Models\File::factory()->create(['entity_type' => 'WASTE', 'entity_id' => $waste->id, 'is_active' => true]);

    $this->actingAs(werActor(['treatment_approvals.read'], $gestor->id))->getJson("/api/admin/files/{$file->id}")->assertOk();
    $this->actingAs(werActor(['treatment_approvals.read', 'wastes.read'], werOrganizationWithRole('GESTOR')->id))->getJson("/api/admin/files/{$file->id}")->assertForbidden();
})->with([WasteEvaluationRequest::STATUS_PENDING, WasteEvaluationRequest::STATUS_ASSIGNED]);

test('spec 006 R8: una solicitud declinada no da acceso a los archivos, ni a otros residuos del mismo Generador', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor] = werChain();
    werRequest($waste, $gestor, ['status' => WasteEvaluationRequest::STATUS_DECLINED]);
    $file = \App\Models\File::factory()->create(['entity_type' => 'WASTE', 'entity_id' => $waste->id, 'is_active' => true]);
    $otherWaste = Waste::factory()->create(['organization_id' => $generator->id]);
    werRequest($otherWaste, $gestor);
    $actor = werActor(['treatment_approvals.read'], $gestor->id);

    $this->actingAs($actor)->getJson("/api/admin/files/{$file->id}")->assertForbidden();
});

// ---- US4 (T021): el Generador ve al Subgestor como su evaluador (FR-013, FR-018) ----

test('spec 006 FR-013: en la pestaña Tratamientos y el detalle, el Generador ve al Subgestor y nada que identifique al Gestor', function () {
    $chain = werChain();
    ['approval' => $approval] = werForwardAndAssign($this, $chain);
    $generatorUser = werActor(['treatment_approvals.read'], $chain['generator']->id);

    $list = $this->actingAs($generatorUser)->getJson("/api/admin/wastes/{$chain['waste']->id}/treatment-approvals")->assertOk();
    $detail = $this->actingAs($generatorUser)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();

    expect($list->json('data.0.organization'))->toBe(['id' => $chain['subgestor']->id, 'legal_name' => 'Subgestor Visible S.A.S.'])
        ->and($detail->json('treatment_approval.organization'))->toBe(['id' => $chain['subgestor']->id, 'legal_name' => 'Subgestor Visible S.A.S.']);

    foreach ([$list, $detail] as $response) {
        $json = json_encode($response->json());
        expect($json)->not->toContain('Gestor Real Oculto')
            ->and($json)->not->toContain('"organization_id":'.$chain['gestor']->id);
    }
});

test('spec 006 FR-013: el propio Gestor y el personal de EcoLink siguen viendo al Gestor real', function () {
    $chain = werChain();
    ['approval' => $approval] = werForwardAndAssign($this, $chain);

    foreach ([werActor(['treatment_approvals.read'], $chain['gestor']->id), werPlatformStaffActor(['treatment_approvals.read'])] as $actor) {
        $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")
            ->assertOk()->assertJsonPath('treatment_approval.organization.id', $chain['gestor']->id);
    }
});

test('spec 006 FR-013: la delegada también se muestra como del Subgestor al Generador', function () {
    ['generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor] = werChain();
    $branchTreatment = werExternalGestorFor($subgestor);
    $approval = WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id, 'organization_id' => $branchTreatment->organization_id,
        'branch_treatment_id' => $branchTreatment->id, 'delegated_by_organization_id' => $subgestor->id,
    ]);

    $this->actingAs(werActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")
        ->assertOk()->assertJsonPath('treatment_approval.organization.id', $subgestor->id);
});

test('spec 006 FR-013: en Solicitudes de Servicio el Generador ve al Subgestor en eligible-wastes y en el detalle', function () {
    $this->seed(\Database\Seeders\ServiceStatusSeeder::class);
    $chain = werChain();
    ['approval' => $approval] = werForwardAndAssign($this, $chain);
    // Spec 008 (FR-007): en la cadena hace falta también la técnica del Subgestor.
    $approval->forceFill(['technical_status' => 'APPROVED', 'intermediary_technical_status' => 'APPROVED'])->save();
    $chain['waste']->forceFill(['status' => Waste::STATUS_APPROVED])->save();
    $generatorUser = werActor(['service_requests.read'], $chain['generator']->id);

    $eligible = $this->actingAs($generatorUser)
        ->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$chain['subgestor']->id}")
        ->assertOk();
    expect($eligible->json('wastes.0.approvals.0.gestor_name'))->toBe('Subgestor Visible S.A.S.')
        ->and(json_encode($eligible->json()))->not->toContain('Gestor Real Oculto');

    $serviceRequest = \App\Models\WasteServiceRequest::factory()->create([
        'organization_id' => $chain['generator']->id,
        'counterparty_organization_id' => $chain['subgestor']->id,
        'gestor_organization_id' => $chain['gestor']->id,
    ]);
    \App\Models\WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id, 'waste_id' => $chain['waste']->id, 'waste_treatment_approval_id' => $approval->id,
    ]);

    $detail = $this->actingAs($generatorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk();
    expect($detail->json('service_request.items.0.waste_treatment_approval.organization.id'))->toBe($chain['subgestor']->id)
        ->and($detail->json('service_request.gestor_organization.id'))->toBe($chain['subgestor']->id)
        ->and(json_encode($detail->json()))->not->toContain('Gestor Real Oculto');
});

test('spec 006 FR-013: en Actividad el Generador ve al Subgestor como actor de los eventos del Gestor y no ve el reenvío', function () {
    $chain = werChain();
    werForwardAndAssign($this, $chain);
    $url = "/api/admin/wastes/{$chain['waste']->id}/activity?per_page=100";

    $generatorView = collect($this->actingAs(werActor(['audit.read'], $chain['generator']->id))->getJson($url)->assertOk()->json('data'));
    $assigned = $generatorView->firstWhere('event_type', 'WASTE_EVALUATION_ASSIGNED');

    expect($assigned['actor'])->toBeNull()
        ->and($assigned['actor_organization'])->toBe(['id' => $chain['subgestor']->id, 'legal_name' => 'Subgestor Visible S.A.S.'])
        ->and($generatorView->pluck('event_type'))->not->toContain('WASTE_EVALUATION_FORWARDED')
        ->and(json_encode($generatorView))->not->toContain('Gestor Real Oculto');

    $staffView = collect($this->actingAs(werPlatformStaffActor(['audit.read']))->getJson($url)->assertOk()->json('data'));
    expect($staffView->pluck('event_type'))->toContain('WASTE_EVALUATION_FORWARDED')
        ->and($staffView->firstWhere('event_type', 'WASTE_EVALUATION_ASSIGNED')['actor'])->not->toBeNull();
});

test('spec 006 FR-013: las enviadas del Generador muestran al Subgestor y no al Gestor del reenvío', function () {
    $chain = werChain();
    werForwardAndAssign($this, $chain);

    $response = $this->actingAs(werActor(['treatment_approvals.read'], $chain['generator']->id))
        ->getJson('/api/admin/evaluation-requests?scope=sent')->assertOk();

    expect($response->json('total'))->toBe(1)
        ->and($response->json('data.0.recipient_organization.id'))->toBe($chain['subgestor']->id)
        ->and(json_encode($response->json()))->not->toContain('Gestor Real Oculto');
});

test('spec 006 FR-018: evaluating_organizations para el Generador: contraparte visible con su etapa, sin declinadas ni rechazadas', function () {
    $chain = werChain();
    $direct = werOrganizationWithRole('GESTOR');
    werLinkGestor($chain['generator'], $direct);
    werRequest($chain['waste'], $direct);
    $evaluating = werOrganizationWithRole('GESTOR');
    WasteTreatmentApproval::factory()->create(['waste_id' => $chain['waste']->id, 'organization_id' => $evaluating->id, 'technical_status' => 'PENDING']);
    WasteTreatmentApproval::factory()->create(['waste_id' => $chain['waste']->id, 'technical_status' => 'REJECTED']);
    werRequest($chain['waste'], werOrganizationWithRole('GESTOR'), ['status' => WasteEvaluationRequest::STATUS_DECLINED]);
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])->assertOk();

    $owner = werActor(['wastes.read'], $chain['generator']->id);
    $entries = collect($this->actingAs($owner)->getJson("/api/admin/wastes/{$chain['waste']->id}")->assertOk()->json('waste.evaluating_organizations'))->keyBy('organization.id');

    expect($entries->keys()->sort()->values()->all())->toBe(collect([$chain['subgestor']->id, $direct->id, $evaluating->id])->sort()->values()->all())
        ->and($entries[$chain['subgestor']->id]['role'])->toBe('SUBGESTOR')
        ->and($entries[$chain['subgestor']->id]['stage'])->toBe('FORWARDED')
        ->and($entries[$chain['subgestor']->id])->not->toHaveKey('forwarded_to')
        ->and($entries[$direct->id]['stage'])->toBe('PENDING')
        ->and($entries[$evaluating->id]['stage'])->toBe('IN_EVALUATION')
        ->and($entries[$evaluating->id]['since'])->not->toBeNull();
});

test('spec 006 FR-018: tras la asignación, el Generador ve al Subgestor IN_EVALUATION y EcoLink ve el forwarded_to; un Gestor no recibe la clave', function () {
    $chain = werChain();
    werForwardAndAssign($this, $chain);
    $url = "/api/admin/wastes/{$chain['waste']->id}";

    $generatorEntries = $this->actingAs(werActor(['wastes.read'], $chain['generator']->id))->getJson($url)->json('waste.evaluating_organizations');
    expect($generatorEntries)->toHaveCount(1)
        ->and($generatorEntries[0]['organization']['id'])->toBe($chain['subgestor']->id)
        ->and($generatorEntries[0]['stage'])->toBe('IN_EVALUATION')
        ->and(json_encode($generatorEntries))->not->toContain('Gestor Real Oculto');

    $staffEntries = $this->actingAs(werPlatformStaffActor(['wastes.read']))->getJson($url)->json('waste.evaluating_organizations');
    expect($staffEntries)->toHaveCount(1)
        ->and($staffEntries[0]['organization']['id'])->toBe($chain['subgestor']->id)
        ->and($staffEntries[0]['forwarded_to'])->toBe(['id' => $chain['gestor']->id, 'legal_name' => 'Gestor Real Oculto S.A.S.']);

    $linkedGestor = werOrganizationWithRole('GESTOR');
    werLinkGestor($chain['generator'], $linkedGestor);
    expect($this->actingAs(werActor(['wastes.read'], $linkedGestor->id))->getJson($url)->assertOk()->json('waste'))
        ->not->toHaveKey('evaluating_organizations');
});

// ---- US5 (T023): declinar (FR-014) ----

test('spec 006 FR-014: declinar exige motivo (422)', function () {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", [])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", ['reason' => str_repeat('a', 1001)])
        ->assertUnprocessable()->assertJsonValidationErrors('reason');
});

test('spec 006 FR-014: declina el destinatario con el permiso de su papel: Gestor evaluate, Subgestor create; otro recibe 403', function () {
    ['gestor' => $gestor, 'request' => $request] = werPendingRequestToGestor();
    $url = "/api/admin/evaluation-requests/{$request->id}/decline";

    $this->actingAs(werActor(['treatment_approvals.create'], $gestor->id))->postJson($url, ['reason' => 'x'])->assertForbidden();
    $this->actingAs(werActor(['treatment_approvals.evaluate'], werOrganizationWithRole('GESTOR')->id))->postJson($url, ['reason' => 'x'])->assertForbidden();

    ['root' => $root, 'subgestor' => $subgestor] = werChain();
    $this->actingAs(werActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson("/api/admin/evaluation-requests/{$root->id}/decline", ['reason' => 'x'])->assertForbidden();
    $this->actingAs(werActor(['treatment_approvals.create'], $subgestor->id))
        ->postJson("/api/admin/evaluation-requests/{$root->id}/decline", ['reason' => 'No tenemos Gestor para esto.'])
        ->assertOk()->assertJsonPath('evaluation_request.status', 'DECLINED');
});

test('spec 006 FR-014: declinar una raíz sin otro trabajo activo deja la solicitud DECLINED y el residuo en Declarado', function () {
    ['waste' => $waste, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $response = $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", ['reason' => 'No tratamos esta corriente.'])
        ->assertOk();

    expect(array_keys($response->json()))->toBe(['evaluation_request'])
        ->and($response->json('evaluation_request.decline_reason'))->toBe('No tratamos esta corriente.')
        ->and($response->json('evaluation_request.declined_at'))->not->toBeNull();

    $fresh = $request->fresh();
    expect($fresh->status)->toBe(WasteEvaluationRequest::STATUS_DECLINED)
        ->and($fresh->declined_by)->toBe($evaluator->id)
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED)
        ->and(SecurityLog::query()->where('event_type', 'WASTE_EVALUATION_DECLINED')->where('metadata->waste_evaluation_request_id', $request->id)->exists())->toBeTrue();
});

test('spec 006 FR-014: con otra evaluación activa el residuo sigue En Revisión tras declinar', function () {
    ['waste' => $waste, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'technical_status' => 'PENDING']);

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", ['reason' => 'x'])->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('spec 006 US5-3: si G declina la hija, la raíz de S vuelve a PENDING y el residuo sigue En Revisión', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();
    $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id])->assertOk();
    $child = WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->sole();

    $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->postJson("/api/admin/evaluation-requests/{$child->id}/decline", ['reason' => 'Sin capacidad este mes.'])->assertOk();

    expect($child->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_DECLINED)
        ->and($root->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_PENDING)
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);

    // S puede reenviar a otro Gestor después.
    $other = werOrganizationWithRole('GESTOR');
    werLinkSubgestorToGestor($root->recipient, $other);
    $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $other->id])->assertOk();
});

test('spec 006 FR-014: no se puede declinar una solicitud ASSIGNED o DECLINED (422)', function (string $status) {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $request->forceFill(['status' => $status])->save();

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", ['reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
})->with([WasteEvaluationRequest::STATUS_ASSIGNED, WasteEvaluationRequest::STATUS_DECLINED]);

test('spec 006 FR-014: can_decline es true para el Gestor destinatario de una solicitud pendiente', function () {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $this->actingAs($evaluator)->getJson("/api/admin/evaluation-requests/{$request->id}")
        ->assertOk()->assertJsonPath('abilities', ['can_assign' => true, 'can_forward' => false, 'can_decline' => true, 'can_register_delegated' => false]);
});

// ---- US6 (T026): avisos (FR-012, FR-014, FR-015) ----

test('spec 006 FR-015: al crear la solicitud se avisa al destinatario: Gestor con evaluate, Subgestor con create, y a nadie más', function () {
    Notification::fake();
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'subgestor' => $subgestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    $gestorEvaluator = werActor(['treatment_approvals.evaluate'], $gestor->id);
    $gestorOther = werActor(['treatment_approvals.create'], $gestor->id);
    $subgestorAttendant = werActor(['treatment_approvals.create'], $subgestor->id);
    $generatorEditor = werActor(['wastes.update'], $generator->id);

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", ['recipient_organization_id' => $gestor->id])->assertCreated();

    Notification::assertSentTo($gestorEvaluator, WasteEvaluationRequestedNotification::class, function ($notification) use ($gestorEvaluator, $generator, $waste) {
        $text = implode("\n", $notification->toMail($gestorEvaluator)->introLines);

        return str_contains($text, $generator->legal_name) && str_contains($text, $waste->name);
    });
    Notification::assertNotSentTo($gestorOther, WasteEvaluationRequestedNotification::class);
    Notification::assertNotSentTo($generatorEditor, WasteEvaluationRequestedNotification::class);
    Notification::assertNotSentTo($subgestorAttendant, WasteEvaluationRequestedNotification::class);

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", ['recipient_organization_id' => $subgestor->id])->assertCreated();
    Notification::assertSentTo($subgestorAttendant, WasteEvaluationRequestedNotification::class);
});

test('spec 006 FR-015: al reenviar se avisa a G nombrando a S como solicitante, sin nombrar al Generador', function () {
    Notification::fake();
    ['gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();
    $gestorEvaluator = werActor(['treatment_approvals.evaluate'], $gestor->id);

    $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id])->assertOk();

    Notification::assertSentTo($gestorEvaluator, WasteEvaluationRequestedNotification::class, function ($notification) use ($gestorEvaluator) {
        $mail = $notification->toMail($gestorEvaluator);
        $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);

        return str_contains($text, 'Subgestor Visible S.A.S.') && ! str_contains($text, 'Generador Oculto');
    });
});

test('spec 006 FR-012: cuando G asigna en un reenvío se avisa a S (create) y no al Generador', function () {
    Notification::fake();
    $chain = werChain();
    $subgestorAttendant = werActor(['treatment_approvals.create'], $chain['subgestor']->id);
    $generatorEditor = werActor(['wastes.update'], $chain['generator']->id);

    werForwardAndAssign($this, $chain);

    Notification::assertSentTo($subgestorAttendant, WasteEvaluationAssignedNotification::class, function ($notification) use ($subgestorAttendant) {
        return str_contains(implode("\n", $notification->toMail($subgestorAttendant)->introLines), 'Gestor Real Oculto');
    });
    Notification::assertNotSentTo($generatorEditor, WasteEvaluationAssignedNotification::class);
});

test('spec 006 FR-014: declinar una raíz avisa al Generador (wastes.update) con el motivo', function () {
    Notification::fake();
    ['generator' => $generator, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $generatorEditor = werActor(['wastes.update'], $generator->id);
    $generatorReader = werActor(['wastes.read'], $generator->id);

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", ['reason' => 'Corriente fuera de licencia.'])->assertOk();

    Notification::assertSentTo($generatorEditor, WasteEvaluationDeclinedNotification::class, function ($notification) use ($generatorEditor) {
        return str_contains(implode("\n", $notification->toMail($generatorEditor)->introLines), 'Corriente fuera de licencia.');
    });
    Notification::assertNotSentTo($generatorReader, WasteEvaluationDeclinedNotification::class);
});

test('spec 006 US5-3: declinar una hija avisa a S (create) y nunca al Generador', function () {
    Notification::fake();
    ['generator' => $generator, 'gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();
    $subgestorAttendant = werActor(['treatment_approvals.create'], $root->recipient_organization_id);
    $generatorEditor = werActor(['wastes.update'], $generator->id);
    $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id])->assertOk();
    $child = WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->sole();

    $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->postJson("/api/admin/evaluation-requests/{$child->id}/decline", ['reason' => 'Sin cupo.'])->assertOk();

    Notification::assertSentTo($subgestorAttendant, WasteEvaluationDeclinedNotification::class);
    Notification::assertNotSentTo($generatorEditor, WasteEvaluationDeclinedNotification::class);
});

test('spec 006 FR-013 (WF-WST-014): el correo de corrección pedido por G en un reenvío nombra a S, no a G', function () {
    Notification::fake();
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();
    $generatorEditor = werActor(['wastes.update'], $generator->id);
    $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id])->assertOk();

    $this->actingAs(werActor(['wastes.reject'], $gestor->id))
        ->postJson("/api/admin/wastes/{$waste->id}/reject", ['reason' => 'Falta la hoja de seguridad'])->assertOk();

    Notification::assertSentTo($generatorEditor, WasteRejectedNotification::class, function ($notification) use ($generatorEditor) {
        $mail = $notification->toMail($generatorEditor);
        $text = implode("\n", [$mail->subject, ...$mail->introLines, ...$mail->outroLines]);

        return str_contains($text, 'Subgestor Visible S.A.S.') && ! str_contains($text, 'Gestor Real Oculto');
    });
});

// ---- Concurrencia: lectura con bloqueo dentro de la transacción ----

test('concurrencia: si otra petición asigna la solicitud mientras se declina, el declinar responde 422 y no la pisa', function () {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();

    $assignedMeanwhile = false;
    Event::listen(TransactionBeginning::class, function () use ($request, &$assignedMeanwhile) {
        if (! $assignedMeanwhile) {
            $assignedMeanwhile = true;
            DB::table('waste_evaluation_requests')->where('id', $request->id)->update(['status' => WasteEvaluationRequest::STATUS_ASSIGNED]);
        }
    });

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/decline", ['reason' => 'x'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    // El cambio simulado ocurre dentro del savepoint de la petición y se
    // revierte con el 422; lo que importa es que el declinar no se aplicó.
    expect($assignedMeanwhile)->toBeTrue()
        ->and($request->fresh()->status)->not->toBe(WasteEvaluationRequest::STATUS_DECLINED)
        ->and($request->fresh()->decline_reason)->toBeNull();
});

test('concurrencia: si otra petición declina la solicitud mientras se asigna, el asignar responde 422 y no crea evaluación', function () {
    ['gestor' => $gestor, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $branchTreatment = werBranchTreatmentFor($gestor);

    $declinedMeanwhile = false;
    Event::listen(TransactionBeginning::class, function () use ($request, &$declinedMeanwhile) {
        if (! $declinedMeanwhile) {
            $declinedMeanwhile = true;
            DB::table('waste_evaluation_requests')->where('id', $request->id)->update(['status' => WasteEvaluationRequest::STATUS_DECLINED]);
        }
    });

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", ['branch_treatment_id' => $branchTreatment->id])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    expect($declinedMeanwhile)->toBeTrue()
        ->and(WasteTreatmentApproval::query()->exists())->toBeFalse();
});

test('concurrencia: si otra petición reenvía la raíz mientras se reenvía, la segunda responde 422', function () {
    ['gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();

    $forwardedMeanwhile = false;
    Event::listen(TransactionBeginning::class, function () use ($root, &$forwardedMeanwhile) {
        if (! $forwardedMeanwhile) {
            $forwardedMeanwhile = true;
            DB::table('waste_evaluation_requests')->where('id', $root->id)->update(['status' => WasteEvaluationRequest::STATUS_FORWARDED]);
        }
    });

    $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id])
        ->assertUnprocessable()->assertJsonValidationErrors('status');

    expect(WasteEvaluationRequest::query()->where('parent_request_id', $root->id)->exists())->toBeFalse();
});

// ---- T027b: la compatibilidad de corrientes es recomendación, nunca bloqueo (FR-019, FR-020) ----

/** Tratamiento de sede con su catálogo de corrientes permitidas. */
function werBranchTreatmentAllowing(Organization $gestor, WasteStream $stream, array $attributes = []): BranchTreatment
{
    $branchTreatment = werBranchTreatmentFor($gestor, $attributes);
    $branchTreatment->allowedWasteStreams()->sync([$stream->id]);

    return $branchTreatment;
}

test('spec 006 FR-019/FR-020: available con own_only devuelve solo los tratamientos activos propios, con compatibilidad y sin excluir los que no coinciden', function () {
    $gestor = werOrganizationWithRole('GESTOR');
    $wasteStream = WasteStream::factory()->create();
    $otherStream = WasteStream::factory()->create();
    $mismatch = werBranchTreatmentAllowing($gestor, $otherStream);
    $unrestricted = werBranchTreatmentFor($gestor);
    $match = werBranchTreatmentAllowing($gestor, $wasteStream);
    werBranchTreatmentFor($gestor, ['is_active' => false]);
    $foreign = werBranchTreatmentFor(werOrganizationWithRole('GESTOR'));

    $response = $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->getJson("/api/admin/branch-treatments/available?own_only=1&waste_stream_ids[]={$wasteStream->id}")
        ->assertOk();

    $rows = collect($response->json('branch_treatments'));
    expect($rows->pluck('id')->all())->toBe([$match->id, $unrestricted->id, $mismatch->id])
        ->and($rows->pluck('compatibility')->all())->toBe(['match', 'unrestricted', 'mismatch'])
        ->and($rows->pluck('id'))->not->toContain($foreign->id);
});

test('spec 006 FR-019: asignar un tratamiento que no coincide con las corrientes del residuo se acepta (sin 422)', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $wasteStream = WasteStream::factory()->create();
    $waste->wasteStreams()->sync([$wasteStream->id => ['organization_id' => $waste->organization_id]]);
    $mismatch = werBranchTreatmentAllowing($gestor, WasteStream::factory()->create());

    $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$request->id}/assign-treatment", [
        'branch_treatment_id' => $mismatch->id,
    ])->assertOk();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole()->branch_treatment_id)->toBe($mismatch->id);
});

test('spec 006 FR-019: "Ofrecer mi tratamiento" acepta un tratamiento que no coincide (sin 422)', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor] = werGeneratorWithCounterparties();
    $wasteStream = WasteStream::factory()->create();
    $waste->wasteStreams()->sync([$wasteStream->id => ['organization_id' => $waste->organization_id]]);
    $mismatch = werBranchTreatmentAllowing($gestor, WasteStream::factory()->create());

    $this->actingAs(werActor(['treatment_approvals.create'], $gestor->id))
        ->postJson("/api/admin/wastes/{$waste->id}/treatment-approvals", ['branch_treatment_id' => $mismatch->id])
        ->assertCreated();
});

test('spec 006 FR-020: la delegada del Subgestor solo admite Gestores externos vinculados a él', function () {
    ['waste' => $waste, 'subgestor' => $subgestor, 'root' => $root] = werChain();
    $linked = werExternalGestorFor($subgestor);
    $unlinked = werBranchTreatmentFor(werOrganizationWithRole('GESTOR', operatesInPlatform: false));
    $actor = werActor(['treatment_approvals.assign_delegated'], $subgestor->id);
    $url = "/api/admin/wastes/{$waste->id}/delegated-treatment-approvals";

    $this->actingAs($actor)->postJson($url, ['branch_treatment_id' => $unlinked->id, 'technical_notes' => 'x', 'evaluation_request_id' => $root->id])
        ->assertForbidden();
    expect($root->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_PENDING);

    // El listado de la delegada ofrece solo el vinculado.
    $ids = collect($this->actingAs($actor)->getJson('/api/admin/branch-treatments/available?delegated_only=1')->assertOk()->json('branch_treatments'))->pluck('id');
    expect($ids)->toContain($linked->id)->not->toContain($unlinked->id);

    $this->actingAs($actor)->postJson($url, ['branch_treatment_id' => $linked->id, 'technical_notes' => 'x', 'evaluation_request_id' => $root->id])
        ->assertCreated();
});

// Seguridad T027b: `waste_id` en `available` solo se usa si el actor puede ver
// el residuo o es destinatario de una solicitud activa o asignada de él. Si no,
// se ignora (sin 403) y la recomendación sale de las corrientes de la query.
test('spec 006 T027b: un Gestor sin acceso al residuo que llama con waste_id recibe sus tratamientos, compatibilidad desde la query y ningún dato del residuo', function () {
    $generator = Organization::factory()->create(['legal_name' => 'Generador Ajeno S.A.S.']);
    $wasteStream = WasteStream::factory()->create();
    $queryStream = WasteStream::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'name' => 'Residuo Secreto', 'status' => Waste::STATUS_IN_REVIEW]);
    $waste->wasteStreams()->sync([$wasteStream->id => ['organization_id' => $generator->id]]);
    $gestor = werOrganizationWithRole('GESTOR');
    $matchesWaste = werBranchTreatmentAllowing($gestor, $wasteStream);
    $matchesQuery = werBranchTreatmentAllowing($gestor, $queryStream);

    $response = $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))
        ->getJson("/api/admin/branch-treatments/available?own_only=1&waste_id={$waste->id}&waste_stream_ids[]={$queryStream->id}")
        ->assertOk();

    $rows = collect($response->json('branch_treatments'))->keyBy('id');
    expect($rows[$matchesQuery->id]['compatibility'])->toBe('match')
        ->and($rows[$matchesWaste->id]['compatibility'])->toBe('mismatch')
        ->and(json_encode($response->json()))->not->toContain('Residuo Secreto')
        ->and(json_encode($response->json()))->not->toContain('Generador Ajeno');
});

test('spec 006 T027b: el destinatario de una solicitud del residuo recibe la compatibilidad calculada con las corrientes del residuo', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $wasteStream = WasteStream::factory()->create();
    $waste->wasteStreams()->sync([$wasteStream->id => ['organization_id' => $waste->organization_id]]);
    $match = werBranchTreatmentAllowing($gestor, $wasteStream);

    $this->actingAs($evaluator)->getJson("/api/admin/branch-treatments/available?own_only=1&waste_id={$waste->id}")
        ->assertOk()->assertJsonPath('branch_treatments.0.id', $match->id)->assertJsonPath('branch_treatments.0.compatibility', 'match');
});

// =============================================================================
// T029b: correcciones de la revisión de seguridad (spec 006).
// =============================================================================

// ---- A1: estado del residuo y cierre de solicitudes al pedir corrección ----

test('T029b A1: pedir corrección cierra las solicitudes vivas (raíces e hijas) y luego no se puede asignar ni reenviar', function () {
    Notification::fake();
    $chain = werChain();
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])->assertOk();
    $child = WasteEvaluationRequest::query()->where('parent_request_id', $chain['root']->id)->sole();
    $direct = werOrganizationWithRole('GESTOR');
    werLinkGestor($chain['generator'], $direct);
    $directRequest = werRequest($chain['waste'], $direct);
    $generatorEditor = werActor(['wastes.update'], $chain['generator']->id);
    $rejecter = werActor(['wastes.reject'], $chain['gestor']->id);

    $this->actingAs($rejecter)->postJson("/api/admin/wastes/{$chain['waste']->id}/reject", ['reason' => 'Falta la SDS'])->assertOk();

    foreach ([$chain['root'], $child, $directRequest] as $request) {
        $fresh = $request->fresh();
        expect($fresh->status)->toBe(WasteEvaluationRequest::STATUS_DECLINED)
            ->and($fresh->decline_reason)->toBe('Se pidió corrección del residuo')
            ->and($fresh->declined_by)->toBe($rejecter->id);
    }

    $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $chain['gestor']->id))
        ->postJson("/api/admin/evaluation-requests/{$child->id}/assign-treatment", ['branch_treatment_id' => werBranchTreatmentFor($chain['gestor'])->id])
        ->assertUnprocessable();
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])
        ->assertUnprocessable();

    expect(WasteTreatmentApproval::query()->where('waste_id', $chain['waste']->id)->exists())->toBeFalse();
    // Solo el correo de corrección: el cierre automático no avisa declinaciones.
    Notification::assertSentTo($generatorEditor, WasteRejectedNotification::class);
    Notification::assertNotSentTo($generatorEditor, WasteEvaluationDeclinedNotification::class);
    Notification::assertNotSentTo($chain['subgestorUser'], WasteEvaluationDeclinedNotification::class);
});

// Revisión de código (2026-11-06): la regla pasó de "solo DEC o REV" a "ni
// Borrador ni Suspendido", para que una evaluación en paralelo no quede
// bloqueada cuando otra contraparte ya clasificó el residuo.
test('T029b A1: con el residuo en Borrador o Suspendido no se asigna, reenvía, declina ni enlaza la delegada (422)', function (string $action) {
    ['waste' => $waste, 'subgestor' => $subgestor, 'gestor' => $gestor, 'root' => $root, 'subgestorUser' => $subgestorUser] = werChain();
    $gestorRequest = werRequest($waste, $gestor, ['requested_by_organization_id' => $subgestor->id, 'parent_request_id' => $root->id]);
    $root->forceFill(['status' => WasteEvaluationRequest::STATUS_FORWARDED])->save();
    if ($action === 'forward' || $action === 'delegada') {
        $root->forceFill(['status' => WasteEvaluationRequest::STATUS_PENDING])->save();
        $gestorRequest->forceFill(['status' => WasteEvaluationRequest::STATUS_DECLINED])->save();
    }
    // Delegada: el Subgestor no ve un residuo en Borrador ni Suspendido (403
    // por `assertActorMayDelegateTo`), así que este caso lo prueba EcoLink.
    $closedStatus = $action === 'delegada' ? Waste::STATUS_SUSPENDED : Waste::STATUS_DRAFT;
    DB::table('wastes')->where('id', $waste->id)->update(['status' => $closedStatus]);
    $evaluator = werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id);

    $response = match ($action) {
        'assign' => $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$gestorRequest->id}/assign-treatment", ['branch_treatment_id' => werBranchTreatmentFor($gestor)->id]),
        'decline' => $this->actingAs($evaluator)->postJson("/api/admin/evaluation-requests/{$gestorRequest->id}/decline", ['reason' => 'x']),
        'forward' => $this->actingAs($subgestorUser)->postJson("/api/admin/evaluation-requests/{$root->id}/forward", ['gestor_organization_id' => $gestor->id]),
        'delegada' => $this->actingAs(werPlatformStaffActor(['treatment_approvals.assign_delegated']))
            ->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
                'branch_treatment_id' => werExternalGestorFor($subgestor)->id, 'technical_notes' => 'x', 'evaluation_request_id' => $root->id,
            ]),
    };

    $response->assertUnprocessable()->assertJsonValidationErrors('waste');
    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse()
        ->and($waste->fresh()->status)->toBe($closedStatus);
})->with(['assign', 'decline', 'forward', 'delegada']);

// ---- A2 y M2: nada que identifique al Gestor del lado del Generador ----

/**
 * Comprueba que una evaluación serializada para el Generador no lleve nada del
 * Gestor real: ni sus ids, ni el tratamiento de sede, ni la licencia.
 */
function werExpectNoGestorTraces(array $approval, Organization $subgestor): void
{
    expect($approval)->not->toHaveKeys(['organization_id', 'tenant_organization_id', 'branch_treatment_id', 'branch_treatment', 'technical_approved_by', 'commercial_approved_by'])
        ->and($approval['organization'])->toBe(['id' => $subgestor->id, 'legal_name' => $subgestor->legal_name])
        ->and(array_keys($approval['treatment']))->toBe(['id', 'name']);
}

test('T029b A2: indexForWaste y show no envían al Generador el tratamiento de sede, la licencia ni ids del Gestor', function () {
    $chain = werChain();
    ['approval' => $approval] = werForwardAndAssign($this, $chain);
    BranchTreatment::query()->whereKey($approval->branch_treatment_id)->update(['environmental_license_number' => 'LIC-SECRETA-77', 'operational_name' => 'Horno Secreto']);
    $generatorUser = werActor(['treatment_approvals.read'], $chain['generator']->id);

    $list = $this->actingAs($generatorUser)->getJson("/api/admin/wastes/{$chain['waste']->id}/treatment-approvals")->assertOk();
    $detail = $this->actingAs($generatorUser)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();

    werExpectNoGestorTraces($list->json('data.0'), $chain['subgestor']);
    werExpectNoGestorTraces($detail->json('treatment_approval'), $chain['subgestor']);
    foreach ([$list, $detail] as $response) {
        $json = json_encode($response->json());
        expect($json)->not->toContain('LIC-SECRETA-77')->not->toContain('Horno Secreto')->not->toContain('environmental_license_number');
    }
});

test('T029b A2/M2: en Solicitudes de Servicio el Generador recibe el id y el nombre de la contraparte, sin tratamiento de sede ni ids del Gestor', function () {
    $this->seed(\Database\Seeders\ServiceStatusSeeder::class);
    $chain = werChain();
    ['approval' => $approval] = werForwardAndAssign($this, $chain);
    // Spec 008 (FR-007): en la cadena hace falta también la técnica del Subgestor.
    $approval->forceFill(['technical_status' => 'APPROVED', 'intermediary_technical_status' => 'APPROVED'])->save();
    $chain['waste']->forceFill(['status' => Waste::STATUS_APPROVED])->save();
    $generatorUser = werActor(['service_requests.read'], $chain['generator']->id);

    $eligible = $this->actingAs($generatorUser)
        ->getJson("/api/admin/service-requests/eligible-wastes?counterparty_organization_id={$chain['subgestor']->id}")->assertOk();
    expect($eligible->json('wastes.0.approvals.0.gestor_organization_id'))->toBe($chain['subgestor']->id);

    $serviceRequest = \App\Models\WasteServiceRequest::factory()->create([
        'organization_id' => $chain['generator']->id,
        'counterparty_organization_id' => $chain['subgestor']->id,
        'gestor_organization_id' => $chain['gestor']->id,
    ]);
    \App\Models\WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id, 'waste_id' => $chain['waste']->id, 'waste_treatment_approval_id' => $approval->id,
    ]);

    $detail = $this->actingAs($generatorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk();
    expect($detail->json('service_request.gestor_organization_id'))->toBe($chain['subgestor']->id);
    werExpectNoGestorTraces($detail->json('service_request.items.0.waste_treatment_approval'), $chain['subgestor']);

    $index = $this->actingAs($generatorUser)->getJson('/api/admin/service-requests')->assertOk();
    expect($index->json('data.0.gestor_organization_id'))->toBe($chain['subgestor']->id)
        ->and(json_encode($index->json()))->not->toContain('Gestor Real Oculto');
});

test('T029b M2: la descripción de la delegada no lleva el id del Gestor', function () {
    ['waste' => $waste, 'subgestor' => $subgestor, 'root' => $root] = werChain();
    $branchTreatment = werExternalGestorFor($subgestor);

    $this->actingAs(werActor(['treatment_approvals.assign_delegated'], $subgestor->id))
        ->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
            'branch_treatment_id' => $branchTreatment->id, 'technical_notes' => 'x', 'evaluation_request_id' => $root->id,
        ])->assertCreated();

    $description = SecurityLog::query()->where('event_type', 'WASTE_TREATMENT_APPROVAL_DELEGATED')->sole()->description;
    expect($description)->not->toContain("'{$branchTreatment->organization_id}'");
});

test('T029b A2: available sin own_only ni delegated_only responde 422 para quien no es EcoLink; EcoLink sí lo explora', function () {
    $gestor = werOrganizationWithRole('GESTOR');
    werBranchTreatmentFor($gestor);

    $this->actingAs(werActor(WER_EVALUATOR_PERMISSIONS, $gestor->id))->getJson('/api/admin/branch-treatments/available')
        ->assertUnprocessable()->assertJsonValidationErrors('own_only');
    $this->actingAs(werPlatformStaffActor())->getJson('/api/admin/branch-treatments/available')->assertOk();
});

// ---- M1: canales distintos para raíces e hijas ----

test('T029b M1: S reenvía a G y el Generador también puede pedirle directo a G, sin 422', function () {
    $chain = werChain();
    werLinkGestor($chain['generator'], $chain['gestor']);
    $owner = werActor(WER_REQUESTER_PERMISSIONS, $chain['generator']->id);
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])->assertOk();

    // La hija de S no cuenta como solicitud del Generador.
    $counterparties = collect($this->actingAs($owner)->getJson("/api/admin/wastes/{$chain['waste']->id}/evaluation-counterparties")->json('counterparties'))->keyBy('id');
    expect($counterparties[$chain['gestor']->id]['has_active_request'])->toBeFalse();

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$chain['waste']->id}/evaluation-requests", [
        'recipient_organization_id' => $chain['gestor']->id,
    ])->assertCreated();

    expect(WasteEvaluationRequest::query()->where('recipient_organization_id', $chain['gestor']->id)->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)->count())->toBe(2);
});

test('T029b M1: el Generador no puede pedir a G al revés, si G ya tiene una raíz activa: 422', function () {
    $chain = werChain();
    werLinkGestor($chain['generator'], $chain['gestor']);
    $owner = werActor(WER_REQUESTER_PERMISSIONS, $chain['generator']->id);
    $url = "/api/admin/wastes/{$chain['waste']->id}/evaluation-requests";

    $this->actingAs($owner)->postJson($url, ['recipient_organization_id' => $chain['gestor']->id])->assertCreated();
    $this->actingAs($owner)->postJson($url, ['recipient_organization_id' => $chain['gestor']->id])->assertUnprocessable();
    // Y S puede reenviar a G igual: canal distinto.
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])->assertOk();
});

// ---- M3: Actividad de terceros vinculados ----

test('T029b M3: un Gestor vinculado ajeno a la solicitud no ve sus eventos WASTE_EVALUATION_* en la Actividad; el destinatario sí', function () {
    ['generator' => $generator, 'waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties();
    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", ['recipient_organization_id' => $gestor->id])->assertCreated();
    $third = werOrganizationWithRole('GESTOR');
    werLinkGestor($generator, $third);
    $url = "/api/admin/wastes/{$waste->id}/activity?per_page=100";

    $thirdEvents = collect($this->actingAs(werActor(['audit.read'], $third->id))->getJson($url)->assertOk()->json('data'))->pluck('event_type');
    $recipientEvents = collect($this->actingAs(werActor(['audit.read'], $gestor->id))->getJson($url)->assertOk()->json('data'))->pluck('event_type');

    expect($thirdEvents)->not->toContain('WASTE_EVALUATION_REQUESTED')
        ->and($recipientEvents)->toContain('WASTE_EVALUATION_REQUESTED');
});

// ---- M4: archivos con una solicitud ASSIGNED ----

test('T029b M4: con la solicitud ASSIGNED, los archivos solo mientras la evaluación siga activa, sin rechazo técnico ni cancelación', function (string $case) {
    $chain = werChain();
    ['child' => $child, 'approval' => $approval] = werForwardAndAssign($this, $chain);
    $file = \App\Models\File::factory()->create(['entity_type' => 'WASTE', 'entity_id' => $chain['waste']->id, 'is_active' => true]);
    match ($case) {
        'inactiva' => $approval->forceFill(['is_active' => false])->save(),
        'rechazada' => $approval->forceFill(['technical_status' => 'REJECTED'])->save(),
        'cancelada' => $approval->forceFill(['commercial_status' => 'CANCELLED'])->save(),
    };

    $this->actingAs(werActor(['treatment_approvals.read'], $chain['gestor']->id))->getJson("/api/admin/files/{$file->id}")->assertForbidden();
})->with(['inactiva', 'rechazada', 'cancelada']);

// ---- B1, B2, B3, B4, B6, B7 ----

test('T029b B1: un Subgestor destinatario no asigna tratamiento aunque tenga treatment_approvals.evaluate (403)', function () {
    ['subgestor' => $subgestor, 'root' => $root] = werChain();

    $this->actingAs(werActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson("/api/admin/evaluation-requests/{$root->id}/assign-treatment", ['branch_treatment_id' => werBranchTreatmentFor(werOrganizationWithRole('GESTOR'))->id])
        ->assertForbidden();
});

test('T029b B2: una solicitud DECLINED muestra solo la cabecera y el motivo, sin el detalle técnico del residuo', function () {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $request->forceFill(['status' => WasteEvaluationRequest::STATUS_DECLINED, 'decline_reason' => 'Sin cupo'])->save();

    $response = $this->actingAs($evaluator)->getJson("/api/admin/evaluation-requests/{$request->id}")->assertOk();

    expect($response->json('evaluation_request.decline_reason'))->toBe('Sin cupo')
        ->and(array_keys($response->json('evaluation_request.waste')))->toBe(['id', 'code', 'name']);
});

test('T029b B3: la delegada sin evaluation_request_id enlaza sola la raíz PENDING del Subgestor para ese residuo', function () {
    ['waste' => $waste, 'subgestor' => $subgestor, 'root' => $root] = werChain();

    $this->actingAs(werActor(['treatment_approvals.assign_delegated'], $subgestor->id))
        ->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
            'branch_treatment_id' => werExternalGestorFor($subgestor)->id, 'technical_notes' => 'x',
        ])->assertCreated();

    expect($root->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($root->fresh()->waste_treatment_approval_id)->toBe(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->sole()->id);
});

test('T029b B4: el motivo con Markdown no se convierte en enlace en los correos', function () {
    $waste = Waste::factory()->create(['name' => 'Aceite', 'code' => 'RES-1']);
    $user = User::factory()->create();
    $reason = 'Ver [aquí](http://phishing.example/x) **urgente**';

    foreach ([
        new WasteEvaluationDeclinedNotification($waste, 'Gestor S.A.S.', $reason, isForward: false),
        new WasteRejectedNotification($waste, 'Gestor S.A.S.', $reason),
    ] as $notification) {
        $html = (string) $notification->toMail($user)->render();

        expect($html)->not->toContain('href="http://phishing.example/x"')
            ->and($html)->not->toContain('<strong>urgente</strong>')
            ->and($html)->toContain('phishing.example');
    }
});

// Revisión de seguridad automática (2026-11-06): no solo el motivo; el
// nombre/código del residuo y los nombres de organizaciones también los
// escribe un usuario y llegan al correo de OTRA organización.
test('T029b B4: nombres de residuo y de organizaciones con Markdown no se convierten en enlace en ningún correo', function () {
    $evil = '[clic](http://phishing.example/y) **x**';
    $waste = Waste::factory()->create(['name' => "Aceite {$evil}", 'code' => "RES-{$evil}"]);
    $user = User::factory()->create();

    foreach ([
        new WasteEvaluationRequestedNotification($waste, "Org {$evil}", isForward: true),
        new WasteEvaluationAssignedNotification($waste, "Gestor {$evil}", "Trat {$evil}"),
        new WasteEvaluationDeclinedNotification($waste, "Gestor {$evil}", 'motivo', isForward: false),
        new WasteRejectedNotification($waste, "Gestor {$evil}", 'motivo'),
    ] as $notification) {
        $html = (string) $notification->toMail($user)->render();

        expect($html)->not->toContain('href="http://phishing.example/y"')
            ->and($html)->not->toContain('<strong>x</strong>')
            ->and($html)->toContain('phishing.example');
    }
});

test('T029b B6: la base rechaza un estado o un papel inválidos y no deja borrar un residuo con solicitudes', function () {
    ['waste' => $waste, 'request' => $request] = werPendingRequestToGestor();

    expect(fn () => DB::table('waste_evaluation_requests')->where('id', $request->id)->update(['status' => 'OTRO']))->toThrow(\Illuminate\Database\QueryException::class);
});

test('T029b B6: el papel inválido también se rechaza', function () {
    ['request' => $request] = werPendingRequestToGestor();

    expect(fn () => DB::table('waste_evaluation_requests')->where('id', $request->id)->update(['recipient_role' => 'OTRO']))->toThrow(\Illuminate\Database\QueryException::class);
});

test('T029b B6: no se puede borrar físicamente un residuo con solicitudes', function () {
    ['waste' => $waste] = werPendingRequestToGestor();

    expect(fn () => DB::table('wastes')->where('id', $waste->id)->delete())->toThrow(\Illuminate\Database\QueryException::class);
});

test('T029b B7: declinar tiene límite de peticiones por minuto (429)', function () {
    ['request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $url = "/api/admin/evaluation-requests/{$request->id}/decline";

    for ($i = 0; $i < 10; $i++) {
        $this->actingAs($evaluator)->postJson($url, [])->assertUnprocessable();
    }

    $this->actingAs($evaluator)->postJson($url, [])->assertStatus(429);
});

// ---- Ajustes tras la prueba en navegador (2026-11-06) ----

// FR-002/FR-020: el Generador nunca escoge tratamiento, tampoco por la delegada.
test('spec 006 FR-002/FR-020: can_register_delegated_evaluation solo para EcoLink o un Subgestor vinculado con assign_delegated', function () {
    ['generator' => $generator, 'waste' => $waste, 'subgestor' => $subgestor] = werChain();
    $linkedGestor = werOrganizationWithRole('GESTOR');
    werLinkGestor($generator, $linkedGestor);
    $url = "/api/admin/wastes/{$waste->id}";
    $perms = ['wastes.read', 'treatment_approvals.assign_delegated'];

    $cases = [
        [werActor($perms, $generator->id), false],
        [werActor($perms, $subgestor->id), true],
        [werActor(['wastes.read'], $subgestor->id), false],
        [werActor($perms, $linkedGestor->id), false],
        [werPlatformStaffActor($perms), true],
    ];

    foreach ($cases as [$actor, $expected]) {
        $this->actingAs($actor)->getJson($url)->assertOk()->assertJsonPath('waste.can_register_delegated_evaluation', $expected);
    }
});

test('spec 006 FR-002/FR-020: el dueño del residuo no registra la delegada aunque tenga el permiso y vínculo con un Gestor externo (403)', function () {
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_DECLARED]);
    $external = werOrganizationWithRole('GESTOR', operatesInPlatform: false);
    // Caso borde: la organización dueña también figura como Subgestor vinculada a un Gestor externo.
    werLinkSubgestorToGestor($generator, $external);

    $this->actingAs(werActor(['treatment_approvals.assign_delegated'], $generator->id))
        ->postJson("/api/admin/wastes/{$waste->id}/delegated-treatment-approvals", [
            'branch_treatment_id' => werBranchTreatmentFor($external)->id, 'technical_notes' => 'x',
        ])->assertForbidden();

    expect(WasteTreatmentApproval::query()->where('waste_id', $waste->id)->exists())->toBeFalse();
});

test('spec 006 R8: el detalle de la solicitud trae la frecuencia de generación del residuo', function () {
    ['waste' => $waste, 'request' => $request, 'evaluator' => $evaluator] = werPendingRequestToGestor();
    $frequency = \App\Models\GenerationFrequency::factory()->create(['name' => 'Mensual']);
    $waste->forceFill(['generation_frequency_id' => $frequency->id])->save();

    $this->actingAs($evaluator)->getJson("/api/admin/evaluation-requests/{$request->id}")
        ->assertOk()
        ->assertJsonPath('evaluation_request.waste.generation_frequency.id', $frequency->id)
        ->assertJsonPath('evaluation_request.waste.generation_frequency.name', 'Mensual');
});

// ---- Revisión de código (2026-11-06) ----

// Error 1: evaluaciones en paralelo. Si otra contraparte ya clasificó el
// residuo, las solicitudes vivas de las demás se siguen atendiendo y el
// residuo no retrocede.
test('revisión de código: con el residuo Clasificado por otro Gestor, S declina o reenvía, G asigna, y el residuo sigue Clasificado', function () {
    $chain = werChain();
    $first = werOrganizationWithRole('GESTOR');
    WasteTreatmentApproval::factory()->create(['waste_id' => $chain['waste']->id, 'organization_id' => $first->id, 'technical_status' => 'APPROVED']);
    $chain['waste']->forceFill(['status' => Waste::STATUS_CLASSIFIED])->save();

    ['child' => $child] = werForwardAndAssign($this, $chain);

    expect($child->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($chain['waste']->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

test('revisión de código: con el residuo Clasificado por otro Gestor, S declina su solicitud y el residuo sigue Clasificado', function () {
    $chain = werChain();
    WasteTreatmentApproval::factory()->create(['waste_id' => $chain['waste']->id, 'technical_status' => 'APPROVED']);
    $chain['waste']->forceFill(['status' => Waste::STATUS_CLASSIFIED])->save();

    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/decline", ['reason' => 'Ya lo clasificó otro.'])
        ->assertOk();

    expect($chain['waste']->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

test('revisión de código: una solicitud nueva sigue exigiendo el residuo Declarado o En Revisión', function () {
    ['waste' => $waste, 'gestor' => $gestor, 'owner' => $owner] = werGeneratorWithCounterparties(Waste::STATUS_CLASSIFIED);

    $this->actingAs($owner)->postJson("/api/admin/wastes/{$waste->id}/evaluation-requests", ['recipient_organization_id' => $gestor->id])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
});

// Error 2: si G evalúa el residuo también por la vía directa, el Generador ya
// sabe que G lo evalúa y no se le oculta en ESE residuo. La fila reenviada
// sigue enmascarada por su `forwarded_by`.
test('revisión de código: si G también tiene una solicitud directa del residuo, en Actividad el Generador ve a G, y la fila reenviada sigue como S', function () {
    $chain = werChain();
    werLinkGestor($chain['generator'], $chain['gestor']);
    werRequest($chain['waste'], $chain['gestor']);
    ['approval' => $approval] = werForwardAndAssign($this, $chain);

    $events = collect($this->actingAs(werActor(['audit.read'], $chain['generator']->id))
        ->getJson("/api/admin/wastes/{$chain['waste']->id}/activity?per_page=100")->assertOk()->json('data'));
    $assigned = $events->firstWhere('event_type', 'WASTE_EVALUATION_ASSIGNED');

    expect($assigned['actor'])->not->toBeNull()
        ->and($assigned['actor_organization'])->toBeNull();

    $this->actingAs(werActor(['treatment_approvals.read'], $chain['generator']->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")
        ->assertOk()->assertJsonPath('treatment_approval.organization.id', $chain['subgestor']->id);
});

test('revisión de código: si G también evalúa por la vía directa, el correo de corrección nombra a G', function () {
    Notification::fake();
    $chain = werChain();
    werLinkGestor($chain['generator'], $chain['gestor']);
    werRequest($chain['waste'], $chain['gestor']);
    $generatorEditor = werActor(['wastes.update'], $chain['generator']->id);
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])->assertOk();

    $this->actingAs(werActor(['wastes.reject'], $chain['gestor']->id))
        ->postJson("/api/admin/wastes/{$chain['waste']->id}/reject", ['reason' => 'Falta la SDS'])->assertOk();

    Notification::assertSentTo($generatorEditor, WasteRejectedNotification::class, function ($notification) use ($generatorEditor) {
        return str_contains(implode("\n", $notification->toMail($generatorEditor)->introLines), 'Gestor Real Oculto S.A.S.');
    });
});

// Error 3: la delegada después de reenviar cierra la cadena.
test('revisión de código: si S ya reenvió y luego registra la delegada, la raíz queda ASSIGNED y la hija de G se cierra sin correo', function () {
    Notification::fake();
    $chain = werChain();
    $gestorEvaluator = werActor(['treatment_approvals.evaluate'], $chain['gestor']->id);
    $this->actingAs($chain['subgestorUser'])
        ->postJson("/api/admin/evaluation-requests/{$chain['root']->id}/forward", ['gestor_organization_id' => $chain['gestor']->id])->assertOk();
    $child = WasteEvaluationRequest::query()->where('parent_request_id', $chain['root']->id)->sole();
    $delegator = werActor(['treatment_approvals.assign_delegated'], $chain['subgestor']->id);

    $this->actingAs($delegator)->postJson("/api/admin/wastes/{$chain['waste']->id}/delegated-treatment-approvals", [
        'branch_treatment_id' => werExternalGestorFor($chain['subgestor'])->id, 'technical_notes' => 'Evaluado por el externo.',
    ])->assertCreated();

    $approval = WasteTreatmentApproval::query()->where('waste_id', $chain['waste']->id)->sole();
    expect($chain['root']->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_ASSIGNED)
        ->and($chain['root']->fresh()->waste_treatment_approval_id)->toBe($approval->id)
        ->and($child->fresh()->status)->toBe(WasteEvaluationRequest::STATUS_DECLINED)
        ->and($child->fresh()->decline_reason)->toBe('El Subgestor registró una evaluación externa')
        ->and($child->fresh()->declined_by)->toBe($delegator->id);

    Notification::assertNotSentTo($gestorEvaluator, WasteEvaluationDeclinedNotification::class);
});
