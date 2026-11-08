<?php

use App\Http\Controllers\Api\Admin\WasteTreatmentApprovalController;
use App\Models\BusinessRole;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use App\Models\WorkflowLog;
use App\Notifications\WasteIntermediaryTechnicalPendingNotification;
use App\Services\TreatmentApprovalPresenter;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkflowSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Symfony\Component\HttpKernel\Exception\HttpException;

// Spec 008: aprobación técnica del Subgestor y registros comerciales
// independientes, sobre una cadena Generador -> Subgestor -> Gestor.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(RespelStatusSeeder::class);
    $this->seed(WorkflowSeeder::class);
});

function imActor(array $codes, ?int $organizationId): User
{
    $actor = User::factory()->create(['tenant_organization_id' => $organizationId]);
    $role = Role::factory()->create();

    foreach ($codes as $code) {
        $permission = Permission::query()->firstOrCreate(['code' => $code], [
            'name' => $code, 'module' => explode('.', $code)[0], 'action' => explode('.', $code)[1],
            'scope' => 'tenant', 'is_system' => true, 'is_active' => true,
        ]);
        RolePermission::query()->create(['role_id' => $role->id, 'permission_id' => $permission->id, 'is_active' => true]);
    }

    UserRole::query()->create(['user_id' => $actor->id, 'role_id' => $role->id, 'is_active' => true]);

    return $actor;
}

function imPlatformActor(array $codes): User
{
    return imActor($codes, Organization::query()->where('is_platform_tenant', true)->value('id'));
}

function imGestor(): Organization
{
    $organization = Organization::factory()->create();
    OrganizationBusinessRole::query()->create([
        'organization_id' => $organization->id,
        'business_role_id' => BusinessRole::factory()->create(['can_treat_waste' => true])->id,
        'assigned_at' => now(),
        'is_active' => true,
    ]);

    return $organization;
}

/**
 * Cadena con tratamiento asignado: técnica del Gestor pendiente.
 *
 * @return array{generator: Organization, subgestor: Organization, gestor: Organization, waste: Waste, approval: WasteTreatmentApproval}
 */
function imChain(string $wasteStatus = Waste::STATUS_IN_REVIEW, string $gestorTechnical = 'PENDING'): array
{
    $generator = Organization::factory()->create();
    $subgestor = Organization::factory()->create();
    $gestor = imGestor();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => $wasteStatus]);
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'forwarded_by_organization_id' => $subgestor->id,
        'technical_status' => $gestorTechnical,
    ]);

    // Spec 008 (B2): los vínculos activos que sustentan la cadena.
    GeneratorSubgestorRelationship::query()->create(['generator_organization_id' => $generator->id, 'subgestor_organization_id' => $subgestor->id, 'is_active' => true]);
    SubgestorGestorRelationship::query()->create(['subgestor_organization_id' => $subgestor->id, 'gestor_organization_id' => $gestor->id, 'is_active' => true]);

    return compact('generator', 'subgestor', 'gestor', 'waste', 'approval');
}

function imUrl(WasteTreatmentApproval $approval, string $action): string
{
    return "/api/admin/treatment-approvals/{$approval->id}/{$action}";
}

// ---- US2: técnica del Gestor y luego la del Subgestor ----

test('spec 008 FR-002: en una cadena, la técnica del Gestor deja el residuo Clasificado', function () {
    ['gestor' => $gestor, 'waste' => $waste, 'approval' => $approval] = imChain();

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->postJson(imUrl($approval, 'approve-technical'))->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED)
        ->and($approval->fresh()->intermediary_technical_status)->toBe('PENDING');
});

test('spec 008 FR-003: el Subgestor no puede aprobar lo técnico antes que el Gestor (422)', function () {
    ['subgestor' => $subgestor, 'waste' => $waste, 'approval' => $approval] = imChain();

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/approve-technical'))
        ->assertUnprocessable()->assertJsonValidationErrors('technical_status');

    expect($approval->fresh()->intermediary_technical_status)->toBe('PENDING')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('spec 008 FR-002: tras la técnica del Gestor, la del Subgestor deja el residuo Aprobado', function () {
    ['subgestor' => $subgestor, 'waste' => $waste, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    $actor = imActor(['treatment_approvals.evaluate'], $subgestor->id);

    $this->actingAs($actor)
        ->postJson(imUrl($approval, 'intermediary/approve-technical'))
        ->assertOk()
        ->assertJsonPath('treatment_approval.intermediary_technical_status', 'APPROVED');

    $fresh = $approval->fresh();
    expect($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and($fresh->intermediary_technical_approved_by)->toBe($actor->id)
        ->and($fresh->intermediary_technical_approved_at)->not->toBeNull();

    $log = WorkflowLog::query()->where('process_id', $approval->id)->where('new_status', 'TECH_APPROVED')->latest('id')->first();
    expect($log->tenant_organization_id)->toBe($subgestor->id);
});

test('spec 008 FR-011 / US2-6: un usuario del Gestor no puede dar la aprobación técnica del Subgestor (403)', function () {
    ['gestor' => $gestor, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->postJson(imUrl($approval, 'intermediary/approve-technical'))->assertForbidden();
});

test('spec 008 FR-011 / US2-6: un usuario del Subgestor no puede dar la aprobación técnica del Gestor (403)', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain();

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'approve-technical'))->assertForbidden();
});

test('spec 008 FR-011: la aprobación técnica del Subgestor exige el permiso de evaluar', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.approve'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/approve-technical'))->assertForbidden();
});

test('spec 008: las acciones del intermediario sobre una evaluación sin intermediario responden 422', function () {
    $gestor = imGestor();
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id, 'technical_status' => 'APPROVED']);

    $this->actingAs(imPlatformActor(['treatment_approvals.evaluate', 'treatment_approvals.approve']))
        ->postJson(imUrl($approval, 'intermediary/approve-technical'))
        ->assertUnprocessable()->assertJsonValidationErrors('intermediary');
});

test('spec 008: las acciones del intermediario responden 422 con el residuo en Borrador o Suspendido', function (string $status) {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain($status, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/approve-technical'))
        ->assertUnprocessable()->assertJsonValidationErrors('waste');
})->with([Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED]);

test('spec 008 FR-004: el rechazo técnico del Subgestor exige motivo', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/reject-technical'))
        ->assertUnprocessable()->assertJsonValidationErrors('notes');
});

test('spec 008 FR-004: el rechazo técnico del Subgestor devuelve el residuo a Declarado si no le queda trabajo activo', function () {
    ['subgestor' => $subgestor, 'waste' => $waste, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/reject-technical'), ['notes' => 'No es viable para nuestro cliente.'])
        ->assertOk()
        ->assertJsonPath('treatment_approval.intermediary_technical_status', 'REJECTED');

    expect($approval->fresh()->intermediary_technical_notes)->toBe('No es viable para nuestro cliente.')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_DECLARED);
});

test('spec 008 FR-004: el rechazo técnico del Subgestor no cambia el residuo si le queda otro trabajo activo', function () {
    ['subgestor' => $subgestor, 'waste' => $waste, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    WasteTreatmentApproval::factory()->create(['waste_id' => $waste->id, 'organization_id' => imGestor()->id]);

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/reject-technical'), ['notes' => 'No aplica.'])
        ->assertOk();

    expect($waste->fresh()->status)->toBe(Waste::STATUS_CLASSIFIED);
});

// ---- T017: aviso al Subgestor ----

test('spec 008 R8: cuando el Gestor aprueba en una cadena se avisa al Subgestor (evaluar), sin enlaces Markdown', function () {
    Notification::fake();
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'waste' => $waste, 'approval' => $approval] = imChain();
    $waste->forceFill(['name' => '[clic](http://evil.test)'])->save();
    $subgestorEvaluator = imActor(['treatment_approvals.evaluate'], $subgestor->id);

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->postJson(imUrl($approval, 'approve-technical'))->assertOk();

    Notification::assertSentTo($subgestorEvaluator, WasteIntermediaryTechnicalPendingNotification::class, function ($notification) use ($subgestorEvaluator) {
        // Plantilla EcoLink 360 (2026-11-08): se verifica el correo renderizado
        // -- la tabla de datos lleva el nombre escapado como HTML, no Markdown.
        $html = (string) $notification->toMail($subgestorEvaluator)->render();

        return str_contains($html, '[clic](http://evil.test)') && preg_match('/<a\s[^>]*evil\.test/', $html) === 0;
    });
});

test('spec 008 R8: en una evaluación directa no se envía el aviso al Subgestor', function () {
    Notification::fake();
    $gestor = imGestor();
    $approval = WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => Waste::factory()->create(['status' => Waste::STATUS_IN_REVIEW])->id,
    ]);

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->postJson(imUrl($approval, 'approve-technical'))->assertOk();

    Notification::assertNothingSent();
});

// ---- US4: comercial del Subgestor, independiente del Gestor y del residuo ----

test('spec 008 FR-008/FR-009: el Subgestor cotiza, negocia y aprueba su comercial sin tocar la del Gestor ni el residuo', function () {
    ['subgestor' => $subgestor, 'waste' => $waste, 'approval' => $approval] = imChain();
    $actor = imActor(['treatment_approvals.approve'], $subgestor->id);

    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/quote'))
        ->assertOk()->assertJsonPath('treatment_approval.intermediary_commercial_status', 'QUOTED');
    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/negotiate'))
        ->assertOk()->assertJsonPath('treatment_approval.intermediary_commercial_status', 'NEGOTIATING');
    // FR-009: sin precio.
    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/approve-commercial'))
        ->assertOk()->assertJsonPath('treatment_approval.intermediary_commercial_status', 'APPROVED');

    $fresh = $approval->fresh();
    expect($fresh->commercial_status)->toBe('DRAFT')
        ->and($fresh->intermediary_commercial_approved_by)->toBe($actor->id)
        ->and($fresh->intermediary_commercial_approved_at)->not->toBeNull()
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);

    $log = WorkflowLog::query()->where('process_id', $approval->id)->where('new_status', 'COM_APPROVED')->latest('id')->first();
    expect($log->tenant_organization_id)->toBe($subgestor->id);
});

test('spec 008 FR-010 / US4-4: rechazar o cancelar la comercial del Subgestor no cambia un residuo Aprobado', function () {
    ['subgestor' => $subgestor, 'waste' => $waste, 'approval' => $approval] = imChain(Waste::STATUS_APPROVED, 'APPROVED');
    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    $actor = imActor(['treatment_approvals.approve'], $subgestor->id);

    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/reject-commercial'))
        ->assertUnprocessable()->assertJsonValidationErrors('notes');
    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/reject-commercial'), ['notes' => 'Precio fuera de rango.'])
        ->assertOk()->assertJsonPath('treatment_approval.intermediary_commercial_status', 'REJECTED');
    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/cancel'))
        ->assertOk()->assertJsonPath('treatment_approval.intermediary_commercial_status', 'CANCELLED');

    expect($approval->fresh()->intermediary_commercial_notes)->toBe('Precio fuera de rango.')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_APPROVED)
        ->and($waste->fresh()->hasViableTreatment())->toBeTrue();
});

test('spec 008 FR-009 / US4-3: el Gestor no puede ejecutar la comercial del Subgestor, ni el Subgestor la del Gestor', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'approval' => $approval] = imChain();

    $this->actingAs(imActor(['treatment_approvals.approve'], $gestor->id))
        ->postJson(imUrl($approval, 'intermediary/approve-commercial'))->assertForbidden();
    $this->actingAs(imActor(['treatment_approvals.approve'], $subgestor->id))
        ->postJson(imUrl($approval, 'approve-commercial'))->assertForbidden();
    // Permiso de evaluar no alcanza para lo comercial.
    $this->actingAs(imActor(['treatment_approvals.evaluate'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/quote'))->assertForbidden();

    expect($approval->fresh()->commercial_status)->toBe('DRAFT')
        ->and($approval->fresh()->intermediary_commercial_status)->toBe('DRAFT');
});

test('spec 008: la comercial del Subgestor en estado final no admite más transiciones', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain();
    $approval->forceFill(['intermediary_commercial_status' => 'CANCELLED'])->save();
    $actor = imActor(['treatment_approvals.approve'], $subgestor->id);

    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/negotiate'))
        ->assertUnprocessable()->assertJsonValidationErrors('intermediary_commercial_status');
    $this->actingAs($actor)->postJson(imUrl($approval, 'intermediary/cancel'))
        ->assertUnprocessable()->assertJsonValidationErrors('intermediary_commercial_status');
});

test('spec 008 FR-009: en una delegada, la comercial del Subgestor la registra quien delegó', function () {
    $delegator = Organization::factory()->create();
    $approval = imDelegatedApproval($delegator);

    $this->actingAs(imActor(['treatment_approvals.approve'], $delegator->id))
        ->postJson(imUrl($approval, 'intermediary/approve-commercial'))
        ->assertOk()->assertJsonPath('treatment_approval.intermediary_commercial_status', 'APPROVED');
});

// ---- T024: update() por grupo de campos (research R4) ----

test('spec 008 R4: el Gestor edita sus términos técnicos (evaluar) y comerciales (aprobar), no los del Subgestor', function () {
    ['gestor' => $gestor, 'approval' => $approval] = imChain();
    $url = "/api/admin/treatment-approvals/{$approval->id}";

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->putJson($url, ['restrictions' => 'Solo diurno'])->assertOk();
    $this->actingAs(imActor(['treatment_approvals.approve'], $gestor->id))
        ->putJson($url, ['unit_price' => 100])->assertOk();
    $this->actingAs(imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id))
        ->putJson($url, ['intermediary_unit_price' => 999])->assertForbidden();

    expect($approval->fresh()->intermediary_unit_price)->toBeNull()
        ->and((float) $approval->fresh()->unit_price)->toBe(100.0);
});

test('spec 008 R4: el Subgestor edita solo sus términos comerciales', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain();
    $url = "/api/admin/treatment-approvals/{$approval->id}";
    $actor = imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $subgestor->id);

    $this->actingAs($actor)->putJson($url, [
        'intermediary_unit_price' => 1200.5,
        'intermediary_currency' => 'COP',
        'intermediary_billing_unit' => 'TON',
        'intermediary_commercial_notes' => 'Incluye transporte.',
    ])->assertOk();

    $this->actingAs($actor)->putJson($url, ['unit_price' => 1])->assertForbidden();
    $this->actingAs($actor)->putJson($url, ['technical_notes' => 'x'])->assertForbidden();

    $fresh = $approval->fresh();
    expect((float) $fresh->intermediary_unit_price)->toBe(1200.5)
        ->and($fresh->intermediary_billing_unit)->toBe('TON')
        ->and($fresh->unit_price)->toBeNull()
        ->and($fresh->technical_notes)->toBeNull();
});

test('spec 008 R4: un grupo con su eje en estado final responde 422', function () {
    ['gestor' => $gestor, 'subgestor' => $subgestor, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    $approval->forceFill(['commercial_status' => 'APPROVED', 'intermediary_commercial_status' => 'CANCELLED'])->save();
    $url = "/api/admin/treatment-approvals/{$approval->id}";

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->putJson($url, ['restrictions' => 'x'])->assertUnprocessable()->assertJsonValidationErrors('technical_status');
    $this->actingAs(imActor(['treatment_approvals.approve'], $gestor->id))
        ->putJson($url, ['unit_price' => 5])->assertUnprocessable()->assertJsonValidationErrors('commercial_status');
    $this->actingAs(imActor(['treatment_approvals.approve'], $subgestor->id))
        ->putJson($url, ['intermediary_unit_price' => 5])->assertUnprocessable()->assertJsonValidationErrors('intermediary_commercial_status');
});

test('spec 008 R4: un pedido mixto exige todas las autorizaciones que correspondan', function () {
    ['gestor' => $gestor, 'approval' => $approval] = imChain();
    $url = "/api/admin/treatment-approvals/{$approval->id}";

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->putJson($url, ['restrictions' => 'x', 'unit_price' => 7])->assertForbidden();

    expect($approval->fresh()->restrictions)->toBeNull();

    $this->actingAs(imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id))
        ->putJson($url, ['restrictions' => 'x', 'unit_price' => 7])->assertOk();
});

// ---- T018/T025/T027: lo que recibe cada organización (US5, R6, R7) ----

/**
 * Cadena con la técnica del Gestor aprobada, la del Subgestor pendiente y las
 * dos comerciales con términos distintos.
 */
function imChainWithTerms(): array
{
    $chain = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    $chain['approval']->forceFill([
        'commercial_status' => 'APPROVED',
        'unit_price' => 111.11,
        'commercial_notes' => 'Nota interna del Gestor',
        'intermediary_commercial_status' => 'NEGOTIATING',
        'intermediary_unit_price' => 555.55,
        'intermediary_currency' => 'COP',
        'intermediary_billing_unit' => 'TON',
        'intermediary_commercial_notes' => 'Precio al Generador',
    ])->save();

    return $chain;
}

function imAssertGeneratorProjection(array $approval): void
{
    expect($approval['technical_status'])->toBe('PENDING')
        ->and($approval['technical_stage'])->toBe('INTERMEDIARY')
        ->and($approval['commercial_status'])->toBe('NEGOTIATING')
        ->and((float) $approval['unit_price'])->toBe(555.55)
        ->and($approval['billing_unit'])->toBe('TON')
        ->and($approval['commercial_notes'])->toBe('Precio al Generador')
        ->and($approval['can_evaluate_technical'])->toBeFalse()
        ->and($approval['can_evaluate_intermediary_technical'])->toBeFalse()
        ->and($approval['can_evaluate_commercial'])->toBeFalse()
        ->and($approval['can_evaluate_intermediary_commercial'])->toBeFalse();

    foreach (array_keys($approval) as $key) {
        expect(str_starts_with($key, 'intermediary_'))->toBeFalse("El Generador no debe recibir {$key}");
    }

    expect(json_encode($approval))->not->toContain('111.11')->not->toContain('Nota interna del Gestor');
}

test('spec 008 R6 / SC-004: el Generador ve un solo estado técnico y la comercial del Subgestor en el detalle', function () {
    ['generator' => $generator, 'approval' => $approval] = imChainWithTerms();

    $response = $this->actingAs(imActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk();

    imAssertGeneratorProjection($response->json('treatment_approval'));
});

test('spec 008 R6: el Generador recibe la misma proyección en la pestaña Tratamientos del residuo', function () {
    ['generator' => $generator, 'waste' => $waste] = imChainWithTerms();

    $response = $this->actingAs(imActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/wastes/{$waste->id}/treatment-approvals")->assertOk();

    imAssertGeneratorProjection($response->json('data.0'));
});

test('spec 008 R6: el estado técnico combinado del Generador es APPROVED con las dos y REJECTED si el Subgestor rechaza', function () {
    ['generator' => $generator, 'approval' => $approval] = imChainWithTerms();
    $actor = imActor(['treatment_approvals.read'], $generator->id);

    $approval->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")
        ->assertJsonPath('treatment_approval.technical_status', 'APPROVED')
        ->assertJsonPath('treatment_approval.technical_stage', null);

    $approval->forceFill(['intermediary_technical_status' => 'REJECTED', 'intermediary_technical_notes' => 'No aplica'])->save();
    $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")
        ->assertJsonPath('treatment_approval.technical_status', 'REJECTED')
        ->assertJsonPath('treatment_approval.technical_notes', 'No aplica');
});

test('spec 008 T018/T025: el Subgestor recibe sus campos intermediary_* y sus capacidades', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChainWithTerms();
    $actor = imActor(['treatment_approvals.read', 'treatment_approvals.evaluate', 'treatment_approvals.approve'], $subgestor->id);

    $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()
        ->assertJsonPath('treatment_approval.intermediary_technical_status', 'PENDING')
        ->assertJsonPath('treatment_approval.intermediary_commercial_status', 'NEGOTIATING')
        ->assertJsonPath('treatment_approval.intermediary_unit_price', '555.55')
        ->assertJsonPath('treatment_approval.intermediary_currency', 'COP')
        ->assertJsonPath('treatment_approval.intermediary_billing_unit', 'TON')
        ->assertJsonPath('treatment_approval.intermediary_commercial_notes', 'Precio al Generador')
        ->assertJsonPath('treatment_approval.intermediary_technical_notes', null)
        ->assertJsonPath('treatment_approval.technical_status', 'APPROVED')
        ->assertJsonPath('treatment_approval.commercial_status', 'APPROVED')
        ->assertJsonPath('treatment_approval.can_evaluate_technical', false)
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_technical', true)
        ->assertJsonPath('treatment_approval.can_evaluate_commercial', false)
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_commercial', true)
        ->assertJsonPath('treatment_approval.pending_technical', ['INTERMEDIARY']);
});

test('spec 008 T018/T025: el Gestor ve su técnica y su comercial, no los términos del Subgestor', function () {
    ['gestor' => $gestor, 'approval' => $approval] = imChain();
    $approval->forceFill(['intermediary_unit_price' => 555.55, 'intermediary_commercial_notes' => 'Precio al Generador'])->save();
    $actor = imActor(['treatment_approvals.read', 'treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id);

    $payload = $this->actingAs($actor)->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()
        ->assertJsonPath('treatment_approval.can_evaluate_technical', true)
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_technical', false)
        ->assertJsonPath('treatment_approval.can_evaluate_commercial', true)
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_commercial', false)
        ->assertJsonPath('treatment_approval.pending_technical', ['GESTOR', 'INTERMEDIARY'])
        ->json('treatment_approval');

    foreach (array_keys($payload) as $key) {
        expect(str_starts_with($key, 'intermediary_'))->toBeFalse("El Gestor no debe recibir {$key}");
    }
});

test('spec 008 T018: can_evaluate_technical refleja el estado (técnica ya resuelta) y el permiso', function () {
    ['gestor' => $gestor, 'approval' => $approval] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.read', 'treatment_approvals.evaluate'], $gestor->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")
        ->assertJsonPath('treatment_approval.can_evaluate_technical', false)
        ->assertJsonPath('treatment_approval.pending_technical', ['INTERMEDIARY']);

    ['gestor' => $otherGestor, 'approval' => $pending] = imChain();
    $this->actingAs(imActor(['treatment_approvals.read'], $otherGestor->id))
        ->getJson("/api/admin/treatment-approvals/{$pending->id}")
        ->assertJsonPath('treatment_approval.can_evaluate_technical', false);
});

test('spec 008 T029 (hallazgo F1): el índice de evaluaciones le devuelve al Subgestor las que reenvió y las que delegó, con sus campos', function () {
    ['subgestor' => $subgestor, 'approval' => $forwarded] = imChainWithTerms();
    $delegated = WasteTreatmentApproval::factory()->create([
        'organization_id' => imGestor()->id,
        'delegated_by_organization_id' => $subgestor->id,
        'technical_status' => 'APPROVED',
    ]);
    $foreign = WasteTreatmentApproval::factory()->create(['organization_id' => imGestor()->id]);

    $data = collect($this->actingAs(imActor(['treatment_approvals.read', 'treatment_approvals.evaluate'], $subgestor->id))
        ->getJson('/api/admin/treatment-approvals')->assertOk()->json('data'));

    expect($data->pluck('id')->all())->toContain($forwarded->id)->toContain($delegated->id)->not->toContain($foreign->id)
        ->and($data->firstWhere('id', $forwarded->id)['intermediary_technical_status'])->toBe('PENDING')
        ->and($data->firstWhere('id', $forwarded->id)['can_evaluate_intermediary_technical'])->toBeTrue();
});

test('spec 008: el Subgestor que delegó puede ver el detalle de su evaluación delegada', function () {
    $delegator = Organization::factory()->create();
    $approval = imDelegatedApproval($delegator);

    $this->actingAs(imActor(['treatment_approvals.read', 'treatment_approvals.approve'], $delegator->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_commercial', true);
});

// ---- T018: etapa del Subgestor en "quién lo está evaluando" (spec 006 FR-018) ----

test('spec 008 T018: con la técnica del Gestor aprobada, el Subgestor figura pendiente de su aprobación técnica', function () {
    ['generator' => $generator, 'subgestor' => $subgestor, 'waste' => $waste] = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $entries = collect($this->actingAs(imActor(['wastes.read'], $generator->id))
        ->getJson("/api/admin/wastes/{$waste->id}")->assertOk()->json('waste.evaluating_organizations'));

    expect($entries)->toHaveCount(1)
        ->and($entries->first()['organization']['id'])->toBe($subgestor->id)
        ->and($entries->first()['stage'])->toBe('INTERMEDIARY_TECHNICAL');
});

// ---- T028: evaluation_summary en el residuo ----

test('spec 008 T028: el detalle del residuo trae evaluation_summary por perspectiva (Generador en cadena)', function () {
    ['generator' => $generator, 'waste' => $waste] = imChainWithTerms();

    $this->actingAs(imActor(['wastes.read'], $generator->id))
        ->getJson("/api/admin/wastes/{$waste->id}")->assertOk()
        ->assertJsonPath('waste.evaluation_summary', [
            'technical_status' => 'PENDING',
            'technical_stage' => 'INTERMEDIARY',
            'commercial_status' => 'NEGOTIATING',
        ]);
});

test('spec 008 T028: evaluación directa y residuo sin evaluaciones', function () {
    $generator = Organization::factory()->create();
    $gestor = imGestor();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_APPROVED]);
    WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id, 'waste_id' => $waste->id,
        'technical_status' => 'APPROVED', 'commercial_status' => 'QUOTED',
    ]);
    $bare = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_DECLARED]);
    $actor = imActor(['wastes.read'], $generator->id);

    $this->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}")
        ->assertJsonPath('waste.evaluation_summary', ['technical_status' => 'APPROVED', 'technical_stage' => null, 'commercial_status' => 'QUOTED']);
    $this->actingAs($actor)->getJson("/api/admin/wastes/{$bare->id}")
        ->assertJsonPath('waste.evaluation_summary', null);
});

test('spec 008 T028: el detalle del residuo toma la evaluación vigente más avanzada', function () {
    $generator = Organization::factory()->create();
    $waste = Waste::factory()->create(['organization_id' => $generator->id, 'status' => Waste::STATUS_APPROVED]);
    WasteTreatmentApproval::factory()->create(['organization_id' => imGestor()->id, 'waste_id' => $waste->id, 'technical_status' => 'REJECTED']);
    WasteTreatmentApproval::factory()->create(['organization_id' => imGestor()->id, 'waste_id' => $waste->id, 'technical_status' => 'APPROVED', 'commercial_status' => 'APPROVED']);
    WasteTreatmentApproval::factory()->create(['organization_id' => imGestor()->id, 'waste_id' => $waste->id]);

    $this->actingAs(imActor(['wastes.read'], $generator->id))->getJson("/api/admin/wastes/{$waste->id}")
        ->assertJsonPath('waste.evaluation_summary.technical_status', 'APPROVED')
        ->assertJsonPath('waste.evaluation_summary.commercial_status', 'APPROVED');
});

test('spec 008 T028: el listado de residuos trae evaluation_summary sin N+1', function () {
    $generator = Organization::factory()->create();
    foreach (range(1, 3) as $ignored) {
        ['waste' => $waste] = imChainWithTerms();
        $waste->forceFill(['organization_id' => $generator->id, 'code' => "RES-T{$waste->id}"])->save();
    }
    $actor = imActor(['wastes.read'], $generator->id);

    DB::enableQueryLog();
    $data = $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk()->json('data');
    $queries = count(DB::getQueryLog());

    expect($data)->toHaveCount(3)
        ->and($data[0]['evaluation_summary'])->toBe(['technical_status' => 'PENDING', 'technical_stage' => 'INTERMEDIARY', 'commercial_status' => 'NEGOTIATING']);

    // Con el doble de residuos, el número de consultas no crece.
    foreach (range(1, 3) as $ignored) {
        ['waste' => $waste] = imChainWithTerms();
        $waste->forceFill(['organization_id' => $generator->id, 'code' => "RES-T{$waste->id}"])->save();
    }
    DB::flushQueryLog();
    $this->actingAs($actor)->getJson('/api/admin/wastes')->assertOk();
    expect(count(DB::getQueryLog()))->toBeLessThanOrEqual($queries);
});

test('spec 008 T028: un Gestor recibe el resumen de SU evaluación, no la de otro Gestor', function () {
    ['gestor' => $gestor, 'waste' => $waste] = imChain();
    WasteTreatmentApproval::factory()->create(['organization_id' => imGestor()->id, 'waste_id' => $waste->id, 'technical_status' => 'APPROVED', 'commercial_status' => 'APPROVED']);

    $summary = app(TreatmentApprovalPresenter::class)
        ->wasteEvaluationSummary($waste->fresh()->load('treatmentApprovals'), imActor(['wastes.read'], $gestor->id));

    expect($summary)->toBe(['technical_status' => 'PENDING', 'technical_stage' => null, 'commercial_status' => 'DRAFT']);
});

// ---- Revisión de seguridad automática (Medio): update() cierra por defecto ----

test('spec 008 R4 (seguridad): todo campo de validationRules() de update() pertenece a un grupo de términos', function () {
    $controller = new ReflectionClass(WasteTreatmentApprovalController::class);
    $rules = $controller->getMethod('validationRules')->invoke($controller->newInstanceWithoutConstructor());
    $grouped = [
        ...$controller->getConstant('TECHNICAL_TERMS'),
        ...$controller->getConstant('COMMERCIAL_TERMS'),
        ...$controller->getConstant('INTERMEDIARY_COMMERCIAL_TERMS'),
    ];

    expect(array_diff(array_keys($rules), $grouped))->toBe([]);
});

test('spec 008 R4 (seguridad): update() rechaza con 403 un campo validado que no pertenece a ningún grupo autorizado', function () {
    $controller = new ReflectionClass(WasteTreatmentApprovalController::class);
    $guard = $controller->getMethod('assertEveryFieldAuthorized');

    expect(fn () => $guard->invoke($controller->newInstanceWithoutConstructor(), ['unit_price' => 1, 'campo_sin_grupo' => 'x'], ['evaluateCommercial']))
        ->toThrow(HttpException::class);
    expect(fn () => $guard->invoke($controller->newInstanceWithoutConstructor(), ['unit_price' => 1], ['evaluateTechnical']))
        ->toThrow(HttpException::class);

    $guard->invoke($controller->newInstanceWithoutConstructor(), ['unit_price' => 1, 'restrictions' => 'x'], ['evaluateCommercial', 'evaluateTechnical']);
});

// ---- Revisión de seguridad T031 ----

function imAssertNoIntermediaryKeys(?array $payload, string $context): void
{
    expect($payload)->not->toBeNull();

    foreach (array_keys($payload) as $key) {
        expect(str_starts_with($key, 'intermediary_'))->toBeFalse("{$context}: el Gestor no debe recibir {$key}");
    }
}

test('T031 A1: el Gestor no recibe los términos del Subgestor en la respuesta de PUT {}', function () {
    ['gestor' => $gestor, 'approval' => $approval] = imChain();
    $approval->forceFill(['intermediary_unit_price' => 555.55])->save();

    $payload = $this->actingAs(imActor(['treatment_approvals.approve'], $gestor->id))
        ->putJson("/api/admin/treatment-approvals/{$approval->id}", [])->assertOk()->json('treatment_approval');

    imAssertNoIntermediaryKeys($payload, 'PUT {}');
});

test('T031 A1: el Gestor no recibe los términos del Subgestor en la respuesta de sus acciones', function (string $action, array $body) {
    ['gestor' => $gestor, 'approval' => $approval] = imChain();
    $approval->forceFill(['intermediary_unit_price' => 555.55, 'intermediary_commercial_notes' => 'Precio al Generador'])->save();

    $payload = $this->actingAs(imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id))
        ->postJson(imUrl($approval, $action), $body)->assertOk()->json('treatment_approval');

    imAssertNoIntermediaryKeys($payload, $action);
})->with([
    ['approve-technical', []],
    ['reject-technical', ['technical_notes' => 'No aplica.']],
    ['quote', []],
    ['negotiate', []],
    ['approve-commercial', []],
    ['reject-commercial', ['commercial_notes' => 'No.']],
    ['cancel', []],
]);

test('T031 A1: el Subgestor sí recibe sus campos en la respuesta de sus acciones', function () {
    ['subgestor' => $subgestor, 'approval' => $approval] = imChain();

    $this->actingAs(imActor(['treatment_approvals.approve'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/quote'))
        ->assertOk()
        ->assertJsonPath('treatment_approval.intermediary_commercial_status', 'QUOTED')
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_commercial', true);
});

test('T031 A1: serializar una evaluación sin presentador oculta los campos intermediary_* por defecto', function () {
    ['approval' => $approval] = imChain();

    imAssertNoIntermediaryKeys($approval->fresh()->toArray(), 'toArray()');
});

test('T031 M2: las acciones del Gestor responden 422 con el residuo en Borrador o Suspendido', function (string $status, string $action, array $body) {
    ['gestor' => $gestor, 'approval' => $approval] = imChain($status);

    $this->actingAs(imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id))
        ->postJson(imUrl($approval, $action), $body)
        ->assertUnprocessable()->assertJsonValidationErrors('waste');

    expect($approval->fresh()->technical_status)->toBe('PENDING')
        ->and($approval->fresh()->commercial_status)->toBe('DRAFT');
})->with([Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED])->with([
    ['approve-technical', []],
    ['reject-technical', ['technical_notes' => 'x']],
    ['quote', []],
    ['approve-commercial', []],
    ['cancel', []],
]);

test('T031 M2: los can_* del Gestor son falsos con el residuo en Borrador o Suspendido', function (string $status) {
    ['gestor' => $gestor, 'approval' => $approval] = imChain($status);

    $this->actingAs(imActor(['treatment_approvals.read', 'treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()
        ->assertJsonPath('treatment_approval.can_evaluate_technical', false)
        ->assertJsonPath('treatment_approval.can_evaluate_commercial', false);
})->with([Waste::STATUS_DRAFT, Waste::STATUS_SUSPENDED]);

test('T031 M3: la técnica del Gestor se revalida con la fila bloqueada (cambio concurrente -> 422)', function () {
    ['gestor' => $gestor, 'waste' => $waste, 'approval' => $approval] = imChain();
    $rejectedId = WasteTreatmentApproval::respelStatusIdForCode('TECH_REJECTED');

    // Simula otra petición que resolvió la técnica entre la carga del binding
    // y la transición.
    Event::listen(TransactionBeginning::class, function () use ($approval, $rejectedId) {
        DB::table('waste_treatment_approvals')->where('id', $approval->id)->update(['technical_status_id' => $rejectedId]);
    });

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $gestor->id))
        ->postJson(imUrl($approval, 'approve-technical'))
        ->assertUnprocessable()->assertJsonValidationErrors('technical_status');

    expect($approval->fresh()->technical_status)->toBe('REJECTED')
        ->and($waste->fresh()->status)->toBe(Waste::STATUS_IN_REVIEW);
});

test('T031 M3: las transiciones comerciales se revalidan con la fila bloqueada (cambio concurrente -> 422)', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'approval' => $approval] = imChain();
    $cancelledId = WasteTreatmentApproval::respelStatusIdForCode('COM_CANCELLED');

    Event::listen(TransactionBeginning::class, function () use ($approval, $cancelledId) {
        DB::table('waste_treatment_approvals')->where('id', $approval->id)->update([
            'commercial_status_id' => $cancelledId,
            'intermediary_commercial_status_id' => $cancelledId,
        ]);
    });

    $this->actingAs(imActor(['treatment_approvals.approve'], $gestor->id))
        ->postJson(imUrl($approval, 'approve-commercial'))
        ->assertUnprocessable()->assertJsonValidationErrors('commercial_status');
    $this->actingAs(imActor(['treatment_approvals.approve'], $subgestor->id))
        ->postJson(imUrl($approval, 'intermediary/approve-commercial'))
        ->assertUnprocessable()->assertJsonValidationErrors('intermediary_commercial_status');
});

// ---- T031 A2: pestaña Actividad por perspectiva ----

/**
 * Cadena con actividad real: técnica y cotización del Gestor, cotización del
 * Subgestor, y una evaluación DIRECTA de otro Gestor sobre el mismo residuo.
 */
function imChainWithActivity($test): array
{
    $chain = imChain();
    ['generator' => $generator, 'subgestor' => $subgestor, 'gestor' => $gestor, 'waste' => $waste, 'approval' => $approval] = $chain;

    \App\Models\GeneratorGestorRelationship::query()->create(['generator_organization_id' => $generator->id, 'gestor_organization_id' => $gestor->id, 'is_active' => true]);

    $gestorUser = imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $gestor->id);
    $test->actingAs($gestorUser)->postJson(imUrl($approval, 'quote'))->assertOk();
    $test->actingAs($gestorUser)->postJson(imUrl($approval, 'approve-technical'))->assertOk();
    $test->actingAs(imActor(['treatment_approvals.approve'], $subgestor->id))->postJson(imUrl($approval, 'intermediary/quote'))->assertOk();

    $directGestor = imGestor();
    $direct = WasteTreatmentApproval::factory()->create(['organization_id' => $directGestor->id, 'waste_id' => $waste->id]);
    $test->actingAs(imActor(['treatment_approvals.approve'], $directGestor->id))->postJson(imUrl($direct, 'quote'))->assertOk();

    return [...$chain, 'direct' => $direct];
}

function imActivityTypes($test, User $actor, Waste $waste): array
{
    return collect($test->actingAs($actor)->getJson("/api/admin/wastes/{$waste->id}/activity?per_page=100")->assertOk()->json('data'))
        ->pluck('event_type')->all();
}

test('T031 A2: el Generador no ve los eventos del eje del Gestor de una cadena, sí los del Subgestor y los de una evaluación directa', function () {
    ['generator' => $generator, 'waste' => $waste] = imChainWithActivity($this);

    $types = imActivityTypes($this, imActor(['audit.read'], $generator->id), $waste);

    expect($types)->not->toContain('WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED')
        ->toContain('WASTE_TREATMENT_APPROVAL_SUB_QUOTED')
        // La cotización de la evaluación directa sí se ve (una sola vez: la de la cadena no).
        ->and(array_count_values($types)['WASTE_TREATMENT_APPROVAL_QUOTED'] ?? 0)->toBe(1);
});

test('T031 A2: Subgestor, Gestor y EcoLink siguen viendo los eventos de la cadena', function () {
    ['subgestor' => $subgestor, 'gestor' => $gestor, 'waste' => $waste] = imChainWithActivity($this);

    foreach ([
        'Subgestor' => imActor(['audit.read'], $subgestor->id),
        'Gestor' => imActor(['audit.read'], $gestor->id),
        'EcoLink' => imPlatformActor(['audit.read']),
    ] as $who => $actor) {
        $types = imActivityTypes($this, $actor, $waste);

        expect($types)->toContain('WASTE_TREATMENT_APPROVAL_TECHNICAL_APPROVED')
            ->toContain('WASTE_TREATMENT_APPROVAL_SUB_QUOTED')
            ->and(array_count_values($types)['WASTE_TREATMENT_APPROVAL_QUOTED'] ?? 0)->toBe(2, "{$who} debería ver las dos cotizaciones del Gestor");
    }
});

// ---- Decisión del usuario 2026-11-06 (B2): sin vínculo activo, la cadena se congela ----

function imRevoke(string $link, array $chain): void
{
    match ($link) {
        'generator-subgestor' => GeneratorSubgestorRelationship::query()
            ->where('generator_organization_id', $chain['generator']->id)
            ->where('subgestor_organization_id', $chain['subgestor']->id)
            ->update(['is_active' => false]),
        'subgestor-gestor' => SubgestorGestorRelationship::query()
            ->where('subgestor_organization_id', $chain['subgestor']->id)
            ->where('gestor_organization_id', $chain['gestor']->id)
            ->update(['is_active' => false]),
    };
}

test('B2: sin vínculo Subgestor-Gestor activo, el Gestor no puede actuar sobre la cadena (422)', function (string $action, array $body) {
    $chain = imChain();
    imRevoke('subgestor-gestor', $chain);

    $this->actingAs(imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $chain['gestor']->id))
        ->postJson(imUrl($chain['approval'], $action), $body)
        ->assertUnprocessable()->assertJsonValidationErrors('relationship');
})->with([
    ['approve-technical', []],
    ['reject-technical', ['technical_notes' => 'x']],
    ['quote', []],
    ['cancel', []],
]);

test('B2: sin vínculo Generador-Subgestor activo, el Subgestor no puede actuar pero el Gestor sí', function () {
    $chain = imChain(Waste::STATUS_IN_REVIEW);
    imRevoke('generator-subgestor', $chain);

    $this->actingAs(imActor(['treatment_approvals.approve'], $chain['subgestor']->id))
        ->postJson(imUrl($chain['approval'], 'intermediary/quote'))
        ->assertUnprocessable()->assertJsonValidationErrors('relationship');

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $chain['gestor']->id))
        ->postJson(imUrl($chain['approval'], 'approve-technical'))->assertOk();
});

test('B2: sin vínculo Subgestor-Gestor activo, el Subgestor tampoco puede actuar ni editar sus términos', function () {
    $chain = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    imRevoke('subgestor-gestor', $chain);
    $actor = imActor(['treatment_approvals.evaluate', 'treatment_approvals.approve'], $chain['subgestor']->id);

    $this->actingAs($actor)->postJson(imUrl($chain['approval'], 'intermediary/approve-technical'))
        ->assertUnprocessable()->assertJsonValidationErrors('relationship');
    $this->actingAs($actor)->putJson("/api/admin/treatment-approvals/{$chain['approval']->id}", ['intermediary_unit_price' => 5])
        ->assertUnprocessable()->assertJsonValidationErrors('relationship');
});

test('B2: el personal de EcoLink queda exento del congelamiento', function () {
    $chain = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    imRevoke('subgestor-gestor', $chain);
    imRevoke('generator-subgestor', $chain);

    $this->actingAs(imPlatformActor(['treatment_approvals.evaluate']))
        ->postJson(imUrl($chain['approval'], 'intermediary/approve-technical'))->assertOk();
});

test('B2: los can_* reflejan el congelamiento', function () {
    $chain = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');
    imRevoke('generator-subgestor', $chain);

    $this->actingAs(imActor(['treatment_approvals.read', 'treatment_approvals.evaluate', 'treatment_approvals.approve'], $chain['subgestor']->id))
        ->getJson("/api/admin/treatment-approvals/{$chain['approval']->id}")->assertOk()
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_technical', false)
        ->assertJsonPath('treatment_approval.can_evaluate_intermediary_commercial', false);

    imRevoke('subgestor-gestor', $chain);

    $this->actingAs(imActor(['treatment_approvals.read', 'treatment_approvals.approve'], $chain['gestor']->id))
        ->getJson("/api/admin/treatment-approvals/{$chain['approval']->id}")->assertOk()
        ->assertJsonPath('treatment_approval.can_evaluate_commercial', false);
});

/**
 * Delegada registrada por un Subgestor, con los vínculos activos que la
 * sustentan (B2: sin ellos queda congelada).
 */
function imDelegatedApproval(Organization $delegator): WasteTreatmentApproval
{
    $gestor = imGestor();
    $waste = Waste::factory()->create(['status' => Waste::STATUS_APPROVED]);
    GeneratorSubgestorRelationship::query()->create(['generator_organization_id' => $waste->organization_id, 'subgestor_organization_id' => $delegator->id, 'is_active' => true]);
    SubgestorGestorRelationship::query()->create(['subgestor_organization_id' => $delegator->id, 'gestor_organization_id' => $gestor->id, 'is_active' => true]);

    return WasteTreatmentApproval::factory()->create([
        'organization_id' => $gestor->id,
        'waste_id' => $waste->id,
        'delegated_by_organization_id' => $delegator->id,
        'technical_status' => 'APPROVED',
    ]);
}

// ---- Decisión del usuario 2026-11-06 (M4): el Generador de una cadena solo ve los requisitos del Gestor ----

test('M4: en una cadena el Generador recibe los requires_* del Gestor pero no sus notas técnicas, restricciones ni notas detalladas', function () {
    ['generator' => $generator, 'approval' => $approval] = imChainWithTerms();
    $approval->forceFill([
        'requires_sds' => true,
        'requires_special_transport' => true,
        'technical_notes' => 'Nota técnica secreta del Gestor',
        'restrictions' => 'Restricción secreta del Gestor',
        'detailed_notes' => 'Detalle secreto del Gestor',
    ])->save();

    $payload = $this->actingAs(imActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()->json('treatment_approval');

    expect($payload['requires_sds'])->toBeTrue()
        ->and($payload['requires_special_transport'])->toBeTrue()
        ->and($payload['technical_notes'])->toBeNull()
        ->and($payload['restrictions'])->toBeNull()
        ->and($payload['detailed_notes'])->toBeNull()
        ->and(json_encode($payload))->not->toContain('secreta del Gestor');
});

test('el Generador no recibe la metadata interna de la evaluación (p. ej. la marca del backfill de la spec 008)', function () {
    ['generator' => $generator, 'approval' => $approval] = imChainWithTerms();
    $approval->forceFill(['metadata' => ['backfilled_by' => 'spec008']])->save();

    $payload = $this->actingAs(imActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()->json('treatment_approval');

    expect($payload)->not->toHaveKey('metadata')
        ->and(json_encode($payload))->not->toContain('backfilled_by');
});

test('M4: si rechazó el Gestor de la cadena, el Generador ve el rechazo sin el motivo del Gestor', function () {
    ['generator' => $generator, 'approval' => $approval] = imChain();
    $approval->forceFill(['technical_status' => 'REJECTED', 'technical_notes' => 'Motivo secreto del Gestor'])->save();

    $this->actingAs(imActor(['treatment_approvals.read'], $generator->id))
        ->getJson("/api/admin/treatment-approvals/{$approval->id}")->assertOk()
        ->assertJsonPath('treatment_approval.technical_status', 'REJECTED')
        ->assertJsonPath('treatment_approval.technical_notes', null);
});

test('M4: en la Actividad, la vuelta a Declarado por un rechazo del Gestor de la cadena no muestra su motivo al Generador', function () {
    $chain = imChain();
    \App\Models\GeneratorGestorRelationship::query()->create(['generator_organization_id' => $chain['generator']->id, 'gestor_organization_id' => $chain['gestor']->id, 'is_active' => true]);

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $chain['gestor']->id))
        ->postJson(imUrl($chain['approval'], 'reject-technical'), ['technical_notes' => 'Motivo secreto del Gestor'])->assertOk();

    expect($chain['waste']->fresh()->status)->toBe(Waste::STATUS_DECLARED);

    $generatorLogs = collect($this->actingAs(imActor(['audit.read'], $chain['generator']->id))
        ->getJson("/api/admin/wastes/{$chain['waste']->id}/activity?per_page=100")->assertOk()->json('data'));

    expect($generatorLogs->pluck('event_type'))->toContain('WASTE_RETURNED_TO_DECLARED')
        ->and(json_encode($generatorLogs->all()))->not->toContain('Motivo secreto del Gestor');

    // El Gestor y EcoLink conservan el motivo.
    $staffLogs = collect($this->actingAs(imPlatformActor(['audit.read']))
        ->getJson("/api/admin/wastes/{$chain['waste']->id}/activity?per_page=100")->assertOk()->json('data'));
    expect(json_encode($staffLogs->all()))->toContain('Motivo secreto del Gestor');
});

test('M4: si rechazó el Subgestor, el Generador sí ve su motivo en la Actividad', function () {
    $chain = imChain(Waste::STATUS_CLASSIFIED, 'APPROVED');

    $this->actingAs(imActor(['treatment_approvals.evaluate'], $chain['subgestor']->id))
        ->postJson(imUrl($chain['approval'], 'intermediary/reject-technical'), ['notes' => 'Motivo del Subgestor'])->assertOk();

    $generatorLogs = collect($this->actingAs(imActor(['audit.read'], $chain['generator']->id))
        ->getJson("/api/admin/wastes/{$chain['waste']->id}/activity?per_page=100")->assertOk()->json('data'));

    expect($generatorLogs->firstWhere('event_type', 'WASTE_RETURNED_TO_DECLARED')['description'] ?? '')->toContain('Motivo del Subgestor');
});

// ---- Decisión del usuario 2026-11-06: "Evaluaciones de Residuos" también para el Generador dueño ----

function imIndex($test, User $actor, string $query = ''): \Illuminate\Support\Collection
{
    return collect($test->actingAs($actor)->getJson('/api/admin/treatment-approvals'.$query)->assertOk()->json('data'));
}

test('índice: el Generador ve las evaluaciones de sus residuos (directa y de cadena) enmascaradas, con viewer_perspective OWNER', function () {
    ['generator' => $generator, 'gestor' => $gestor, 'subgestor' => $subgestor, 'waste' => $waste, 'approval' => $chain] = imChainWithTerms();
    $gestor->forceFill(['legal_name' => 'Gestor Oculto de la Cadena S.A.S.'])->save();
    $chain->forceFill(['metadata' => ['preapproved_match_source_id' => 987654]])->save();
    $directGestor = imGestor();
    $direct = WasteTreatmentApproval::factory()->create(['organization_id' => $directGestor->id, 'waste_id' => $waste->id]);
    $foreign = WasteTreatmentApproval::factory()->create(['organization_id' => imGestor()->id]);

    $response = $this->actingAs(imActor(['treatment_approvals.read'], $generator->id))->getJson('/api/admin/treatment-approvals')->assertOk();
    $rows = collect($response->json('data'));

    expect($rows->pluck('id')->all())->toContain($chain->id)->toContain($direct->id)->not->toContain($foreign->id);

    $chainRow = $rows->firstWhere('id', $chain->id);
    expect($chainRow['viewer_perspective'])->toBe('OWNER')
        ->and($chainRow['organization']['id'])->toBe($subgestor->id)
        ->and($chainRow['technical_status'])->toBe('PENDING')
        ->and($chainRow['technical_stage'])->toBe('INTERMEDIARY')
        ->and($chainRow['commercial_status'])->toBe('NEGOTIATING')
        ->and((float) $chainRow['unit_price'])->toBe(555.55)
        ->and($chainRow['can_evaluate_technical'])->toBeFalse()
        ->and($chainRow['can_evaluate_commercial'])->toBeFalse()
        ->and(array_key_exists('metadata', $chainRow))->toBeFalse()
        ->and(array_key_exists('organization_id', $chainRow))->toBeFalse();

    $json = json_encode($response->json());
    expect($json)->not->toContain('Gestor Oculto de la Cadena S.A.S.')
        ->not->toContain('"organization_id":'.$gestor->id)
        ->not->toContain('"id":'.$gestor->id.',')
        ->not->toContain('111.11')
        ->not->toContain('987654');

    $directRow = $rows->firstWhere('id', $direct->id);
    expect($directRow['viewer_perspective'])->toBe('OWNER')
        ->and($directRow['organization']['id'])->toBe($directGestor->id);
});

test('índice: Gestor, Subgestor y EcoLink conservan su vista, con su viewer_perspective', function () {
    ['gestor' => $gestor, 'subgestor' => $subgestor, 'approval' => $approval] = imChainWithTerms();

    $gestorRow = imIndex($this, imActor(['treatment_approvals.read'], $gestor->id))->firstWhere('id', $approval->id);
    $subgestorRow = imIndex($this, imActor(['treatment_approvals.read'], $subgestor->id))->firstWhere('id', $approval->id);
    $staffRow = imIndex($this, imPlatformActor(['treatment_approvals.read']))->firstWhere('id', $approval->id);

    expect($gestorRow['viewer_perspective'])->toBe('GESTOR')
        ->and($gestorRow['technical_status'])->toBe('APPROVED')
        ->and($gestorRow['commercial_status'])->toBe('APPROVED')
        ->and($subgestorRow['viewer_perspective'])->toBe('INTERMEDIARY')
        ->and($subgestorRow['intermediary_commercial_status'])->toBe('NEGOTIATING')
        ->and($staffRow['viewer_perspective'])->toBe('STAFF')
        ->and($staffRow['organization']['id'])->toBe($gestor->id);
});

test('índice: una organización dueña del residuo y evaluadora de la fila la ve como GESTOR', function () {
    $organization = imGestor();
    $waste = Waste::factory()->create(['organization_id' => $organization->id, 'status' => Waste::STATUS_IN_REVIEW]);
    $approval = WasteTreatmentApproval::factory()->create(['organization_id' => $organization->id, 'waste_id' => $waste->id]);

    $row = imIndex($this, imActor(['treatment_approvals.read', 'treatment_approvals.evaluate'], $organization->id))->firstWhere('id', $approval->id);

    expect($row['viewer_perspective'])->toBe('GESTOR')
        ->and($row['can_evaluate_technical'])->toBeTrue();
});

test('índice: para el Generador los filtros usan los estados combinados y la comercial de su contraparte', function () {
    ['generator' => $generator, 'waste' => $waste, 'approval' => $chain] = imChainWithTerms();
    $direct = WasteTreatmentApproval::factory()->create([
        'organization_id' => imGestor()->id, 'waste_id' => $waste->id,
        'technical_status' => 'APPROVED', 'commercial_status' => 'NEGOTIATING',
    ]);
    $actor = imActor(['treatment_approvals.read'], $generator->id);

    // La cadena tiene la técnica del Gestor APPROVED pero para el Generador está PENDING.
    expect(imIndex($this, $actor, '?technical_status=APPROVED')->pluck('id')->all())->toBe([$direct->id])
        ->and(imIndex($this, $actor, '?technical_status=PENDING')->pluck('id')->all())->toBe([$chain->id])
        // La comercial del Gestor de la cadena es APPROVED; la del Subgestor, NEGOTIATING.
        ->and(imIndex($this, $actor, '?commercial_status=APPROVED')->pluck('id')->all())->toBe([])
        ->and(imIndex($this, $actor, '?commercial_status=NEGOTIATING')->pluck('id')->sort()->values()->all())->toBe(collect([$chain->id, $direct->id])->sort()->values()->all())
        ->and(imIndex($this, $actor, '?waste_id='.$waste->id)->count())->toBe(2);
});
