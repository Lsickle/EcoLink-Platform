<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\PlantReceptionSchedule;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use App\Models\User;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T023/T024, US3, FR-006, SC-002, SC-003): tarjetas de la planta --
// "Recepciones por registrar" (DECLARED en las plantas del tenant, modo
// PLATFORM) y "Citas de recepción de hoy" (citas vigentes que se cruzan con
// hoy, en todas las plantas del tenant).

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00', 'America/Bogota'));
    CollectionRouteScenario::seedCatalogs($this);
    $this->seed(SidebarModuleSeeder::class);

    $this->plantOrganization = CollectionRouteScenario::organization('GESTOR');
    $this->plantOrganization->enableAllSidebarModulesByDefault();
    // Orden del calendario: sedes propias por nombre.
    $this->plant1 = Branch::factory()->create(['organization_id' => $this->plantOrganization->id, 'name' => 'Planta A']);
    $this->plant2 = Branch::factory()->create(['organization_id' => $this->plantOrganization->id, 'name' => 'Planta B']);
    $this->otherOrganization = CollectionRouteScenario::organization('GESTOR');
    $this->otherOrganization->enableAllSidebarModulesByDefault();
    $this->otherPlant = Branch::factory()->create(['organization_id' => $this->otherOrganization->id]);
    $this->carrier = CollectionRouteScenario::organization('TRANSPORTER');

    $this->operations = actorWithSeededRoles(['OPERACIONES'], $this->plantOrganization->id);
    $this->otherOperations = actorWithSeededRoles(['OPERACIONES'], $this->otherOrganization->id);
});

afterEach(fn () => Carbon::setTestNow());

function pctUnloadRequest($test, Branch $plant, string $status = 'APPROVED'): UnloadRequest
{
    return UnloadRequest::factory()->create([
        'tenant_organization_id' => $test->carrier->id,
        'carrier_organization_id' => $test->carrier->id,
        'receiving_branch_id' => $plant->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $status)->value('id'),
    ]);
}

function pctReception($test, Branch $plant, string $status, string $mode = UnloadReception::MODE_PLATFORM): UnloadReception
{
    $route = TransportRoute::factory()->trip('EJEC')->create(['organization_id' => $test->carrier->id]);
    $unloadRequest = pctUnloadRequest($test, $plant);
    $unloadRequest->forceFill(['transport_route_id' => $route->id])->save();

    return UnloadReception::factory()->create([
        'transport_route_id' => $route->id,
        'receiving_branch_id' => $plant->id,
        'unload_request_id' => $unloadRequest->id,
        'mode' => $mode,
        'status' => $status,
        'declared_at' => $status === UnloadReception::STATUS_OPEN ? null : now(),
    ]);
}

/** Cita en la planta entre las horas dadas (Bogotá). */
function pctSchedule($test, Branch $plant, string $start, string $end, string $urStatus = 'APPROVED', bool $scheduled = true, bool $active = true): PlantReceptionSchedule
{
    $factory = PlantReceptionSchedule::factory();

    return ($scheduled ? $factory->scheduled() : $factory)->create([
        'tenant_organization_id' => $plant->organization_id,
        'unload_request_id' => pctUnloadRequest($test, $plant, $urStatus)->id,
        'receiving_branch_id' => $plant->id,
        'scheduled_date' => Carbon::parse($start, 'America/Bogota')->toDateString(),
        'scheduled_start_at' => Carbon::parse($start, 'America/Bogota'),
        'scheduled_end_at' => Carbon::parse($end, 'America/Bogota'),
        'is_active' => $active,
        'status' => $active ? ($scheduled ? PlantReceptionSchedule::STATUS_SCHEDULED : PlantReceptionSchedule::STATUS_DRAFT) : PlantReceptionSchedule::STATUS_CANCELLED,
    ]);
}

/** @return array<string, mixed>|null */
function pctCard($test, User $user, string $key): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', $key);
}

test('spec 017 T023 US3-1 / SC-002: recepciones por registrar = DECLARED de las plantas propias en modo PLATFORM, igual que unload-receptions?status=DECLARED', function () {
    pctReception($this, $this->plant1, UnloadReception::STATUS_DECLARED);
    pctReception($this, $this->plant2, UnloadReception::STATUS_DECLARED);
    pctReception($this, $this->plant1, UnloadReception::STATUS_WEIGHED);
    pctReception($this, $this->plant1, UnloadReception::STATUS_OPEN);
    pctReception($this, $this->plant1, UnloadReception::STATUS_DECLARED, UnloadReception::MODE_EXTERNAL);
    pctReception($this, $this->otherPlant, UnloadReception::STATUS_DECLARED);

    $card = pctCard($this, $this->operations, 'receptions_to_register');
    $total = $this->actingAs($this->operations)->getJson('/api/admin/unload-receptions?status=DECLARED')->assertOk()->json('meta.total');

    expect($card)->toBe([
        'key' => 'receptions_to_register',
        'module' => 'OPERACIONES',
        'label' => 'Recepciones por registrar',
        'status' => 'ok',
        'count' => 2,
        'breakdown' => [],
        'href' => '/admin/unload-receptions?status=DECLARED',
    ])->and($total)->toBe(2)
        ->and(pctCard($this, $this->otherOperations, 'receptions_to_register')['count'])->toBe(1);
});

function pctCalendarTotal($test, User $user, Branch $plant): int
{
    $range = http_build_query([
        'status' => PlantReceptionSchedule::STATUS_SCHEDULED,
        'start_from' => Carbon::parse('2026-11-17 00:00', 'America/Bogota')->toIso8601String(),
        'start_to' => Carbon::parse('2026-11-18 00:00', 'America/Bogota')->toIso8601String(),
    ]);

    return $test->actingAs($user)->getJson("/api/admin/plant-reception-schedules?receiving_branch_id={$plant->id}&{$range}")->assertOk()->json('total');
}

test('spec 017 T024/T024a US3-2 / aclaraciones 16-17 / SC-002: citas de hoy = citas Programadas que se cruzan con hoy en Bogotá, con desglose por planta; suma del calendario por planta', function () {
    pctSchedule($this, $this->plant1, '2026-11-17 08:00', '2026-11-17 09:00');
    pctSchedule($this, $this->plant2, '2026-11-16 23:00', '2026-11-17 01:00', urStatus: 'RECEIVED');
    pctSchedule($this, $this->plant2, '2026-11-17 14:00', '2026-11-17 15:00');
    // No cuentan: Borrador (aclaración 17), otro día, cancelada, UR no aprobada, otra organización.
    pctSchedule($this, $this->plant1, '2026-11-17 22:00', '2026-11-18 02:00', scheduled: false);
    pctSchedule($this, $this->plant1, '2026-11-18 08:00', '2026-11-18 09:00');
    pctSchedule($this, $this->plant1, '2026-11-16 08:00', '2026-11-17 00:00');
    pctSchedule($this, $this->plant1, '2026-11-17 11:00', '2026-11-17 12:00', active: false);
    pctSchedule($this, $this->plant2, '2026-11-17 11:00', '2026-11-17 12:00', urStatus: 'SUBMITTED');
    pctSchedule($this, $this->otherPlant, '2026-11-17 11:00', '2026-11-17 12:00');

    $card = pctCard($this, $this->operations, 'receptions_today');
    $listed = pctCalendarTotal($this, $this->operations, $this->plant1) + pctCalendarTotal($this, $this->operations, $this->plant2);

    expect($card)->toBe([
        'key' => 'receptions_today',
        'module' => 'SERVICIOS',
        'label' => 'Citas de recepción de hoy',
        'status' => 'ok',
        'count' => 3,
        'breakdown' => [
            ['key' => (string) $this->plant1->id, 'label' => 'Planta A', 'count' => 1],
            ['key' => (string) $this->plant2->id, 'label' => 'Planta B', 'count' => 2],
        ],
        'href' => '/admin/unload-requests/agenda?date=2026-11-17&branch='.$this->plant1->id,
    ])->and($listed)->toBe(3)
        ->and(pctCard($this, $this->otherOperations, 'receptions_today')['count'])->toBe(1);
});

test('spec 017 T024a aclaración 16: el enlace abre la planta con citas hoy; sin citas, la primera planta', function () {
    expect(pctCard($this, $this->operations, 'receptions_today'))->toMatchArray([
        'count' => 0,
        'breakdown' => [],
        'href' => '/admin/unload-requests/agenda?date=2026-11-17&branch='.$this->plant1->id,
    ]);

    pctSchedule($this, $this->plant2, '2026-11-17 14:00', '2026-11-17 15:00');

    expect(pctCard($this, $this->operations, 'receptions_today')['href'])->toBe('/admin/unload-requests/agenda?date=2026-11-17&branch='.$this->plant2->id);
});

test('spec 017 T024 R3: la cita de hoy en la planta de otro no le cuenta al transportador (solo plantas propias); un Generador puro no recibe la tarjeta', function () {
    pctSchedule($this, $this->plant1, '2026-11-17 08:00', '2026-11-17 09:00');
    $generator = CollectionRouteScenario::organization('GENERATOR');
    $generator->enableAllSidebarModulesByDefault();

    expect(pctCard($this, actorWithSeededRoles(['ADMINISTRADOR'], $generator->id), 'receptions_today'))->toBeNull()
        ->and(pctCard($this, actorWithSeededRoles(['ADMINISTRADOR'], Organization::query()->where('is_platform_tenant', true)->value('id')), 'receptions_today'))->toBeNull();
});

test('spec 017 T034 hallazgo #6: el href de citas de hoy no repite las consultas del número', function () {
    pctSchedule($this, $this->plant2, '2026-11-17 14:00', '2026-11-17 15:00');
    $card = new \App\Services\HomeSummary\Cards\ReceptionsTodayCard;
    $user = $this->operations->fresh();
    $user->tenantOrganization;

    $card->measure($user, '2026-11-17');
    \Illuminate\Support\Facades\DB::flushQueryLog();
    \Illuminate\Support\Facades\DB::enableQueryLog();
    $href = $card->href($user, '2026-11-17');
    $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());
    \Illuminate\Support\Facades\DB::disableQueryLog();

    expect($href)->toBe('/admin/unload-requests/agenda?date=2026-11-17&branch='.$this->plant2->id)
        ->and($queries)->toBe(0);
});

/** Cita Programada de hoy en la planta de OTRA organización, para una UR donde `$carrier` es el transportador. */
function pctForeignSchedule($test, Branch $plant, Organization $carrier, string $urStatus = 'APPROVED', bool $scheduled = true): PlantReceptionSchedule
{
    $unloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $carrier->id,
        'carrier_organization_id' => $carrier->id,
        'receiving_branch_id' => $plant->id,
        'unload_request_status_id' => UnloadRequestStatus::query()->where('code', $urStatus)->value('id'),
    ]);
    $factory = PlantReceptionSchedule::factory();

    return ($scheduled ? $factory->scheduled() : $factory)->create([
        'tenant_organization_id' => $plant->organization_id,
        'unload_request_id' => $unloadRequest->id,
        'receiving_branch_id' => $plant->id,
        'scheduled_date' => '2026-11-17',
        'scheduled_start_at' => Carbon::parse('2026-11-17 13:00', 'America/Bogota'),
        'scheduled_end_at' => Carbon::parse('2026-11-17 14:00', 'America/Bogota'),
        'status' => $scheduled ? PlantReceptionSchedule::STATUS_SCHEDULED : PlantReceptionSchedule::STATUS_DRAFT,
    ]);
}

test('spec 017 T036a aclaración 23: cuenta también las citas Programadas de hoy en plantas de otros donde su organización transporta, con la planta ajena en el desglose y en el orden del selector del calendario', function () {
    $this->otherPlant->forceFill(['name' => 'Planta Ajena'])->save();
    pctSchedule($this, $this->plant2, '2026-11-17 14:00', '2026-11-17 15:00');
    pctForeignSchedule($this, $this->otherPlant, $this->plantOrganization);
    // Borrador ajeno: el lado que pide no lo ve (spec 010 FR-003).
    pctForeignSchedule($this, $this->otherPlant, $this->plantOrganization, scheduled: false);

    $branches = collect($this->actingAs($this->operations)->getJson('/api/admin/plant-reception-schedules/branches')->assertOk()->json('branches'));
    $card = pctCard($this, $this->operations, 'receptions_today');
    $listed = $branches->sum(fn (array $branch) => pctCalendarTotal($this, $this->operations, Branch::query()->findOrFail($branch['id'])));

    expect($card['count'])->toBe(2)->toBe($listed)
        ->and($card['breakdown'])->toBe([
            ['key' => (string) $this->plant2->id, 'label' => 'Planta B', 'count' => 1],
            ['key' => (string) $this->otherPlant->id, 'label' => 'Planta Ajena', 'count' => 1],
        ])
        // Cada planta del desglose la ofrece el selector del calendario, con el mismo nombre.
        ->and(collect($card['breakdown'])->every(fn (array $entry) => $branches->firstWhere('id', (int) $entry['key'])['name'] === $entry['label']))->toBeTrue()
        ->and($card['href'])->toBe('/admin/unload-requests/agenda?date=2026-11-17&branch='.$this->plant2->id);
});

test('spec 017 T036a aclaración 23: si solo hay citas en una planta ajena, el enlace abre esa planta', function () {
    pctForeignSchedule($this, $this->otherPlant, $this->plantOrganization);

    expect(pctCard($this, $this->operations, 'receptions_today'))->toMatchArray([
        'count' => 1,
        'href' => '/admin/unload-requests/agenda?date=2026-11-17&branch='.$this->otherPlant->id,
    ]);
});
