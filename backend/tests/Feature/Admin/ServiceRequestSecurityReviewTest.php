<?php

use App\Models\CancellationReason;
use App\Models\WasteServiceRequest;
use Illuminate\Support\Facades\DB;

// Spec 011, revisión de seguridad T033: la máscara del Generador también en
// las respuestas de escritura (hallazgo 1), bloqueo de fila en
// submit/reopen/cancel (hallazgo 4), `updated_by` en la vista del Generador
// (hallazgo 5) y tope de `per_page` (hallazgo 8).

beforeEach(function () {
    scrSeedCatalogs();
});

/** El JSON no revela el Gestor detrás del Subgestor ni campos `intermediary_*`. */
function srsrExpectMaskedForGenerator(array $payload, array $scenario): void
{
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE);

    expect($payload['gestor_organization_id'] ?? null)->toBe($scenario['counterparty']->id)
        ->and($json)->not->toContain('"intermediary_')
        ->and($json)->not->toContain($scenario['gestor']->legal_name)
        ->and($json)->not->toContain('"gestor_organization_id":'.$scenario['gestor']->id)
        ->and($payload)->not->toHaveKey('updated_by');
}

function srsrApproveAsSubgestor(array $scenario, WasteServiceRequest $serviceRequest): void
{
    test()->actingAs(scrUser($scenario['counterparty']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();
}

test('T033 hallazgo 1: store devuelve la solicitud con la máscara del Generador', function () {
    $scenario = scrScenario(chain: true);

    $payload = $this->actingAs($scenario['creator'])
        ->postJson('/api/admin/service-requests', scrStorePayload($scenario))
        ->assertCreated()->json('service_request');

    srsrExpectMaskedForGenerator($payload, $scenario);
});

test('T033 hallazgo 1: update devuelve la solicitud con la máscara del Generador', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrDraft($scenario);

    $payload = $this->actingAs($scenario['creator'])
        ->putJson("/api/admin/service-requests/{$serviceRequest->id}", ['observations' => 'Portería 2'])
        ->assertOk()->json('service_request');

    srsrExpectMaskedForGenerator($payload, $scenario);
});

test('T033 hallazgo 1: submit devuelve la solicitud con la máscara del Generador', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrDraft($scenario);

    $payload = $this->actingAs($scenario['creator'])
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")
        ->assertOk()->json('service_request');

    srsrExpectMaskedForGenerator($payload, $scenario);
});

test('T033 hallazgo 1: reopen devuelve la solicitud con la máscara del Generador', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srsrApproveAsSubgestor($scenario, $serviceRequest);
    $this->actingAs(scrUser($scenario['gestor']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'Sin cupo.'])->assertOk();

    $payload = $this->actingAs($scenario['creator'])
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")
        ->assertOk()->json('service_request');

    srsrExpectMaskedForGenerator($payload, $scenario);
});

test('T033 hallazgo 1: cancel de una solicitud aprobada por el Subgestor no expone intermediary_* ni el Gestor', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srsrApproveAsSubgestor($scenario, $serviceRequest);

    $payload = $this->actingAs($scenario['creator'])
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
            'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
            'cancellation_details' => 'Ya no se necesita.',
        ])
        ->assertOk()->json('service_request');

    expect($payload['service_status']['code'])->toBe('CANCELLED')
        ->and($payload['cancellation_reason'])->not->toBeNull();

    srsrExpectMaskedForGenerator($payload, $scenario);
});

test('T033 hallazgo 5: en la cadena, show no le entrega updated_by al Generador; al Gestor sí', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    srsrApproveAsSubgestor($scenario, $serviceRequest);
    $this->actingAs(scrUser($scenario['gestor']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();

    srsrExpectMaskedForGenerator(
        $this->actingAs($scenario['creator'])->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk()->json('service_request'),
        $scenario,
    );

    expect($this->actingAs(scrUser($scenario['gestor']->id))->getJson("/api/admin/service-requests/{$serviceRequest->id}")->json('service_request'))
        ->toHaveKey('updated_by');
});

/** Las sentencias SQL `FOR UPDATE` sobre la cabecera durante la petición. */
function srsrLockQueries(Closure $request): int
{
    $locks = 0;
    DB::listen(function ($query) use (&$locks) {
        if (str_contains($query->sql, 'waste_service_requests') && str_contains(strtolower($query->sql), 'for update')) {
            $locks++;
        }
    });

    $request();

    return $locks;
}

test('T033 hallazgo 4: submit, reopen y cancel bloquean la fila de la solicitud', function () {
    $scenario = scrScenario();
    $serviceRequest = scrDraft($scenario);
    $creator = $scenario['creator'];

    expect(srsrLockQueries(fn () => $this->actingAs($creator)->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit")->assertOk()))
        ->toBeGreaterThan(0);

    $this->actingAs(scrUser($scenario['gestor']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'No.'])->assertOk();

    expect(srsrLockQueries(fn () => $this->actingAs($creator)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reopen")->assertOk()))
        ->toBeGreaterThan(0);

    expect(srsrLockQueries(fn () => $this->actingAs($creator)->postJson("/api/admin/service-requests/{$serviceRequest->id}/cancel", [
        'cancellation_reason_id' => CancellationReason::query()->where('code', 'OTHER')->value('id'),
        'cancellation_details' => 'Ya no se necesita.',
    ])->assertOk()))->toBeGreaterThan(0);
});

test('T033 hallazgo 8: per_page del listado tiene tope de 100', function () {
    $scenario = scrScenario();

    $this->actingAs($scenario['creator'])->getJson('/api/admin/service-requests?per_page=100000')
        ->assertOk()->assertJsonPath('per_page', 100);
});
