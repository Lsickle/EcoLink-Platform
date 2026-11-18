<?php

use App\Models\TransportRoute;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T010, US1 escenario 1, FR-006, SC-002, SC-003): tarjeta
// "Recorridos de hoy" = recorridos del tablero de hoy en BOR/CONF/EJEC, con
// desglose por estado; enlaza al Planificador en la fecha de hoy.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00', 'America/Bogota'));
    $this->s = CollectionRouteScenario::make($this, crewAccounts: false);
    $this->seed(SidebarModuleSeeder::class);
    $this->s->gestor->enableAllSidebarModulesByDefault();
    $this->s->subgestor->enableAllSidebarModulesByDefault();
    $this->today = '2026-11-17';
});

afterEach(fn () => Carbon::setTestNow());

function rtcRoute($test, string $status, ?string $date = null, ?int $organizationId = null, ?Vehicle $vehicle = null): TransportRoute
{
    $organizationId ??= $test->s->gestor->id;

    return TransportRoute::factory()->trip($status)->create([
        'organization_id' => $organizationId,
        'vehicle_id' => ($vehicle ?? ($organizationId === $test->s->gestor->id ? $test->s->vehicle : $test->s->subgestorVehicle))->id,
        'route_date' => $date ?? $test->today,
    ]);
}

/** @return array<string, mixed>|null */
function rtcCard($test, User $user): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'routes_today');
}

test('spec 017 T010 US1-1: cuenta los recorridos de hoy en Borrador, Confirmado y En ruta con desglose; sin cancelados, finalizados ni de otro día', function () {
    rtcRoute($this, 'BOR');
    rtcRoute($this, 'CONF');
    rtcRoute($this, 'CONF', vehicle: $this->s->vehicleWithoutM3);
    rtcRoute($this, 'EJEC');
    rtcRoute($this, 'FIN');
    rtcRoute($this, 'CANC');
    rtcRoute($this, 'CONF', '2026-11-18');
    rtcRoute($this, 'CONF', '2026-11-16');

    expect(rtcCard($this, $this->s->gestorUser))->toBe([
        'key' => 'routes_today',
        'module' => 'LOGISTICA',
        'label' => 'Recorridos de hoy',
        'status' => 'ok',
        'count' => 4,
        'breakdown' => [
            ['key' => 'BOR', 'label' => 'Borradores', 'count' => 1],
            ['key' => 'CONF', 'label' => 'Confirmados', 'count' => 2],
            ['key' => 'EJEC', 'label' => 'En ruta', 'count' => 1],
        ],
        'href' => '/admin/collection-routes?date=2026-11-17',
    ]);
});

test('spec 017 T010 SC-003 / US1-4: los recorridos de hoy de otra organización no cuentan; el desglose omite los estados en cero', function () {
    rtcRoute($this, 'CONF', organizationId: $this->s->subgestor->id);
    rtcRoute($this, 'EJEC', organizationId: $this->s->subgestor->id);
    rtcRoute($this, 'CONF');

    expect(rtcCard($this, $this->s->gestorUser))->toMatchArray([
        'count' => 1,
        'breakdown' => [['key' => 'CONF', 'label' => 'Confirmados', 'count' => 1]],
    ])->and(rtcCard($this, $this->s->subgestorUser)['count'])->toBe(2);
});

test('spec 017 T010 FR-008: sin recorridos hoy la tarjeta aparece en cero', function () {
    expect(rtcCard($this, $this->s->gestorUser))->toMatchArray(['status' => 'ok', 'count' => 0, 'breakdown' => []]);
});

test('spec 017 T010 SC-002: el número coincide con los recorridos BOR/CONF/EJEC del tablero agrupado de hoy', function () {
    rtcRoute($this, 'BOR');
    rtcRoute($this, 'CONF', vehicle: $this->s->vehicleOutOfService);
    rtcRoute($this, 'EJEC');
    rtcRoute($this, 'FIN');
    rtcRoute($this, 'EJEC', organizationId: $this->s->subgestor->id);

    $card = rtcCard($this, $this->s->gestorUser);
    $board = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/board?date='.$this->today)->assertOk();
    $boardRoutes = collect($board->json('vehicles'))->flatMap(fn (array $vehicle) => $vehicle['routes'])
        ->filter(fn (array $route) => in_array($route['status']['code'], ['BOR', 'CONF', 'EJEC'], true));

    expect($card['count'])->toBe($boardRoutes->count())->toBe(3)
        ->and($card['href'])->toBe('/admin/collection-routes?date='.$this->today);
});

test('spec 017 T010 aclaración 1: el personal de EcoLink no recibe la tarjeta aunque tenga el permiso', function () {
    rtcRoute($this, 'CONF');

    expect(rtcCard($this, $this->s->staffUser()))->toBeNull();
});
