<?php

use App\Models\BusinessRole;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Models\Workflow;
use App\Models\WorkflowTransition;
use Database\Seeders\ServiceRequestWorkflowSeeder;
use Database\Seeders\ServiceStatusSeeder;
use Illuminate\Support\Facades\Schema;

// Spec 011 (Fase 2, T002/T006/T008): columnas, estado INTERMEDIARY_APPROVED,
// transiciones del paso intermedio y métodos del modelo.

beforeEach(function () {
    scrSeedCatalogs();
});

// ---- T002: migración y seeders ----

test('spec 011 data-model: waste_service_requests tiene las columnas de decisión y servicio exclusivo', function () {
    expect(Schema::hasColumns('waste_service_requests', [
        'is_exclusive_service', 'intermediary_decided_by', 'intermediary_decided_at',
        'decided_by', 'decided_at', 'rejection_reason',
    ]))->toBeTrue();

    $serviceRequest = WasteServiceRequest::factory()->create();

    expect($serviceRequest->fresh()->is_exclusive_service)->toBeFalse();
});

test('spec 011 R2: INTERMEDIARY_APPROVED "Aprobada por el Subgestor" es global, no inicial y no final', function () {
    $status = ServiceStatus::query()->whereNull('organization_id')->where('code', 'INTERMEDIARY_APPROVED')->firstOrFail();

    expect($status->name)->toBe('Aprobada por el Subgestor')
        ->and($status->is_initial_status)->toBeFalse()
        ->and($status->is_terminal_status)->toBeFalse()
        ->and($status->blocks_editing)->toBeTrue()
        ->and($status->is_active)->toBeTrue();
});

dataset('spec 011 transiciones del paso intermedio', [
    'el Subgestor aprueba el primer paso' => ['UNDER_REVIEW', 'INTERMEDIARY_APPROVED', 'SUBGESTOR'],
    'el Gestor da la aprobación final' => ['INTERMEDIARY_APPROVED', 'APPROVED', 'GESTOR'],
    'el Gestor rechaza en el segundo paso' => ['INTERMEDIARY_APPROVED', 'REJECTED', 'GESTOR'],
    'el Generador cancela en el segundo paso' => ['INTERMEDIARY_APPROVED', 'CANCELLED', 'GENERATOR'],
]);

test('spec 011 R2: transición sembrada con su único business_role', function (string $from, string $to, string $businessRoleCode) {
    $version = Workflow::query()->where('code', 'SERVICE_REQUEST')->firstOrFail()->currentVersion;
    $transition = $version->transitions()->where('from_status_code', $from)->where('to_status_code', $to)->firstOrFail();

    expect($transition->roles)->toHaveCount(1)
        ->and($transition->roles->first()->business_role_id)
        ->toBe(BusinessRole::query()->where('code', $businessRoleCode)->value('id'));
})->with('spec 011 transiciones del paso intermedio');

test('spec 011: los seeders de estado y workflow siguen siendo idempotentes', function () {
    $statuses = ServiceStatus::query()->count();
    $transitions = WorkflowTransition::query()->count();

    $this->seed(ServiceStatusSeeder::class);
    $this->seed(ServiceRequestWorkflowSeeder::class);

    expect(ServiceStatus::query()->count())->toBe($statuses)
        ->and(WorkflowTransition::query()->count())->toBe($transitions);
});

// ---- T006: métodos del modelo ----

test('spec 011 R2: requiresIntermediaryApproval() solo cuando destinatario y Gestor son distintos', function () {
    $direct = scrScenario();
    $chain = scrScenario(chain: true);

    expect(scrDraft($direct)->requiresIntermediaryApproval())->toBeFalse()
        ->and(scrDraft($chain)->requiresIntermediaryApproval())->toBeTrue()
        ->and(WasteServiceRequest::factory()->make(['counterparty_organization_id' => null, 'gestor_organization_id' => null])->requiresIntermediaryApproval())->toBeFalse();
});

test('spec 011 R2: pendingDeciderOrganizationId() en directo, cadena paso 1 y cadena paso 2', function () {
    $direct = scrScenario();
    $chain = scrScenario(chain: true);

    $directRequest = scrSubmitted($direct);
    $chainRequest = scrSubmitted($chain);

    expect($directRequest->pendingDeciderOrganizationId())->toBe($direct['gestor']->id)
        ->and($chainRequest->pendingDeciderOrganizationId())->toBe($chain['counterparty']->id)
        ->and(scrForceStatus($chainRequest, 'INTERMEDIARY_APPROVED')->pendingDeciderOrganizationId())->toBe($chain['gestor']->id);
});

test('spec 011 R2: pendingDeciderOrganizationId() es NULL fuera de un paso pendiente', function (string $code) {
    $serviceRequest = scrDraft(scrScenario(chain: true));

    expect(scrForceStatus($serviceRequest, $code)->pendingDeciderOrganizationId())->toBeNull();
})->with(['DRAFT', 'APPROVED', 'REJECTED', 'CANCELLED']);

/** Fila vieja (sin destinatario), con ítems de los Gestores indicados. */
function scrfLegacyRequest(array $gestorIds): WasteServiceRequest
{
    $serviceRequest = scrForceStatus(WasteServiceRequest::factory()->create([
        'counterparty_organization_id' => null,
        'gestor_organization_id' => null,
    ]), 'UNDER_REVIEW');

    foreach ($gestorIds as $index => $gestorId) {
        $approval = WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestorId]);

        WasteServiceRequestItem::factory()->create([
            'service_request_id' => $serviceRequest->id,
            'item_sequence' => $index + 1,
            'waste_id' => $approval->waste_id,
            'waste_treatment_approval_id' => $approval->id,
        ]);
    }

    return $serviceRequest->fresh();
}

test('spec 011 R2: en una fila vieja decide la organización de la evaluación si es una sola, si no nadie', function () {
    $gestorA = scrOrganization('GESTOR');
    $gestorB = scrOrganization('GESTOR');

    expect(scrfLegacyRequest([$gestorA->id, $gestorA->id])->pendingDeciderOrganizationId())->toBe($gestorA->id)
        ->and(scrfLegacyRequest([$gestorA->id, $gestorB->id])->pendingDeciderOrganizationId())->toBeNull();
});

/** Usuario con lectura de solicitudes en la organización. */
function scrfReader(int $organizationId): User
{
    return scrUser($organizationId, 'ADMINISTRADOR');
}

test('spec 011 R3 (FR-011): el Gestor de la cadena no ve la solicitud antes del paso 1 y sí después', function () {
    $chain = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($chain);
    $gestorReader = scrfReader($chain['gestor']->id);

    expect($serviceRequest->isVisibleTo($gestorReader))->toBeFalse()
        ->and(WasteServiceRequest::query()->visibleTo($gestorReader)->pluck('id'))->not->toContain($serviceRequest->id);

    $serviceRequest->forceFill(['intermediary_decided_at' => now()])->save();
    $serviceRequest = scrForceStatus($serviceRequest, 'INTERMEDIARY_APPROVED');

    expect($serviceRequest->isVisibleTo($gestorReader))->toBeTrue()
        ->and(WasteServiceRequest::query()->visibleTo($gestorReader)->pluck('id'))->toContain($serviceRequest->id);

    // FR-012: la conserva después aunque se cancele.
    $serviceRequest = scrForceStatus($serviceRequest, 'CANCELLED');

    expect($serviceRequest->isVisibleTo($gestorReader))->toBeTrue();
});

test('spec 011 R3: el destinatario no ve Borradores; el Generador dueño sí', function () {
    $direct = scrScenario();
    $serviceRequest = scrDraft($direct);
    $gestorReader = scrfReader($direct['gestor']->id);

    expect($serviceRequest->isVisibleTo($gestorReader))->toBeFalse()
        ->and(WasteServiceRequest::query()->visibleTo($gestorReader)->pluck('id'))->not->toContain($serviceRequest->id)
        ->and($serviceRequest->isVisibleTo($direct['creator']))->toBeTrue()
        ->and(WasteServiceRequest::query()->visibleTo($direct['creator'])->pluck('id'))->toContain($serviceRequest->id);

    $serviceRequest = scrForceStatus($serviceRequest, 'UNDER_REVIEW');

    expect($serviceRequest->isVisibleTo($gestorReader))->toBeTrue();
});

test('spec 011 R3: las filas viejas siguen visibles por evaluación, sin Borradores; un tercero no la ve', function () {
    $gestorA = scrOrganization('GESTOR');
    $outsider = scrOrganization('GESTOR');
    $serviceRequest = scrfLegacyRequest([$gestorA->id]);
    $reader = scrfReader($gestorA->id);

    expect($serviceRequest->isVisibleTo($reader))->toBeTrue()
        ->and(WasteServiceRequest::query()->visibleTo($reader)->pluck('id'))->toContain($serviceRequest->id)
        ->and($serviceRequest->isVisibleTo(scrfReader($outsider->id)))->toBeFalse()
        ->and(scrForceStatus($serviceRequest, 'DRAFT')->isVisibleTo($reader))->toBeFalse();
});

test('spec 011 data-model: accesores pending_decider_organization_id, requires_intermediary_approval y rejected_step, sin $appends global', function () {
    $chain = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($chain);

    expect($serviceRequest->toArray())->not->toHaveKey('pending_decider_organization_id');

    $appended = $serviceRequest->append(['pending_decider_organization_id', 'requires_intermediary_approval', 'rejected_step'])->toArray();

    expect($appended['pending_decider_organization_id'])->toBe($chain['counterparty']->id)
        ->and($appended['requires_intermediary_approval'])->toBeTrue()
        ->and($appended['rejected_step'])->toBeNull();

    // Rechazada sin aprobación del Subgestor -> la rechazó el Subgestor.
    expect(scrForceStatus($serviceRequest, 'REJECTED')->rejected_step)->toBe('INTERMEDIARY');

    $serviceRequest->forceFill(['intermediary_decided_at' => now()])->save();

    expect($serviceRequest->fresh()->rejected_step)->toBe('FINAL');
});

// ---- T008: migración de datos (FR-028) ----

test('spec 011 FR-028: las solicitudes en curso vuelven a UNDER_REVIEW con sus ítems en PENDING; las demás no cambian', function () {
    $accepted = ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id');
    $rejected = ServiceItemStatus::query()->where('code', 'REJECTED')->value('id');
    $pending = ServiceItemStatus::query()->where('code', 'PENDING')->value('id');

    $make = function (string $code, int $itemStatusId): WasteServiceRequest {
        $serviceRequest = scrForceStatus(WasteServiceRequest::factory()->create(), $code);
        WasteServiceRequestItem::factory()->create(['service_request_id' => $serviceRequest->id, 'item_status_id' => $itemStatusId]);

        return $serviceRequest;
    };

    $submitted = $make('SUBMITTED', $accepted);
    $underReview = $make('UNDER_REVIEW', $rejected);
    $approved = $make('APPROVED', $accepted);
    $rejectedRequest = $make('REJECTED', $rejected);

    $migration = require base_path('database/migrations/2026_11_08_100002_reset_in_flight_service_request_item_decisions.php');
    $migration->up();

    expect($submitted->fresh()->serviceStatus->code)->toBe('UNDER_REVIEW')
        ->and($submitted->items()->value('item_status_id'))->toBe($pending)
        ->and($underReview->fresh()->serviceStatus->code)->toBe('UNDER_REVIEW')
        ->and($underReview->items()->value('item_status_id'))->toBe($pending)
        ->and($approved->fresh()->serviceStatus->code)->toBe('APPROVED')
        ->and($approved->items()->value('item_status_id'))->toBe($accepted)
        ->and($rejectedRequest->fresh()->serviceStatus->code)->toBe('REJECTED')
        ->and($rejectedRequest->items()->value('item_status_id'))->toBe($rejected);
});
