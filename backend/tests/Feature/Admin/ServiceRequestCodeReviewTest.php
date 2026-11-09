<?php

use App\Models\Organization;
use App\Models\ServiceStatus;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Models\Workflow;
use App\Models\WorkflowServiceBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Models\WorkflowVersion;
use Illuminate\Support\Facades\DB;

// Spec 011, revisión de código T035.

beforeEach(function () {
    scrSeedCatalogs();
});

function srcrStaff()
{
    return scrUser(Organization::query()->where('is_platform_tenant', true)->value('id'));
}

/** Fila vieja (sin destinatario) en UNDER_REVIEW con ítems de dos Gestores. */
function srcrLegacyMixedRequest(Organization $gestorA, Organization $gestorB): WasteServiceRequest
{
    $generator = scrOrganization('GENERATOR');
    $serviceRequest = scrForceStatus(WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'counterparty_organization_id' => null,
        'gestor_organization_id' => null,
    ]), 'UNDER_REVIEW');

    foreach ([$gestorA, $gestorB] as $index => $gestor) {
        $approval = WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestor->id]);
        WasteServiceRequestItem::factory()->create([
            'service_request_id' => $serviceRequest->id,
            'item_sequence' => $index + 1,
            'waste_id' => $approval->waste_id,
            'waste_treatment_approval_id' => $approval->id,
        ]);
    }

    return $serviceRequest->fresh();
}

test('T035 hallazgo 1: el personal de EcoLink decide una fila vieja con varios Gestores; los Gestores siguen sin poder', function () {
    $gestorA = scrOrganization('GESTOR');
    $gestorB = scrOrganization('GESTOR');
    $approved = srcrLegacyMixedRequest($gestorA, $gestorB);
    $rejected = srcrLegacyMixedRequest($gestorA, $gestorB);

    $this->actingAs(scrUser($gestorA->id))->postJson("/api/admin/service-requests/{$approved->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('service_status');

    $this->actingAs(srcrStaff())->postJson("/api/admin/service-requests/{$approved->id}/approve")
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'APPROVED');

    $this->actingAs(srcrStaff())->postJson("/api/admin/service-requests/{$rejected->id}/reject", ['reason' => 'Se recrea por Gestor.'])
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'REJECTED');

    expect($approved->items()->with('itemStatus')->get()->pluck('itemStatus.code')->unique()->all())->toBe(['ACCEPTED']);
});

/**
 * Workflow SERVICE propio de la organización, clonado del base ANTES de la
 * spec 011 (sin las transiciones de INTERMEDIARY_APPROVED), como lo deja
 * `WorkflowController::clone()`.
 */
function srcrCustomWorkflowWithoutIntermediary(int $organizationId): Workflow
{
    $base = Workflow::query()->where('code', 'SERVICE_REQUEST')->whereNull('tenant_organization_id')->firstOrFail();
    $custom = Workflow::query()->create([
        'tenant_organization_id' => $organizationId, 'code' => $base->code, 'name' => 'Personalizado',
        'entity_type' => $base->entity_type, 'is_system' => false, 'is_active' => true,
    ]);
    $version = WorkflowVersion::query()->create(['workflow_id' => $custom->id, 'version_number' => 1, 'status' => 'PUBLISHED', 'published_at' => now()]);
    $custom->forceFill(['current_version_id' => $version->id])->save();

    $transitions = $base->currentVersion->transitions()->with('roles')->get()
        ->reject(fn (WorkflowTransition $transition) => in_array('INTERMEDIARY_APPROVED', [$transition->from_status_code, $transition->to_status_code], true));

    foreach ($transitions as $source) {
        $copy = WorkflowTransition::query()->create([
            'workflow_version_id' => $version->id, 'from_status_code' => $source->from_status_code, 'to_status_code' => $source->to_status_code,
            'is_automatic' => $source->is_automatic, 'requires_approval' => $source->requires_approval,
        ]);

        foreach ($source->roles as $role) {
            WorkflowTransitionRole::query()->create(['workflow_transition_id' => $copy->id, 'role_id' => $role->role_id, 'business_role_id' => $role->business_role_id]);
        }
    }

    WorkflowServiceBinding::query()->create(['workflow_id' => $custom->id, 'scope_type' => 'organization', 'scope_id' => $organizationId]);

    return $custom;
}

test('T035 hallazgo 2: con un workflow propio clonado antes de la spec 011, la cadena usa las transiciones del paso intermedio del base', function () {
    $scenario = scrScenario(chain: true);
    srcrCustomWorkflowWithoutIntermediary($scenario['generator']->id);

    expect(Workflow::resolveFor('SERVICE', $scenario['generator']->id)->tenant_organization_id)->toBe($scenario['generator']->id);

    $serviceRequest = scrSubmitted($scenario);

    $this->actingAs(scrUser($scenario['counterparty']->id))->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'INTERMEDIARY_APPROVED');

    $this->actingAs(scrUser($scenario['gestor']->id))->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'APPROVED');
});

test('T035 hallazgo 2: el respaldo al base no aplica a otras transiciones que el workflow propio no tenga', function () {
    $scenario = scrScenario();
    $custom = srcrCustomWorkflowWithoutIntermediary($scenario['generator']->id);
    $custom->currentVersion->transitions()->where('from_status_code', 'UNDER_REVIEW')->where('to_status_code', 'APPROVED')->delete();

    $serviceRequest = scrSubmitted($scenario);

    $this->actingAs(scrUser($scenario['gestor']->id))->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('service_status');
});

test('T035 hallazgo 3: la migración lleva un SUBMITTED propio al UNDER_REVIEW de la misma organización', function () {
    $organization = scrOrganization('GENERATOR');
    $ownSubmitted = ServiceStatus::factory()->create(['organization_id' => $organization->id, 'code' => 'SUBMITTED']);
    $ownUnderReview = ServiceStatus::factory()->create(['organization_id' => $organization->id, 'code' => 'UNDER_REVIEW']);
    $otherOrganization = scrOrganization('GENERATOR');
    $orphanSubmitted = ServiceStatus::factory()->create(['organization_id' => $otherOrganization->id, 'code' => 'SUBMITTED']);

    $mapped = WasteServiceRequest::factory()->create(['organization_id' => $organization->id]);
    $mapped->forceFill(['service_status_id' => $ownSubmitted->id])->save();
    $fallback = WasteServiceRequest::factory()->create(['organization_id' => $otherOrganization->id]);
    $fallback->forceFill(['service_status_id' => $orphanSubmitted->id])->save();
    $global = scrForceStatus(WasteServiceRequest::factory()->create(), 'SUBMITTED');

    $migration = require base_path('database/migrations/2026_11_08_100002_reset_in_flight_service_request_item_decisions.php');
    $migration->up();

    $globalUnderReview = ServiceStatus::query()->whereNull('organization_id')->where('code', 'UNDER_REVIEW')->value('id');

    expect($mapped->fresh()->service_status_id)->toBe($ownUnderReview->id)
        ->and($fallback->fresh()->service_status_id)->toBe($globalUnderReview)
        ->and($global->fresh()->service_status_id)->toBe($globalUnderReview);
});

test('T035 hallazgo 4: submit rechaza una sede de origen inactiva', function () {
    $scenario = scrScenario();
    $serviceRequest = scrDraft($scenario);
    $scenario['branch']->forceFill(['is_active' => false])->save();

    $this->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")
        ->assertUnprocessable()->assertJsonValidationErrors('branch_id');
});

/** Consultas de `GET /service-requests` para el actor. */
function srcrIndexQueryCount($actor): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    test()->actingAs($actor)->getJson('/api/admin/service-requests?per_page=50')->assertOk();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

test('T035 hallazgo 5: el index no hace consultas por fila (cadena, delegada y filas viejas)', function () {
    $staff = srcrStaff();
    $gestorA = scrOrganization('GESTOR');
    $gestorB = scrOrganization('GESTOR');

    $chain = scrScenario(chain: true);
    scrSubmitted($chain);
    srcrLegacyMixedRequest($gestorA, $gestorB);
    // Primera llamada para calentar cachés por petición (permisos, catálogos).
    srcrIndexQueryCount($staff);
    $baseline = srcrIndexQueryCount($staff);

    $delegated = scrScenario(delegated: true);
    foreach (range(1, 3) as $ignored) {
        scrSubmitted($chain);
        scrSubmitted($delegated);
        srcrLegacyMixedRequest($gestorA, $gestorB);
    }

    expect(WasteServiceRequest::query()->count())->toBe(11)
        ->and(srcrIndexQueryCount($staff))->toBe($baseline);
});

test('T035 hallazgo 5: los agregados del index dan el mismo paso que el modelo', function () {
    $staff = srcrStaff();
    $delegated = scrScenario(delegated: true);
    $delegatedRequest = scrSubmitted($delegated);
    $chain = scrScenario(chain: true);
    $chainRequest = scrSubmitted($chain);
    $gestor = scrOrganization('GESTOR');
    $legacy = srcrLegacyMixedRequest($gestor, $gestor);

    $rows = collect($this->actingAs($staff)->getJson('/api/admin/service-requests')->assertOk()->json('data'))->keyBy('id');

    expect($rows[$delegatedRequest->id]['requires_intermediary_approval'])->toBeFalse()
        ->and($rows[$delegatedRequest->id]['pending_decider_organization_id'])->toBe($delegated['counterparty']->id)
        ->and($rows[$chainRequest->id]['requires_intermediary_approval'])->toBeTrue()
        ->and($rows[$legacy->id]['pending_decider_organization_id'])->toBe($gestor->id)
        ->and($rows[$chainRequest->id])->not->toHaveKeys(['items_count', 'non_delegated_items_count', 'legacy_evaluator_count', 'legacy_evaluator_id']);
});
