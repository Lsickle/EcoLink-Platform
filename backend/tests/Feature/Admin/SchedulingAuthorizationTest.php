<?php

use App\Models\Branch;
use App\Models\GestorCarrierAuthorization;
use App\Models\Organization;
use App\Models\ServiceItemStatus;
use App\Models\ServiceStatus;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Models\WasteServiceRequestItem;
use App\Models\WasteTreatmentApproval;
use App\Services\SchedulingAuthorization;

// Spec 012 (FR-013, FR-014, research R2, decisión del usuario D3, T013).

beforeEach(function () {
    scrSeedCatalogs();
});

/** Solicitud aprobada del escenario de la spec 011, con su flow_type fijado. */
function saApproved(array $scenario): WasteServiceRequest
{
    $serviceRequest = scrSubmitted($scenario);

    return scrForceStatus($serviceRequest, 'APPROVED');
}

test('FR-013: en el flujo directo programa el Gestor', function () {
    $scenario = scrScenario();
    $serviceRequest = saApproved($scenario);

    expect($serviceRequest->schedulingOrganizationId())->toBe($scenario['gestor']->id)
        ->and(SchedulingAuthorization::canSchedule($serviceRequest, $scenario['gestor']->id))->toBeTrue()
        ->and(SchedulingAuthorization::canSchedule($serviceRequest, Organization::factory()->create()->id))->toBeFalse();
});

test('FR-013: en la cadena y en la delegada programa el Subgestor, no el Gestor', function (bool $delegated) {
    $scenario = scrScenario(chain: true, delegated: $delegated);
    $serviceRequest = saApproved($scenario);

    expect($serviceRequest->schedulingOrganizationId())->toBe($scenario['counterparty']->id)
        ->and(SchedulingAuthorization::canSchedule($serviceRequest, $scenario['counterparty']->id))->toBeTrue()
        ->and(SchedulingAuthorization::canSchedule($serviceRequest, $scenario['gestor']->id))->toBeFalse();
})->with(['cadena' => [false], 'delegada' => [true]]);

test('D3: Modalidad 3 -- programa el transportador autorizado por la organización a la que le toca', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = saApproved($scenario);
    $byGestor = scrOrganization('TRANSPORTER');
    $bySubgestor = scrOrganization('TRANSPORTER');

    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $scenario['gestor']->id, 'carrier_organization_id' => $byGestor->id, 'is_active' => true]);
    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $scenario['counterparty']->id, 'carrier_organization_id' => $bySubgestor->id, 'is_active' => true]);

    expect(SchedulingAuthorization::canSchedule($serviceRequest, $bySubgestor->id))->toBeTrue()
        ->and(SchedulingAuthorization::canSchedule($serviceRequest, $byGestor->id))->toBeFalse();

    expect(WasteServiceRequest::query()->schedulableBy($bySubgestor->id)->pluck('id')->all())->toBe([$serviceRequest->id])
        ->and(WasteServiceRequest::query()->schedulableBy($byGestor->id)->pluck('id')->all())->toBe([])
        ->and(WasteServiceRequest::query()->schedulableBy($scenario['gestor']->id)->pluck('id')->all())->toBe([])
        ->and(WasteServiceRequest::query()->schedulableBy($scenario['counterparty']->id)->pluck('id')->all())->toBe([$serviceRequest->id]);
});

test('una autorización revocada ya no permite programar', function () {
    $scenario = scrScenario();
    $serviceRequest = saApproved($scenario);
    $carrier = scrOrganization('TRANSPORTER');

    GestorCarrierAuthorization::factory()->create(['gestor_organization_id' => $scenario['gestor']->id, 'carrier_organization_id' => $carrier->id, 'is_active' => false]);

    expect(SchedulingAuthorization::canSchedule($serviceRequest, $carrier->id))->toBeFalse();
});

test('filas viejas sin destinatario: programa el Gestor de la evaluación de sus ítems', function () {
    $generator = scrOrganization('GENERATOR');
    $gestor = scrOrganization('GESTOR');
    $branch = Branch::factory()->create(['organization_id' => $generator->id]);
    $waste = Waste::factory()->create(['organization_id' => $generator->id]);
    $approval = WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestor->id, 'waste_id' => $waste->id]);

    $serviceRequest = WasteServiceRequest::factory()->create([
        'organization_id' => $generator->id,
        'branch_id' => $branch->id,
        'counterparty_organization_id' => null,
        'service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'APPROVED')->value('id'),
    ]);
    WasteServiceRequestItem::factory()->create([
        'service_request_id' => $serviceRequest->id,
        'waste_id' => $waste->id,
        'waste_treatment_approval_id' => $approval->id,
        'item_status_id' => ServiceItemStatus::query()->where('code', 'ACCEPTED')->value('id'),
    ]);

    expect(SchedulingAuthorization::canSchedule($serviceRequest, $gestor->id))->toBeTrue()
        ->and(SchedulingAuthorization::canSchedule($serviceRequest, Organization::factory()->create()->id))->toBeFalse()
        ->and(WasteServiceRequest::query()->schedulableBy($gestor->id)->pluck('id')->all())->toBe([$serviceRequest->id]);
});
