<?php

use App\Models\WasteServiceRequest;
use App\Models\WasteTreatmentApproval;
use Illuminate\Support\Facades\DB;

// Spec 012 (FR-014, research R2, T010): el tipo de flujo se fija al enviar.

beforeEach(function () {
    scrSeedCatalogs();
});

test('FR-014: submit fija DIRECT, CHAIN o DELEGATED según la regla de la spec 011', function (bool $chain, bool $delegated, string $expected) {
    $scenario = scrScenario(chain: $chain, delegated: $delegated);

    $serviceRequest = scrSubmitted($scenario);

    expect($serviceRequest->flow_type)->toBe($expected);
})->with([
    'directo' => [false, false, 'DIRECT'],
    'cadena' => [true, false, 'CHAIN'],
    'delegada' => [false, true, 'DELEGATED'],
]);

test('FR-014: un Borrador no tiene flow_type y reabrir lo limpia', function () {
    $scenario = scrScenario(chain: true);
    $draft = scrDraft($scenario);

    expect($draft->flow_type)->toBeNull();

    $submitted = scrSubmitted($scenario);
    scrForceStatus($submitted, 'REJECTED');

    $this->actingAs($scenario['creator'])
        ->postJson("/api/admin/service-requests/{$submitted->id}/reopen")
        ->assertOk();

    expect($submitted->fresh()->flow_type)->toBeNull();
});

test('FR-014: cambiar la delegación de la evaluación después de enviar no altera el flujo', function () {
    $scenario = scrScenario(delegated: true);
    $serviceRequest = scrSubmitted($scenario);

    expect($serviceRequest->flow_type)->toBe('DELEGATED');

    WasteTreatmentApproval::query()->whereKey($scenario['approval']->id)->update([
        'delegated_by_organization_id' => null,
        'forwarded_by_organization_id' => $scenario['counterparty']->id,
    ]);

    $fresh = WasteServiceRequest::query()->findOrFail($serviceRequest->id);

    expect($fresh->flow_type)->toBe('DELEGATED')
        ->and($fresh->schedulingOrganizationId())->toBe($scenario['counterparty']->id);
});

test('FR-018: el Generador dueño no recibe flow_type (máscara spec 011)', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);

    $show = $this->actingAs($scenario['creator'])->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk();
    expect($show->json('service_request'))->not->toHaveKey('flow_type');

    $index = $this->actingAs($scenario['creator'])->getJson('/api/admin/service-requests')->assertOk();
    expect($index->json('data.0'))->not->toHaveKey('flow_type');

    $subgestor = scrUser($scenario['counterparty']->id);
    $this->actingAs($subgestor)->getJson("/api/admin/service-requests/{$serviceRequest->id}")
        ->assertOk()
        ->assertJsonPath('service_request.flow_type', 'CHAIN');
});

test('R2: el backfill asigna flow_type a toda solicitud no Borrador y DIRECT a las filas sin destinatario', function () {
    $direct = scrSubmitted(scrScenario());
    $chain = scrSubmitted(scrScenario(chain: true));
    $delegated = scrSubmitted(scrScenario(delegated: true));
    $draft = scrDraft(scrScenario());
    $legacy = scrForceStatus(WasteServiceRequest::factory()->create(['counterparty_organization_id' => null]), 'APPROVED');

    DB::table('waste_service_requests')->update(['flow_type' => null]);

    $migration = include database_path('migrations/2026_11_10_000007_backfill_flow_type_on_waste_service_requests.php');
    $migration->up();

    expect($direct->fresh()->flow_type)->toBe('DIRECT')
        ->and($chain->fresh()->flow_type)->toBe('CHAIN')
        ->and($delegated->fresh()->flow_type)->toBe('DELEGATED')
        ->and($draft->fresh()->flow_type)->toBeNull()
        ->and($legacy->fresh()->flow_type)->toBe('DIRECT');
});
