<?php

use App\Models\CancellationReason;
use App\Models\Organization;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Models\UserRole;
use App\Models\WasteServiceRequest;
use App\Models\WorkflowLog;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestIntermediaryApprovedNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use Illuminate\Support\Facades\Notification;

// Spec 011 (US1, US2): la Solicitud de Cargue se aprueba o se rechaza COMPLETA.
// Directo: un paso, el Gestor. Cadena: el Subgestor y, si aprueba, el Gestor,
// que antes no la ve (FR-011). Reemplaza la decisión por ítem (D-S25 se
// conserva en la autorización por organización).

beforeEach(function () {
    scrSeedCatalogs();
});

function srdApprove(User $actor, WasteServiceRequest $serviceRequest, array $body = [])
{
    return test()->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve", $body);
}

function srdReject(User $actor, WasteServiceRequest $serviceRequest, ?string $reason = 'Las cantidades no corresponden a lo acordado.', array $body = [])
{
    return test()->actingAs($actor)->postJson(
        "/api/admin/service-requests/{$serviceRequest->id}/reject",
        $reason === null ? $body : ['reason' => $reason, ...$body],
    );
}

/** Usuario con SOLO los permisos indicados (rol ad-hoc). */
function srdUserWithPermissions(int $organizationId, array $codes): User
{
    $user = User::factory()->create(['tenant_organization_id' => $organizationId]);
    $role = Role::factory()->create();

    foreach ($codes as $code) {
        RolePermission::query()->create([
            'role_id' => $role->id,
            'permission_id' => Permission::query()->where('code', $code)->firstOrFail()->id,
            'is_active' => true,
        ]);
    }

    UserRole::query()->create(['user_id' => $user->id, 'role_id' => $role->id, 'is_active' => true]);

    return $user;
}

function srdPlatformStaff(): User
{
    return scrUser(Organization::query()->where('is_platform_tenant', true)->value('id'), 'ADMINISTRADOR');
}

function srdItemCodes(WasteServiceRequest $serviceRequest): array
{
    return $serviceRequest->items()->with('itemStatus')->get()->map(fn ($item) => $item->itemStatus->code)->unique()->values()->all();
}

function srdIndexIds(User $actor, string $query = ''): array
{
    return collect(test()->actingAs($actor)->getJson("/api/admin/service-requests{$query}")->assertOk()->json('data'))->pluck('id')->all();
}

// ---------------------------------------------------------------------------
// US1 -- flujo directo
// ---------------------------------------------------------------------------

test('spec 011 US1 FR-001/FR-005: el Gestor aprueba la solicitud completa: Aprobada, ítems aceptados y decided_*', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdApprove($gestorUser, $serviceRequest, ['expected_status' => 'UNDER_REVIEW'])
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED');

    $fresh = $serviceRequest->fresh();

    expect($fresh->decided_by)->toBe($gestorUser->id)
        ->and($fresh->decided_at)->not->toBeNull()
        ->and($fresh->intermediary_decided_at)->toBeNull()
        ->and(srdItemCodes($fresh))->toBe(['ACCEPTED']);

    // FR-008: historial y auditoría con la organización que decidió.
    expect(WorkflowLog::query()->where('process_id', $serviceRequest->id)->where('new_status', 'APPROVED')->value('user_id'))->toBe($gestorUser->id);

    $log = SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_APPROVED')->firstOrFail();
    expect($log->metadata['decider_organization_id'])->toBe($scenario['gestor']->id)
        ->and($log->metadata['to'])->toBe('APPROVED');
});

test('spec 011 US1 FR-002: rechazar exige motivo; con motivo queda Rechazada con rejection_reason y los ítems pendientes', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdReject($gestorUser, $serviceRequest, null)->assertUnprocessable()->assertJsonValidationErrors('reason');

    srdReject($gestorUser, $serviceRequest, 'Sin capacidad esta semana.')
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'REJECTED')
        ->assertJsonPath('service_request.rejection_reason', 'Sin capacidad esta semana.');

    $fresh = $serviceRequest->fresh();

    expect($fresh->decided_by)->toBe($gestorUser->id)
        ->and(srdItemCodes($fresh))->toBe(['PENDING'])
        ->and(SecurityLog::query()->where('event_type', 'SERVICE_REQUEST_REJECTED')->firstOrFail()->metadata['rejection_reason'])->toBe('Sin capacidad esta semana.');
});

test('spec 011 US1 FR-007: no se decide una solicitud sin paso pendiente (422)', function (string $code) {
    $scenario = scrScenario();
    $serviceRequest = scrForceStatus(scrSubmitted($scenario), $code);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdApprove($gestorUser, $serviceRequest)->assertUnprocessable()->assertJsonValidationErrors('service_status');
    srdReject($gestorUser, $serviceRequest)->assertUnprocessable()->assertJsonValidationErrors('service_status');

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe($code);
})->with(['APPROVED', 'REJECTED', 'CANCELLED']);

test('spec 011 US1 escenario 6: el Gestor no ve ni decide un Borrador (403); el personal de EcoLink recibe 422', function () {
    $scenario = scrScenario();
    $serviceRequest = scrDraft($scenario);

    srdApprove(scrUser($scenario['gestor']->id), $serviceRequest)->assertForbidden();
    srdApprove(srdPlatformStaff(), $serviceRequest)->assertUnprocessable()->assertJsonValidationErrors('service_status');

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('DRAFT');
});

test('spec 011 FR-007: 403 a otra organización con el permiso, y al Gestor sin service_requests.evaluate', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);

    srdApprove(scrUser(scrOrganization('GESTOR')->id), $serviceRequest)->assertForbidden();
    srdReject(scrUser(scrOrganization('GESTOR')->id), $serviceRequest)->assertForbidden();
    srdApprove(srdUserWithPermissions($scenario['gestor']->id, ['service_requests.read']), $serviceRequest)->assertForbidden();
    // El Generador dueño tampoco decide su propia solicitud.
    srdApprove($scenario['creator'], $serviceRequest)->assertForbidden();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('UNDER_REVIEW');
});

test('spec 011 decisión 6: deciden ADMINISTRADOR, OPERACIONES y TÉCNICO AMBIENTAL con los permisos reales del seeder', function (string $roleCode) {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);

    srdApprove(scrUser($scenario['gestor']->id, $roleCode), $serviceRequest)
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'APPROVED');
})->with(['ADMINISTRADOR', 'OPERACIONES', 'TECNICO_AMBIENTAL']);

test('spec 011 (plan, corrección a la spec): el personal de EcoLink puede decidir cualquier paso', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $staff = srdPlatformStaff();

    srdApprove($staff, $serviceRequest)->assertOk()->assertJsonPath('service_request.service_status.code', 'INTERMEDIARY_APPROVED');
    srdApprove($staff, $serviceRequest->fresh())->assertOk()->assertJsonPath('service_request.service_status.code', 'APPROVED');

    expect($serviceRequest->fresh()->intermediary_decided_by)->toBe($staff->id)
        ->and($serviceRequest->fresh()->decided_by)->toBe($staff->id);
});

test('spec 011 FR-001 (R1): las rutas de decisión por ítem ya no existen', function () {
    $scenario = scrScenario();
    $item = scrSubmitted($scenario)->items()->firstOrFail();
    $gestorUser = scrUser($scenario['gestor']->id);

    $this->actingAs($gestorUser)->postJson("/api/admin/service-requests/items/{$item->id}/approve")->assertNotFound();
    $this->actingAs($gestorUser)->postJson("/api/admin/service-requests/items/{$item->id}/reject", ['notes' => 'x'])->assertNotFound();

    expect(srdItemCodes($item->serviceRequest))->toBe(['PENDING']);
});

test('spec 011 FR-009 (D-S23): reabrir limpia la decisión y deja los ítems pendientes; el historial se conserva', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);
    srdReject(scrUser($scenario['gestor']->id), $serviceRequest)->assertOk();

    $this->actingAs($scenario['creator'])
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'DRAFT');

    $fresh = $serviceRequest->fresh();

    expect($fresh->decided_by)->toBeNull()
        ->and($fresh->decided_at)->toBeNull()
        ->and($fresh->rejection_reason)->toBeNull()
        ->and($fresh->intermediary_decided_at)->toBeNull()
        ->and(srdItemCodes($fresh))->toBe(['PENDING'])
        ->and(WorkflowLog::query()->where('process_id', $serviceRequest->id)->where('new_status', 'REJECTED')->exists())->toBeTrue();

    // US1 escenario 4: reenviada, vuelve a estar pendiente del Gestor.
    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")->assertOk();

    srdApprove(scrUser($scenario['gestor']->id), $serviceRequest->fresh())->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED');
});

test('spec 011 FR-022: al aprobar o rechazar en directo se avisa al Generador', function (bool $approve) {
    Notification::fake();

    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);
    $reader = scrUser($scenario['generator']->id);
    $gestorUser = scrUser($scenario['gestor']->id);

    ($approve ? srdApprove($gestorUser, $serviceRequest) : srdReject($gestorUser, $serviceRequest))->assertOk();

    Notification::assertSentTo($reader, ServiceRequestDecidedNotification::class);
    Notification::assertNotSentTo($gestorUser, ServiceRequestDecidedNotification::class);
})->with(['aprobación' => true, 'rechazo' => false]);

test('spec 011 FR-022/FR-023: el correo de rechazo trae el motivo escapado como HTML y el botón Ver la solicitud', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);
    $reason = '<a href="http://evil.test">Pague aquí</a> [enlace](http://evil.test)';

    srdReject(scrUser($scenario['gestor']->id), $serviceRequest, $reason)->assertOk();

    $mail = (new ServiceRequestDecidedNotification($serviceRequest->fresh(), 'EcoTrata S.A.S.', false, $reason))->toMail(User::factory()->make());
    $html = (string) $mail->render();

    expect($html)->toContain('Motivo del rechazo')
        ->toContain('Pague aquí')
        // El `<a>` llega escapado (&lt;a …) y el enlace Markdown, literal.
        ->not->toContain('<a href="http://evil.test"')
        ->toContain('[enlace](http://evil.test)')
        ->and($mail->actionText)->toBe('Ver la solicitud');
});

// ---------------------------------------------------------------------------
// US2 -- cadena Generador -> Subgestor -> Gestor
// ---------------------------------------------------------------------------

test('spec 011 US2 FR-011/FR-020: antes del paso 1 el Gestor no ve la solicitud, no puede decidirla ni recibió el correo de envío', function () {
    Notification::fake();

    $scenario = scrScenario(chain: true);
    $gestorUser = scrUser($scenario['gestor']->id);
    $subgestorUser = scrUser($scenario['counterparty']->id);
    $serviceRequest = scrSubmitted($scenario);

    expect(srdIndexIds($gestorUser))->not->toContain($serviceRequest->id);

    $this->actingAs($gestorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertForbidden();
    srdApprove($gestorUser, $serviceRequest)->assertForbidden();
    srdReject($gestorUser, $serviceRequest)->assertForbidden();

    Notification::assertSentTo($subgestorUser, ServiceRequestSubmittedNotification::class);
    Notification::assertNotSentTo($gestorUser, ServiceRequestSubmittedNotification::class);
});

test('spec 011 US2 FR-004/FR-021: el Subgestor aprueba el primer paso; el Gestor la ve y recibe el correo; el Generador no (decisión 2026-11-09)', function () {
    Notification::fake();

    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);
    $subgestorUser = scrUser($scenario['counterparty']->id, 'OPERACIONES');
    $reader = scrUser($scenario['generator']->id);

    srdApprove($subgestorUser, $serviceRequest, ['expected_status' => 'UNDER_REVIEW'])
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'INTERMEDIARY_APPROVED');

    $fresh = $serviceRequest->fresh();

    expect($fresh->intermediary_decided_by)->toBe($subgestorUser->id)
        ->and($fresh->intermediary_decided_at)->not->toBeNull()
        ->and($fresh->decided_at)->toBeNull()
        // FR-027: los ítems siguen pendientes hasta la aprobación final.
        ->and(srdItemCodes($fresh))->toBe(['PENDING'])
        ->and(srdIndexIds($gestorUser))->toContain($serviceRequest->id)
        ->and(srdIndexIds($gestorUser, '?status=INTERMEDIARY_APPROVED'))->toContain($serviceRequest->id)
        ->and(srdIndexIds($gestorUser, '?status=UNDER_REVIEW'))->not->toContain($serviceRequest->id);

    $this->actingAs($gestorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")
        ->assertOk()
        ->assertJsonPath('service_request.pending_decider_organization_id', $scenario['gestor']->id)
        ->assertJsonPath('service_request.requires_intermediary_approval', true)
        ->assertJsonPath('service_request.intermediary_decided_by_user.id', $subgestorUser->id);

    Notification::assertSentTo($gestorUser, ServiceRequestIntermediaryApprovedNotification::class);
    Notification::assertNotSentTo($reader, ServiceRequestIntermediaryApprovedNotification::class);
    Notification::assertNotSentTo($reader, ServiceRequestDecidedNotification::class);
    Notification::assertNotSentTo($subgestorUser, ServiceRequestIntermediaryApprovedNotification::class);
});

test('spec 011 US2 escenario 4: el Subgestor no vuelve a decidir una solicitud que ya aprobó', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $subgestorUser = scrUser($scenario['counterparty']->id);

    srdApprove($subgestorUser, $serviceRequest)->assertOk();

    srdApprove($subgestorUser, $serviceRequest->fresh())->assertForbidden();
    srdReject($subgestorUser, $serviceRequest->fresh())->assertForbidden();

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('INTERMEDIARY_APPROVED');
});

test('spec 011 US2 FR-005/FR-022: el Gestor da la aprobación final; avisan al Generador y al Subgestor', function () {
    Notification::fake();

    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $subgestorUser = scrUser($scenario['counterparty']->id);
    $gestorUser = scrUser($scenario['gestor']->id);
    $reader = scrUser($scenario['generator']->id);

    srdApprove($subgestorUser, $serviceRequest)->assertOk();
    srdApprove($gestorUser, $serviceRequest->fresh(), ['expected_status' => 'INTERMEDIARY_APPROVED'])
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'APPROVED');

    $fresh = $serviceRequest->fresh();

    expect($fresh->decided_by)->toBe($gestorUser->id)
        ->and($fresh->intermediary_decided_by)->toBe($subgestorUser->id)
        ->and(srdItemCodes($fresh))->toBe(['ACCEPTED']);

    Notification::assertSentTo($reader, ServiceRequestDecidedNotification::class);
    Notification::assertSentTo($subgestorUser, ServiceRequestDecidedNotification::class);
    Notification::assertNotSentTo($gestorUser, ServiceRequestDecidedNotification::class);
});

test('spec 011 US2 escenario 6: el Gestor rechaza en el paso final; el Generador y el Subgestor ven el motivo', function () {
    Notification::fake();

    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $subgestorUser = scrUser($scenario['counterparty']->id);

    srdApprove($subgestorUser, $serviceRequest)->assertOk();
    srdReject(scrUser($scenario['gestor']->id), $serviceRequest->fresh(), 'No hay cupo en planta.')->assertOk();

    foreach ([$scenario['creator'], $subgestorUser] as $viewer) {
        $this->actingAs($viewer)->getJson("/api/admin/service-requests/{$serviceRequest->id}")
            ->assertOk()
            ->assertJsonPath('service_request.service_status.code', 'REJECTED')
            ->assertJsonPath('service_request.rejection_reason', 'No hay cupo en planta.')
            ->assertJsonPath('service_request.rejected_step', 'FINAL');
    }

    Notification::assertSentTo($subgestorUser, ServiceRequestDecidedNotification::class);
});

test('spec 011 US2 escenario 7: si el Subgestor rechaza, el Gestor nunca la ve ni recibe correo', function () {
    Notification::fake();

    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $subgestorUser = scrUser($scenario['counterparty']->id);
    $gestorUser = scrUser($scenario['gestor']->id);
    $reader = scrUser($scenario['generator']->id);

    srdReject($subgestorUser, $serviceRequest, 'Faltan datos del embalaje.')
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'REJECTED')
        ->assertJsonPath('service_request.rejected_step', 'INTERMEDIARY');

    expect(srdIndexIds($gestorUser))->not->toContain($serviceRequest->id);
    $this->actingAs($gestorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertForbidden();

    Notification::assertSentTo($reader, ServiceRequestDecidedNotification::class);
    Notification::assertNothingSentTo($gestorUser);
    // El Subgestor decidió: no recibe copia de su propia decisión.
    Notification::assertNotSentTo($subgestorUser, ServiceRequestDecidedNotification::class);
});

test('spec 011 FR-012 y edge case de cancelación: el Generador cancela en el segundo paso y el Gestor la sigue viendo', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no se necesita.',
    ])->assertOk()->assertJsonPath('service_request.service_status.code', 'CANCELLED');

    expect(srdIndexIds($gestorUser))->toContain($serviceRequest->id);
    $this->actingAs($gestorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk();
});

test('spec 011 US2 escenario 8 (FR-009): rechazada en el paso final, al reabrir y reenviar vuelve a empezar por el Subgestor', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();
    srdReject($gestorUser, $serviceRequest->fresh())->assertOk();

    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")->assertOk();
    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")->assertOk();

    $fresh = $serviceRequest->fresh();

    expect($fresh->intermediary_decided_at)->toBeNull()
        ->and($fresh->intermediary_decided_by)->toBeNull()
        ->and($fresh->pendingDeciderOrganizationId())->toBe($scenario['counterparty']->id)
        ->and(srdIndexIds($gestorUser))->not->toContain($serviceRequest->id);

    srdApprove($gestorUser, $fresh)->assertForbidden();
});

test('spec 011 FR-013 (spec 006): el Generador no recibe el id ni el usuario del Gestor detrás del Subgestor', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);

    srdApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();
    srdApprove(scrUser($scenario['gestor']->id), $serviceRequest->fresh())->assertOk();

    $show = $this->actingAs($scenario['creator'])->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk();

    expect($show->json('service_request.gestor_organization_id'))->toBe($scenario['counterparty']->id)
        ->and($show->json('service_request.decided_by'))->toBeNull()
        ->and($show->json('service_request.decided_by_user'))->toBeNull()
        ->and($show->json('service_request.decided_at'))->not->toBeNull()
        ->and(json_encode($show->json('service_request')))->not->toContain('"gestor_organization_id":'.$scenario['gestor']->id);

    $row = collect($this->actingAs($scenario['creator'])->getJson('/api/admin/service-requests')->assertOk()->json('data'))
        ->firstWhere('id', $serviceRequest->id);

    expect($row['gestor_organization_id'])->toBe($scenario['counterparty']->id)
        ->and($row['decided_by'])->toBeNull();
});

test('spec 011 FR-013: en el paso del Gestor, el Generador no recibe el id del Gestor como decisor pendiente', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);

    srdApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $this->actingAs($scenario['creator'])->getJson("/api/admin/service-requests/{$serviceRequest->id}")
        ->assertOk()
        // Decisión 2026-11-09: para el Generador sigue En revisión.
        ->assertJsonPath('service_request.service_status.code', 'UNDER_REVIEW')
        ->assertJsonPath('service_request.pending_decider_organization_id', $scenario['counterparty']->id);
});
