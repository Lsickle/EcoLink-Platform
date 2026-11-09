<?php

use App\Models\CancellationReason;
use App\Models\Organization;
use App\Models\SubgestorGestorRelationship;
use App\Models\WasteServiceRequest;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestIntermediaryApprovedNotification;
use Illuminate\Support\Facades\Notification;

// Spec 011, decisiones del usuario del 2026-11-09:
//   1. Evaluación delegada: si TODOS los residuos se evaluaron por delegación
//      del Subgestor destinatario, basta su aprobación (un solo paso).
//   2. El Generador no percibe el paso intermedio: ni correo, ni estado
//      INTERMEDIARY_APPROVED, ni campos `intermediary_*` (lo ve "En revisión").

beforeEach(function () {
    scrSeedCatalogs();
});

function srdgApprove($actor, WasteServiceRequest $serviceRequest)
{
    return test()->actingAs($actor)->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve");
}

// ---------------------------------------------------------------------------
// Decisión 1 -- evaluación delegada: un solo paso
// ---------------------------------------------------------------------------

test('spec 011 decisión 2026-11-09: con TODOS los residuos delegados no hay paso intermedio; decide el Subgestor', function () {
    $scenario = scrScenario(delegated: true);
    $serviceRequest = scrSubmitted($scenario, ['items' => [
        scrStorePayload($scenario)['items'][0],
        scrExtraChainItem($scenario, delegated: true),
    ]]);

    expect($serviceRequest->requiresIntermediaryApproval())->toBeFalse()
        ->and($serviceRequest->pendingDeciderOrganizationId())->toBe($scenario['counterparty']->id);
});

test('spec 011 decisión 2026-11-09: si al menos un residuo NO es delegado, siguen los dos pasos', function () {
    $scenario = scrScenario(delegated: true);
    $serviceRequest = scrSubmitted($scenario, ['items' => [
        scrStorePayload($scenario)['items'][0],
        scrExtraChainItem($scenario, delegated: false),
    ]]);

    expect($serviceRequest->requiresIntermediaryApproval())->toBeTrue();

    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'INTERMEDIARY_APPROVED');
});

test('spec 011 decisión 2026-11-09: el Subgestor aprueba una delegada y queda Aprobada, sin correo al Gestor ni vínculo Subgestor-Gestor', function () {
    Notification::fake();

    $scenario = scrScenario(delegated: true);
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);
    $subgestorUser = scrUser($scenario['counterparty']->id);
    $reader = scrUser($scenario['generator']->id);

    // El vínculo con el Gestor de referencia no es requisito para aprobar.
    SubgestorGestorRelationship::query()->where('subgestor_organization_id', $scenario['counterparty']->id)->update(['is_active' => false]);

    srdgApprove($subgestorUser, $serviceRequest)
        ->assertOk()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED');

    $fresh = $serviceRequest->fresh();

    expect($fresh->decided_by)->toBe($subgestorUser->id)
        ->and($fresh->intermediary_decided_at)->toBeNull()
        ->and($fresh->items()->with('itemStatus')->get()->pluck('itemStatus.code')->unique()->all())->toBe(['ACCEPTED']);

    Notification::assertNothingSentTo($gestorUser);
    Notification::assertSentTo($reader, ServiceRequestDecidedNotification::class);
    Notification::assertNotSentTo($subgestorUser, ServiceRequestDecidedNotification::class);
});

test('spec 011 decisión 2026-11-09: una delegada se puede enviar sin el vínculo Subgestor-Gestor activo', function () {
    $scenario = scrScenario(delegated: true);
    $serviceRequest = scrDraft($scenario);

    SubgestorGestorRelationship::query()->where('subgestor_organization_id', $scenario['counterparty']->id)->update(['is_active' => false]);

    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")->assertOk();
});

test('spec 011 decisión 2026-11-09: en una delegada el Gestor de referencia no ve ni decide la solicitud', function () {
    $scenario = scrScenario(delegated: true);
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdgApprove($gestorUser, $serviceRequest)->assertForbidden();
    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $this->actingAs($gestorUser)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertForbidden();
});

// ---------------------------------------------------------------------------
// Decisión 2 -- el Generador no percibe el paso intermedio
// ---------------------------------------------------------------------------

test('spec 011 decisión 2026-11-09 (FR-021): el Generador no recibe correo cuando aprueba el Subgestor; solo el de la decisión final', function () {
    Notification::fake();

    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $reader = scrUser($scenario['generator']->id);
    $gestorUser = scrUser($scenario['gestor']->id);

    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    Notification::assertNothingSentTo($reader);
    Notification::assertSentTo($gestorUser, ServiceRequestIntermediaryApprovedNotification::class);

    srdgApprove($gestorUser, $serviceRequest->fresh())->assertOk();

    Notification::assertSentToTimes($reader, ServiceRequestDecidedNotification::class, 1);
});

test('spec 011 decisión 2026-11-09: para el Generador, INTERMEDIARY_APPROVED se ve como UNDER_REVIEW, sin campos intermediary_*', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $show = $this->actingAs($scenario['creator'])->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk();
    $row = collect($this->actingAs($scenario['creator'])->getJson('/api/admin/service-requests')->assertOk()->json('data'))
        ->firstWhere('id', $serviceRequest->id);

    foreach ([$show->json('service_request'), $row] as $payload) {
        expect($payload['service_status']['code'])->toBe('UNDER_REVIEW')
            ->and($payload['requires_intermediary_approval'])->toBeFalse()
            ->and($payload['pending_decider_organization_id'])->toBe($scenario['counterparty']->id)
            ->and($payload)->not->toHaveKeys(['intermediary_decided_at', 'intermediary_decided_by', 'intermediary_decided_by_user'])
            ->and(json_encode($payload))->not->toContain('INTERMEDIARY');
    }
});

test('spec 011 decisión 2026-11-09: el filtro del Generador trata INTERMEDIARY_APPROVED como UNDER_REVIEW', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $ids = fn (string $status) => collect($this->actingAs($scenario['creator'])
        ->getJson("/api/admin/service-requests?status={$status}")->assertOk()->json('data'))->pluck('id')->all();

    expect($ids('UNDER_REVIEW'))->toContain($serviceRequest->id)
        ->and($ids('INTERMEDIARY_APPROVED'))->toBe([]);
});

test('spec 011 decisión 2026-11-09: el Subgestor, el Gestor y EcoLink siguen viendo el estado real', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $staff = scrUser(Organization::query()->where('is_platform_tenant', true)->value('id'));

    foreach ([scrUser($scenario['counterparty']->id), scrUser($scenario['gestor']->id), $staff] as $viewer) {
        $this->actingAs($viewer)->getJson("/api/admin/service-requests/{$serviceRequest->id}")
            ->assertOk()
            ->assertJsonPath('service_request.service_status.code', 'INTERMEDIARY_APPROVED')
            ->assertJsonPath('service_request.requires_intermediary_approval', true);
    }
});

test('spec 011 decisión 2026-11-09: el Generador cancela una solicitud que, para él, sigue En revisión', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();

    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no se necesita.',
    ])->assertOk()->assertJsonPath('service_request.service_status.code', 'CANCELLED');
});

test('spec 011 decisión 2026-11-09: el Generador ve el rechazo del Gestor como de un solo paso', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srdgApprove(scrUser($scenario['counterparty']->id), $serviceRequest)->assertOk();
    $this->actingAs(scrUser($scenario['gestor']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'Sin cupo.'])->assertOk();

    $payload = $this->actingAs($scenario['creator'])->getJson("/api/admin/service-requests/{$serviceRequest->id}")
        ->assertOk()->json('service_request');

    expect($payload['service_status']['code'])->toBe('REJECTED')
        ->and($payload['rejected_step'])->toBe('FINAL')
        ->and($payload['rejection_reason'])->toBe('Sin cupo.')
        ->and($payload['decided_by'])->toBeNull()
        ->and($payload)->not->toHaveKeys(['intermediary_decided_at', 'intermediary_decided_by', 'intermediary_decided_by_user']);
});
