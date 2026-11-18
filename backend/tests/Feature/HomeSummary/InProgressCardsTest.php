<?php

use App\Models\Branch;
use App\Models\BusinessRole;
use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use App\Models\WasteServiceRequest;
use Database\Seeders\SidebarModuleSeeder;
use Database\Seeders\UnloadRequestStatusSeeder;

// Spec 017 (T026 redefinida, US4, aclaraciones 5, 9, 14 y 15, SC-002):
// "Cargues en curso" y "Descargues en curso" del Generador -- solo las
// propias, sin estados finales, con los Borradores aparte en el desglose --
// y los parámetros `status=in_progress` y `own=1` de los dos listados.

beforeEach(function () {
    scrSeedCatalogs();
    $this->seed(UnloadRequestStatusSeeder::class);
    $this->seed(SidebarModuleSeeder::class);

    $this->direct = scrScenario();
    $this->generator = $this->direct['generator'];
    $this->generator->enableAllSidebarModulesByDefault();
    $this->generatorUser = $this->direct['creator'];
    $this->plant = Branch::factory()->create(['organization_id' => $this->direct['gestor']->id]);
});

function ipcServiceRequest(Organization $owner, string $status, ?Organization $counterparty = null): WasteServiceRequest
{
    return scrForceStatus(WasteServiceRequest::factory()->create([
        'organization_id' => $owner->id,
        'tenant_organization_id' => $owner->id,
        'counterparty_organization_id' => $counterparty?->id,
        'gestor_organization_id' => $counterparty?->id,
    ]), $status);
}

function ipcUnloadRequest(Organization $carrier, Branch $plant, string $status, string $modality = UnloadRequest::MODALITY_SELF_TRANSPORT): UnloadRequest
{
    return UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrier->id,
        'carrier_organization_id' => $carrier->id,
        'receiving_branch_id' => $plant->id,
        'target_organization_id' => $plant->organization_id,
        'service_modality' => $modality,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);
}

/** @return array<string, array<string, mixed>> */
function ipcCards($test, User $user): array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->keyBy('key')->all();
}

function ipcTotal($test, User $user, string $url): int
{
    return $test->actingAs($user)->getJson($url)->assertOk()->json('total');
}

test('spec 017 T026 aclaraciones 5 y 15 / SC-002: cargues en curso = propias sin COMPLETED/CANCELLED/REJECTED, borradores aparte, igual que service-requests?status=in_progress&own=1', function () {
    $gestor = $this->direct['gestor'];
    foreach (['SUBMITTED', 'UNDER_REVIEW', 'INTERMEDIARY_APPROVED', 'APPROVED', 'SCHEDULED', 'DRAFT', 'DRAFT'] as $status) {
        ipcServiceRequest($this->generator, $status, $gestor);
    }
    foreach (['COMPLETED', 'CANCELLED', 'REJECTED'] as $status) {
        ipcServiceRequest($this->generator, $status, $gestor);
    }
    // De otro Generador: no cuenta.
    ipcServiceRequest(scrOrganization('GENERATOR'), 'APPROVED', $gestor);

    $card = ipcCards($this, $this->generatorUser)['load_requests_in_progress'];

    expect($card)->toBe([
        'key' => 'load_requests_in_progress',
        'module' => 'SERVICIOS',
        'label' => 'Cargues en curso',
        'status' => 'ok',
        'count' => 7,
        'breakdown' => [
            ['key' => 'SUBMITTED', 'label' => 'Enviada', 'count' => 1],
            // El Generador ve INTERMEDIARY_APPROVED como En Revisión (spec 011).
            ['key' => 'UNDER_REVIEW', 'label' => 'En Revisión', 'count' => 2],
            ['key' => 'APPROVED', 'label' => 'Aprobada', 'count' => 1],
            ['key' => 'SCHEDULED', 'label' => 'Programada', 'count' => 1],
            ['key' => 'DRAFT', 'label' => 'Borradores', 'count' => 2],
        ],
        'href' => '/admin/service-requests?status=in_progress&own=1',
    ])->and(ipcTotal($this, $this->generatorUser, '/api/admin/service-requests?status=in_progress&own=1'))->toBe(7);
});

test('spec 017 T026 aclaraciones 9 y 14 / SC-002: descargues en curso = autotransporte propio sin RECEIVED/EXTERNAL_CLOSED/REJECTED/CANCELLED (APPROVED sí), igual que unload-requests?status=in_progress&own=1', function () {
    foreach (['SUBMITTED', 'INTERMEDIARY_APPROVED', 'APPROVED', 'EXTERNAL', 'DRAFT'] as $status) {
        ipcUnloadRequest($this->generator, $this->plant, $status);
    }
    foreach (['RECEIVED', 'EXTERNAL_CLOSED', 'REJECTED', 'CANCELLED'] as $status) {
        ipcUnloadRequest($this->generator, $this->plant, $status);
    }
    // Recolección (no autotransporte) y de otro transportador: no son propias.
    ipcUnloadRequest($this->generator, $this->plant, 'APPROVED', UnloadRequest::MODALITY_COLLECTION);
    ipcUnloadRequest(scrOrganization('GENERATOR'), $this->plant, 'APPROVED');

    $card = ipcCards($this, $this->generatorUser)['unload_requests_in_progress'];

    expect($card)->toMatchArray([
        'module' => 'SERVICIOS',
        'label' => 'Descargues en curso',
        'status' => 'ok',
        'count' => 5,
        'href' => '/admin/unload-requests?status=in_progress&own=1',
    ])->and(collect($card['breakdown'])->pluck('count', 'key')->all())->toBe(['SUBMITTED' => 1, 'INTERMEDIARY_APPROVED' => 1, 'APPROVED' => 1, 'EXTERNAL' => 1, 'DRAFT' => 1])
        ->and(collect($card['breakdown'])->firstWhere('key', 'DRAFT')['label'])->toBe('Borradores')
        ->and(ipcTotal($this, $this->generatorUser, '/api/admin/unload-requests?status=in_progress&own=1'))->toBe(5);
});

test('spec 017 T026 edge case doble perspectiva: un Gestor que también es Generador solo cuenta lo propio; own=1 deja fuera lo que ve como contraparte o planta', function () {
    $dual = $this->direct['gestor'];
    OrganizationBusinessRole::query()->create([
        'organization_id' => $dual->id,
        'business_role_id' => BusinessRole::query()->where('code', 'GENERATOR')->value('id'),
        'assigned_at' => now(), 'is_active' => true,
    ]);
    $dual->enableAllSidebarModulesByDefault();
    $dualUser = scrUser($dual->id);
    $otherGestor = scrOrganization('GESTOR');
    $otherPlant = Branch::factory()->create(['organization_id' => $otherGestor->id]);

    ipcServiceRequest($dual, 'SUBMITTED', $otherGestor);
    ipcServiceRequest($this->generator, 'SUBMITTED', $dual);  // la ve como destinatario
    ipcUnloadRequest($dual, $otherPlant, 'SUBMITTED');
    ipcUnloadRequest($this->generator, $this->plant, 'SUBMITTED');  // la ve como planta

    $cards = ipcCards($this, $dualUser);

    expect($cards['load_requests_in_progress']['count'])->toBe(1)
        ->and(ipcTotal($this, $dualUser, '/api/admin/service-requests?status=in_progress&own=1'))->toBe(1)
        ->and(ipcTotal($this, $dualUser, '/api/admin/service-requests?status=in_progress'))->toBe(2)
        ->and($cards['unload_requests_in_progress']['count'])->toBe(1)
        ->and(ipcTotal($this, $dualUser, '/api/admin/unload-requests?status=in_progress&own=1'))->toBe(1)
        ->and(ipcTotal($this, $dualUser, '/api/admin/unload-requests?status=in_progress'))->toBe(2);
});

test('spec 017 T026: own solo acepta un booleano; el staff ignora own; un Gestor puro no recibe las tarjetas', function () {
    foreach (['/api/admin/service-requests', '/api/admin/unload-requests'] as $url) {
        $this->actingAs($this->generatorUser)->getJson($url.'?own=talvez')->assertUnprocessable()->assertJsonValidationErrors('own');
    }

    ipcServiceRequest($this->generator, 'SUBMITTED', $this->direct['gestor']);
    $staff = actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id'));
    expect(ipcTotal($this, $staff, '/api/admin/service-requests?status=in_progress&own=1'))
        ->toBe(ipcTotal($this, $staff, '/api/admin/service-requests?status=in_progress'));

    $this->direct['gestor']->enableAllSidebarModulesByDefault();
    expect(array_keys(ipcCards($this, scrUser($this->direct['gestor']->id))))
        ->not->toContain('load_requests_in_progress', 'unload_requests_in_progress');
});

test('spec 017 T034 hallazgo #2: las etiquetas del desglose salen de los estados reales de las solicitudes, nunca del estado propio de otra organización con el mismo código', function () {
    \App\Models\ServiceStatus::query()->create([
        'organization_id' => scrOrganization('GESTOR')->id,
        'code' => 'APPROVED',
        'name' => 'Nombre interno de otra organización',
        'sequence_order' => 99,
    ]);
    ipcServiceRequest($this->generator, 'APPROVED', $this->direct['gestor']);

    expect(ipcCards($this, $this->generatorUser)['load_requests_in_progress']['breakdown'])
        ->toBe([['key' => 'APPROVED', 'label' => 'Aprobada', 'count' => 1]]);
});

test('spec 017 T034 hallazgo #2: con solo solicitudes en INTERMEDIARY_APPROVED el desglose dice En Revisión, como lo ve el Generador', function () {
    ipcServiceRequest($this->generator, 'INTERMEDIARY_APPROVED', $this->direct['gestor']);

    expect(ipcCards($this, $this->generatorUser)['load_requests_in_progress']['breakdown'])
        ->toBe([['key' => 'UNDER_REVIEW', 'label' => 'En Revisión', 'count' => 1]]);
});
