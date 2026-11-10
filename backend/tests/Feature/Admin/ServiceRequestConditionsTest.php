<?php

use App\Models\CarteraStatus;
use App\Models\GeneratorGestorRelationship;
use App\Models\MeasurementUnit;
use App\Models\Organization;
use App\Models\OrganizationCarteraStatus;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteServiceRequest;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestSubmittedNotification;
use Illuminate\Support\Carbon;

// Spec 011 (US3, US4, US6): condiciones de la Solicitud de Cargue -- cartera
// contra el destinatario, revalidación al enviar y al decidir, conflicto por
// decisión concurrente y servicio exclusivo.

beforeEach(function () {
    scrSeedCatalogs();
});

function srcBlockCartera(int $generatorId, int $counterpartyId): void
{
    OrganizationCarteraStatus::query()->create([
        'generator_organization_id' => $generatorId,
        'gestor_organization_id' => $counterpartyId,
        'cartera_status_id' => CarteraStatus::query()->where('code', 'EN_COBRO')->value('id'),
        'is_active' => true,
    ]);
}

function srcSubmit(array $scenario, WasteServiceRequest $serviceRequest)
{
    return test()->actingAs($scenario['creator'])->postJson("/api/admin/service-requests/{$serviceRequest->id}/submit");
}

// ---------------------------------------------------------------------------
// US3 -- cartera contra el destinatario escogido (FR-014/FR-015)
// ---------------------------------------------------------------------------

test('spec 011 US3 FR-015: counterparties marca cartera_blocked en el destinatario bloqueado', function () {
    $scenario = scrScenario();
    $other = scrScenario();
    // Segundo destinatario del MISMO Generador, sin bloqueo.
    GeneratorGestorRelationship::query()->create([
        'generator_organization_id' => $scenario['generator']->id,
        'gestor_organization_id' => $other['gestor']->id,
    ]);
    $other['waste']->forceFill(['organization_id' => $scenario['generator']->id, 'code' => 'RES-OTRO'])->save();

    srcBlockCartera($scenario['generator']->id, $scenario['gestor']->id);

    $counterparties = collect($this->actingAs($scenario['creator'])
        ->getJson('/api/admin/service-requests/counterparties')->assertOk()->json('counterparties'));

    expect($counterparties->firstWhere('id', $scenario['gestor']->id)['cartera_blocked'])->toBeTrue()
        ->and($counterparties->firstWhere('id', $other['gestor']->id)['cartera_blocked'])->toBeFalse();
});

test('spec 011 US3 FR-014: store da 422 en counterparty_organization_id con bloqueo contra el destinatario', function () {
    $scenario = scrScenario(chain: true);
    srcBlockCartera($scenario['generator']->id, $scenario['counterparty']->id);

    $this->actingAs($scenario['creator'])
        ->postJson('/api/admin/service-requests', scrStorePayload($scenario))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('counterparty_organization_id');
});

test('spec 011 US3 escenario 3: un bloqueo contra el Gestor de la cadena no impide pedirle al Subgestor', function () {
    $scenario = scrScenario(chain: true);
    srcBlockCartera($scenario['generator']->id, $scenario['gestor']->id);

    $serviceRequest = scrDraft($scenario);

    srcSubmit($scenario, $serviceRequest)->assertOk();
});

test('spec 011 US3 escenario 4: un bloqueo que aparece después del Borrador impide el envío', function () {
    $scenario = scrScenario();
    $serviceRequest = scrDraft($scenario);
    srcBlockCartera($scenario['generator']->id, $scenario['gestor']->id);

    srcSubmit($scenario, $serviceRequest)->assertUnprocessable()->assertJsonValidationErrors('counterparty_organization_id');

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('DRAFT');
});

// ---------------------------------------------------------------------------
// US4 -- revalidación al enviar (FR-016/FR-017)
// ---------------------------------------------------------------------------

dataset('spec 011 fallas al enviar', [
    'vínculo Generador-destinatario inactivo' => [function (array $s, WasteServiceRequest $r) {
        GeneratorGestorRelationship::query()->where('generator_organization_id', $s['generator']->id)
            ->update(['is_active' => false]);
    }, 'counterparty_organization_id', false],
    'vínculo Subgestor-Gestor inactivo' => [function (array $s, WasteServiceRequest $r) {
        SubgestorGestorRelationship::query()->where('subgestor_organization_id', $s['counterparty']->id)
            ->update(['is_active' => false]);
    }, 'relationship', true],
    'residuo ya no Aprobado' => [function (array $s, WasteServiceRequest $r) {
        $s['waste']->forceFill(['status' => Waste::STATUS_CLASSIFIED])->save();
    }, 'items.0.waste_id', false],
    'residuo borrado' => [function (array $s, WasteServiceRequest $r) {
        $s['waste']->delete();
    }, 'items.0.waste_id', false],
    'evaluación inactiva' => [function (array $s, WasteServiceRequest $r) {
        $s['approval']->forceFill(['is_active' => false])->save();
    }, 'items.0.waste_treatment_approval_id', false],
    'evaluación sin la técnica del Subgestor' => [function (array $s, WasteServiceRequest $r) {
        $s['approval']->forceFill(['intermediary_technical_status' => 'PENDING'])->save();
    }, 'items.0.waste_treatment_approval_id', true],
    'cantidad 0' => [function (array $s, WasteServiceRequest $r) {
        $r->items()->update(['estimated_quantity' => 0]);
    }, 'items.0.estimated_quantity', false],
    'unidad inactiva' => [function (array $s, WasteServiceRequest $r) {
        MeasurementUnit::query()->whereKey($s['unit_id'])->update(['is_active' => false]);
    }, 'items.0.measurement_unit_id', false],
    'fecha deseada en el pasado' => [function (array $s, WasteServiceRequest $r) {
        $r->forceFill(['requested_collection_date' => now()->subDays(2)->toDateString()])->save();
    }, 'requested_collection_date', false],
    'sede de origen de otra organización' => [function (array $s, WasteServiceRequest $r) {
        $s['branch']->forceFill(['organization_id' => scrOrganization('GENERATOR')->id])->save();
    }, 'branch_id', false],
]);

test('spec 011 US4 FR-016/FR-017: submit revalida y nombra el campo del ítem', function (Closure $break, string $errorKey, bool $chain) {
    $scenario = scrScenario($chain);
    $serviceRequest = scrDraft($scenario);

    $break($scenario, $serviceRequest);

    srcSubmit($scenario, $serviceRequest)->assertUnprocessable()->assertJsonValidationErrors($errorKey);

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('DRAFT');
})->with('spec 011 fallas al enviar');

test('spec 011 FR-017: submit reúne todos los errores en un solo 422 y el mensaje nombra el residuo', function () {
    $scenario = scrScenario();
    $serviceRequest = scrDraft($scenario);

    $serviceRequest->items()->update(['estimated_quantity' => 0]);
    $serviceRequest->forceFill(['requested_collection_date' => now()->subDays(2)->toDateString()])->save();
    $scenario['approval']->forceFill(['is_active' => false])->save();
    srcBlockCartera($scenario['generator']->id, $scenario['gestor']->id);

    $response = srcSubmit($scenario, $serviceRequest)->assertUnprocessable()->assertJsonValidationErrors([
        'counterparty_organization_id', 'requested_collection_date',
        'items.0.estimated_quantity', 'items.0.waste_treatment_approval_id',
    ]);

    expect($response->json('errors')['items.0.estimated_quantity'][0])->toContain($scenario['waste']->name);
});

test('spec 011 FR-018: store y update rechazan cantidad 0 y fecha deseada pasada; hoy se acepta', function () {
    // FR-016 (R5): "hoy" es el de la zona de la organización del Generador
    // (`todayFor()`), no el de UTC. Reloj fijo a las 20:00 de Bogotá, cuando
    // UTC ya va en el día siguiente: con fechas en UTC el test fallaba todas
    // las noches de 19:00 a 24:00.
    $this->travelTo(Carbon::parse('2026-11-09 20:00:00', 'America/Bogota'));

    $scenario = scrScenario();
    $today = now($scenario['generator']->timezone ?: Organization::DEFAULT_TIMEZONE);

    $payload = scrStorePayload($scenario);
    $payload['items'][0]['estimated_quantity'] = 0;

    $this->actingAs($scenario['creator'])->postJson('/api/admin/service-requests', $payload)
        ->assertUnprocessable()->assertJsonValidationErrors('items.0.estimated_quantity');

    $this->actingAs($scenario['creator'])
        ->postJson('/api/admin/service-requests', scrStorePayload($scenario, ['requested_collection_date' => $today->copy()->subDay()->toDateString()]))
        ->assertUnprocessable()->assertJsonValidationErrors('requested_collection_date');

    $serviceRequest = scrDraft($scenario, ['requested_collection_date' => $today->toDateString()]);

    $this->actingAs($scenario['creator'])
        ->putJson("/api/admin/service-requests/{$serviceRequest->id}", ['requested_collection_date' => $today->copy()->subDays(3)->toDateString()])
        ->assertUnprocessable()->assertJsonValidationErrors('requested_collection_date');
});

// ---------------------------------------------------------------------------
// US4 -- condiciones al decidir (FR-019) y concurrencia (FR-010)
// ---------------------------------------------------------------------------

test('spec 011 FR-019: con el vínculo Generador-destinatario inactivo no se aprueba; rechazar sí', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);
    $gestorUser = scrUser($scenario['gestor']->id);

    GeneratorGestorRelationship::query()->where('generator_organization_id', $scenario['generator']->id)->update(['is_active' => false]);

    $this->actingAs($gestorUser)->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('relationship');

    $this->actingAs($gestorUser)->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['reason' => 'Vínculo terminado.'])
        ->assertOk()->assertJsonPath('service_request.service_status.code', 'REJECTED');
});

test('spec 011 FR-019: en la cadena, con el vínculo Subgestor-Gestor inactivo el Gestor no da la aprobación final', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);
    $this->actingAs(scrUser($scenario['counterparty']->id))->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")->assertOk();

    SubgestorGestorRelationship::query()->where('subgestor_organization_id', $scenario['counterparty']->id)->update(['is_active' => false]);

    $this->actingAs(scrUser($scenario['gestor']->id))->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve")
        ->assertUnprocessable()->assertJsonValidationErrors('relationship');

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('INTERMEDIARY_APPROVED');
});

test('spec 011 FR-010: si otra persona decidió primero, la segunda recibe 409 con la versión vigente', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario);

    $this->actingAs(scrUser($scenario['gestor']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve", ['expected_status' => 'UNDER_REVIEW'])
        ->assertOk();

    $this->actingAs(scrUser($scenario['gestor']->id, 'OPERACIONES'))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/reject", ['expected_status' => 'UNDER_REVIEW', 'reason' => 'Tarde.'])
        ->assertConflict()
        ->assertJsonPath('service_request.service_status.code', 'APPROVED')
        ->assertJsonStructure(['message']);

    expect($serviceRequest->fresh()->serviceStatus->code)->toBe('APPROVED')
        ->and($serviceRequest->fresh()->rejection_reason)->toBeNull();
});

test('spec 011 FR-010: en la cadena, el segundo usuario del Subgestor recibe 409 y no 403', function () {
    $scenario = scrScenario(chain: true);
    $serviceRequest = scrSubmitted($scenario);

    $this->actingAs(scrUser($scenario['counterparty']->id))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve", ['expected_status' => 'UNDER_REVIEW'])
        ->assertOk();

    $this->actingAs(scrUser($scenario['counterparty']->id, 'OPERACIONES'))
        ->postJson("/api/admin/service-requests/{$serviceRequest->id}/approve", ['expected_status' => 'UNDER_REVIEW'])
        ->assertConflict()
        ->assertJsonPath('service_request.service_status.code', 'INTERMEDIARY_APPROVED');
});

// ---------------------------------------------------------------------------
// US6 -- servicio exclusivo (FR-029/FR-030)
// ---------------------------------------------------------------------------

test('spec 011 FR-029: is_exclusive_service se guarda en store/update en Borrador y queda fijo al enviar', function () {
    $scenario = scrScenario();
    $serviceRequest = scrDraft($scenario, ['is_exclusive_service' => true]);

    expect($serviceRequest->is_exclusive_service)->toBeTrue();

    $this->actingAs($scenario['creator'])
        ->putJson("/api/admin/service-requests/{$serviceRequest->id}", ['is_exclusive_service' => false])
        ->assertOk()->assertJsonPath('service_request.is_exclusive_service', false);

    $this->actingAs($scenario['creator'])
        ->putJson("/api/admin/service-requests/{$serviceRequest->id}", ['is_exclusive_service' => true])
        ->assertOk();

    srcSubmit($scenario, $serviceRequest)->assertOk();

    $this->actingAs($scenario['creator'])
        ->putJson("/api/admin/service-requests/{$serviceRequest->id}", ['is_exclusive_service' => false])
        ->assertUnprocessable();

    expect($serviceRequest->fresh()->is_exclusive_service)->toBeTrue();
});

test('spec 011 FR-030: la marca sale en index y show para el Generador y el destinatario', function () {
    $scenario = scrScenario();
    $serviceRequest = scrSubmitted($scenario, ['is_exclusive_service' => true]);

    foreach ([$scenario['creator'], scrUser($scenario['gestor']->id)] as $viewer) {
        $row = collect($this->actingAs($viewer)->getJson('/api/admin/service-requests')->assertOk()->json('data'))
            ->firstWhere('id', $serviceRequest->id);

        expect($row['is_exclusive_service'])->toBeTrue();

        $this->actingAs($viewer)->getJson("/api/admin/service-requests/{$serviceRequest->id}")
            ->assertOk()->assertJsonPath('service_request.is_exclusive_service', true);
    }
});

test('spec 011 FR-030: los correos de envío y de decisión dicen "Servicio exclusivo"', function () {
    $serviceRequest = WasteServiceRequest::factory()->create(['request_code' => 'SR-EXC-1', 'is_exclusive_service' => true]);
    $plain = WasteServiceRequest::factory()->create(['request_code' => 'SR-EXC-2']);
    $user = User::factory()->make();

    $render = fn ($notification) => (string) $notification->toMail($user)->render();

    expect($render(new ServiceRequestSubmittedNotification($serviceRequest, 'Industrias S.A.S.', 1)))->toContain('Servicio exclusivo')
        ->and($render(new ServiceRequestDecidedNotification($serviceRequest, 'EcoTrata S.A.S.', true)))->toContain('Servicio exclusivo')
        ->and($render(new ServiceRequestSubmittedNotification($plain, 'Industrias S.A.S.', 1)))->not->toContain('Servicio exclusivo');
});
