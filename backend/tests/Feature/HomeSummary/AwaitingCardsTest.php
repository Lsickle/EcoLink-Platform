<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\SidebarModuleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;

// Spec 017 (T021, US2, FR-006, SC-002, SC-003): tarjetas "Solicitudes de
// cargue por aprobar", "Solicitudes de descargue por aprobar" y "Evaluaciones
// por responder", perspectiva GESTOR o SUBGESTOR, con el mismo número que el
// listado destino con `awaiting=me`.

beforeEach(function () {
    scrSeedCatalogs();
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(SidebarModuleSeeder::class);

    $this->chain = scrScenario(chain: true);
    foreach (['generator', 'counterparty', 'gestor'] as $side) {
        $this->chain[$side]->enableAllSidebarModulesByDefault();
    }
    $this->gestorUser = scrUser($this->chain['gestor']->id);
    $this->subgestorUser = scrUser($this->chain['counterparty']->id);
});

/** @return array<string, array<string, mixed>> */
function acCards($test, User $user): array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->keyBy('key')->all();
}

function acListingTotal($test, User $user, string $url): int
{
    return $test->actingAs($user)->getJson($url)->assertOk()->json('total');
}

function acUnloadRequest(Organization $carrier, Branch $plant, Organization $target, string $status): UnloadRequest
{
    return UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrier->id, 'carrier_organization_id' => $carrier->id,
        'receiving_branch_id' => $plant->id, 'target_organization_id' => $target->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);
}

test('spec 017 T021 US2-1 / SC-002: cargue por aprobar = listado service-requests?awaiting=me, para el Subgestor y para el Gestor de la cadena', function () {
    scrSubmitted($this->chain);
    scrSubmitted($this->chain);
    $gestorTurn = scrForceStatus(scrSubmitted($this->chain), 'INTERMEDIARY_APPROVED');
    $gestorTurn->forceFill(['intermediary_decided_at' => now()])->save();
    // Otra organización: su solicitud no cuenta para nadie de esta cadena.
    scrSubmitted(scrScenario());

    $subgestorCard = acCards($this, $this->subgestorUser)['load_requests_awaiting'];
    expect($subgestorCard)->toBe([
        'key' => 'load_requests_awaiting',
        'module' => 'SERVICIOS',
        'label' => 'Solicitudes de cargue por aprobar',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/service-requests?awaiting=me',
    ])->and($subgestorCard['count'])->toBe(acListingTotal($this, $this->subgestorUser, '/api/admin/service-requests?awaiting=me'))
        ->and(acCards($this, $this->gestorUser)['load_requests_awaiting']['count'])
        ->toBe(acListingTotal($this, $this->gestorUser, '/api/admin/service-requests?awaiting=me'))->toBe(1);
});

test('spec 017 T021 US2-2 / spec 009: descargue por aprobar en cadena le cuenta al Subgestor antes que al Gestor', function () {
    $plant = Branch::factory()->create(['organization_id' => $this->chain['gestor']->id]);
    $carrier = $this->chain['generator'];
    acUnloadRequest($carrier, $plant, $this->chain['counterparty'], 'SUBMITTED');

    $gestorCard = acCards($this, $this->gestorUser)['unload_requests_awaiting'];
    $subgestorCard = acCards($this, $this->subgestorUser)['unload_requests_awaiting'];

    expect($gestorCard)->toMatchArray(['module' => 'SERVICIOS', 'label' => 'Solicitudes de descargue por aprobar', 'count' => 0, 'href' => '/admin/unload-requests?awaiting=me'])
        ->and($subgestorCard['count'])->toBe(1)
        ->and($subgestorCard['count'])->toBe(acListingTotal($this, $this->subgestorUser, '/api/admin/unload-requests?awaiting=me'));

    acUnloadRequest($carrier, $plant, $this->chain['counterparty'], 'INTERMEDIARY_APPROVED');

    expect(acCards($this, $this->gestorUser)['unload_requests_awaiting']['count'])
        ->toBe(acListingTotal($this, $this->gestorUser, '/api/admin/unload-requests?awaiting=me'))->toBe(1);
});

test('spec 017 T021 US2-3 / SC-002: evaluaciones por responder = listado treatment-approvals?awaiting=me', function () {
    WasteTreatmentApproval::factory()->count(2)->create(['organization_id' => $this->chain['gestor']->id]);
    $forSubgestor = WasteTreatmentApproval::factory()->viable()->create([
        'organization_id' => $this->chain['gestor']->id, 'forwarded_by_organization_id' => $this->chain['counterparty']->id,
    ]);
    // Otra organización Gestor: no cuenta.
    WasteTreatmentApproval::factory()->create(['organization_id' => scrOrganization('GESTOR')->id]);

    $gestorCard = acCards($this, $this->gestorUser)['evaluations_awaiting'];
    expect($gestorCard)->toBe([
        'key' => 'evaluations_awaiting',
        'module' => 'RESIDUOS',
        'label' => 'Evaluaciones por responder',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/treatment-approvals?awaiting=me',
    ])->and($gestorCard['count'])->toBe(acListingTotal($this, $this->gestorUser, '/api/admin/treatment-approvals?awaiting=me'))
        ->and($forSubgestor->intermediary_technical_status)->toBe('PENDING')
        ->and(acCards($this, $this->subgestorUser)['evaluations_awaiting']['count'])
        ->toBe(acListingTotal($this, $this->subgestorUser, '/api/admin/treatment-approvals?awaiting=me'))->toBe(1);
});

test('spec 017 T021 R3: un Generador puro no recibe las tarjetas de aprobar; el staff tampoco', function () {
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));

    foreach ([$this->chain['creator'], $staff] as $user) {
        expect(array_keys(acCards($this, $user)))->not->toContain('load_requests_awaiting', 'unload_requests_awaiting', 'evaluations_awaiting');
    }
});

test('spec 017 aclaración 18 / US2-1: las tarjetas de aprobar exigen el permiso de decisión, no solo el de ver la lista', function () {
    $plant = Branch::factory()->create(['organization_id' => $this->chain['gestor']->id]);
    acUnloadRequest($this->chain['generator'], $plant, $this->chain['gestor'], 'SUBMITTED');
    scrSubmitted($this->chain);

    // Logística ve las listas (service_requests.read, unload_requests.read) pero no decide.
    $logistics = scrUser($this->chain['gestor']->id, 'LOGÍSTICA');
    expect($logistics->hasPermission('unload_requests.read'))->toBeTrue()
        ->and($logistics->hasPermission('unload_requests.decide'))->toBeFalse();

    $cards = acCards($this, $logistics);
    expect($cards)->not->toHaveKeys(['load_requests_awaiting', 'unload_requests_awaiting', 'evaluations_awaiting']);

    // Quien decide sí las recibe.
    expect(acCards($this, $this->gestorUser))->toHaveKeys(['load_requests_awaiting', 'unload_requests_awaiting', 'evaluations_awaiting']);
});
