<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\WasteTreatmentApproval;

// Spec 017 (T020, contracts/api.md, aclaración 6): `awaiting=me` en los
// listados de Solicitudes de Cargue, Solicitudes de Descargue y Evaluaciones
// de Residuos. Aplica el scope `awaiting*` sobre el alcance vigente del
// listado (no lo amplía); otro valor -> 422; el personal de EcoLink lo ignora.

beforeEach(function () {
    scrSeedCatalogs();
    test()->seed(\Database\Seeders\UnloadRequestStatusSeeder::class);
    $this->staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
});

function alIds($response): array
{
    return collect($response->json('data'))->pluck('id')->sort()->values()->all();
}

test('spec 017 T020: service-requests?awaiting=me deja solo las que decide la organización del usuario', function () {
    $chain = scrScenario(chain: true);
    $subgestorTurn = scrSubmitted($chain);
    $gestorTurn = scrForceStatus(scrSubmitted($chain), 'INTERMEDIARY_APPROVED');
    // El Gestor de la cadena la ve desde la decisión del Subgestor (spec 011 R3).
    $gestorTurn->forceFill(['intermediary_decided_at' => now()])->save();
    scrForceStatus(scrSubmitted($chain), 'APPROVED');
    $subgestorUser = scrUser($chain['counterparty']->id);
    $gestorUser = scrUser($chain['gestor']->id);

    expect(alIds($this->actingAs($subgestorUser)->getJson('/api/admin/service-requests?awaiting=me')->assertOk()->assertJsonPath('total', 1)))->toBe([$subgestorTurn->id])
        ->and(alIds($this->actingAs($gestorUser)->getJson('/api/admin/service-requests?awaiting=me')->assertOk()))->toBe([$gestorTurn->id])
        // El Generador no decide ninguna.
        ->and($this->actingAs($chain['creator'])->getJson('/api/admin/service-requests?awaiting=me')->assertOk()->json('total'))->toBe(0);
});

test('spec 017 T020: unload-requests?awaiting=me -- en la cadena le cuenta al Subgestor antes que al Gestor', function () {
    $carrier = scrOrganization('GENERATOR');
    $gestor = scrOrganization('GESTOR');
    $subgestor = scrOrganization('SUBGESTOR');
    $plant = Branch::factory()->create(['organization_id' => $gestor->id]);
    $make = fn (string $status) => UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrier->id, 'carrier_organization_id' => $carrier->id,
        'receiving_branch_id' => $plant->id, 'target_organization_id' => $subgestor->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);
    $before = $make('SUBMITTED');
    $after = $make('INTERMEDIARY_APPROVED');
    $make('APPROVED');

    expect(alIds($this->actingAs(scrUser($subgestor->id))->getJson('/api/admin/unload-requests?awaiting=me')->assertOk()))->toBe([$before->id])
        ->and(alIds($this->actingAs(scrUser($gestor->id))->getJson('/api/admin/unload-requests?awaiting=me')->assertOk()))->toBe([$after->id]);
});

test('spec 017 T020: treatment-approvals?awaiting=me deja las evaluaciones por responder técnicamente', function () {
    $gestor = scrOrganization('GESTOR');
    $pending = WasteTreatmentApproval::factory()->create(['organization_id' => $gestor->id]);
    WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $gestor->id]);

    expect(alIds($this->actingAs(scrUser($gestor->id))->getJson('/api/admin/treatment-approvals?awaiting=me')->assertOk()))->toBe([$pending->id]);
});

test('spec 017 T020: awaiting solo acepta "me"; otro valor -> 422 en los tres listados', function () {
    $user = scrUser(scrOrganization('GESTOR')->id);

    foreach (['/api/admin/service-requests', '/api/admin/unload-requests', '/api/admin/treatment-approvals'] as $url) {
        $this->actingAs($user)->getJson($url.'?awaiting=todos')->assertUnprocessable()->assertJsonValidationErrors('awaiting');
    }
});

test('spec 017 T020: el personal de EcoLink ignora awaiting=me (mismo total que sin el parámetro)', function () {
    $direct = scrScenario();
    scrSubmitted($direct);
    scrForceStatus(scrSubmitted($direct), 'APPROVED');
    WasteTreatmentApproval::factory()->viable()->create(['organization_id' => $direct['gestor']->id]);

    foreach (['/api/admin/service-requests', '/api/admin/unload-requests', '/api/admin/treatment-approvals'] as $url) {
        $without = $this->actingAs($this->staff)->getJson($url)->assertOk()->json('total');
        expect($this->actingAs($this->staff)->getJson($url.'?awaiting=me')->assertOk()->json('total'))->toBe($without);
    }
});

test('spec 017 T020: awaiting=me no amplía el alcance -- el Gestor de la cadena no ve la que espera al Subgestor', function () {
    $chain = scrScenario(chain: true);
    scrSubmitted($chain);

    expect($this->actingAs(scrUser($chain['gestor']->id))->getJson('/api/admin/service-requests?awaiting=me')->assertOk()->json('total'))->toBe(0)
        ->and($this->actingAs(scrUser(scrOrganization('GESTOR')->id))->getJson('/api/admin/service-requests?awaiting=me')->assertOk()->json('total'))->toBe(0);
});
