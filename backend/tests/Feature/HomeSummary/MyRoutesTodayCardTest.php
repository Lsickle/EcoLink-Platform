<?php

use App\Models\TransportRoute;
use App\Models\User;
use Database\Seeders\SidebarModuleSeeder;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 017 (T028, US5, FR-006, aclaración 12): "Mis recorridos de hoy" =
// recorridos de hoy en CONF/EJEC donde la ficha del usuario es el conductor o
// el auxiliar VIGENTE (sin tripulación pasada ni FIN). Con exactamente un
// recorrido En ruta hoy, enlaza a ese recorrido; si no, a Mis recorridos.
// El texto en cero ("Sin recorridos hoy") lo pone el frontend.

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-11-17 10:00', 'America/Bogota'));
    $this->s = CollectionRouteScenario::make($this);
    $this->seed(SidebarModuleSeeder::class);
    $this->s->gestor->enableAllSidebarModulesByDefault();
    $this->s->subgestor->enableAllSidebarModulesByDefault();
});

afterEach(fn () => Carbon::setTestNow());

function mrtRoute($test, string $status, array $overrides = []): TransportRoute
{
    return TransportRoute::factory()->trip($status)->create([
        'organization_id' => $test->s->gestor->id,
        'vehicle_id' => $test->s->vehicle->id,
        'transport_personnel_id' => $test->s->driver->id,
        'assistant_personnel_id' => null,
        'route_date' => '2026-11-17',
        ...$overrides,
    ]);
}

/** @return array<string, mixed>|null */
function mrtCard($test, User $user): ?array
{
    return collect($test->actingAs($user)->getJson('/api/admin/home-summary?refresh=1')->assertOk()->json('cards'))->firstWhere('key', 'my_routes_today');
}

test('spec 017 T028 / T037a aclaración 27: un recorrido En ruta hoy -> 1 en "De hoy" y enlace directo a ese recorrido', function () {
    $onRoute = mrtRoute($this, 'EJEC');
    mrtRoute($this, 'FIN', ['finished_at' => now()]);
    mrtRoute($this, 'BOR');

    expect(mrtCard($this, $this->s->driverUser))->toBe([
        'key' => 'my_routes_today',
        'module' => 'LOGISTICA',
        'label' => 'Mis recorridos',
        'status' => 'ok',
        'count' => 1,
        'breakdown' => [['key' => 'today', 'label' => 'De hoy', 'count' => 1]],
        'href' => '/admin/collection-routes/'.$onRoute->id,
    ]);
});

test('spec 017 T037a aclaración 27: suma los de hoy (Confirmado o En ruta) y los que siguen En ruta de días anteriores; un Confirmado viejo o un finalizado no cuentan', function () {
    mrtRoute($this, 'CONF');
    mrtRoute($this, 'CONF', ['transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => $this->s->driver->id]);
    $stuck = mrtRoute($this, 'EJEC', ['route_date' => '2026-11-15', 'vehicle_id' => $this->s->vehicleWithoutM3->id]);
    mrtRoute($this, 'CONF', ['route_date' => '2026-11-16']);
    mrtRoute($this, 'FIN', ['route_date' => '2026-11-16', 'finished_at' => now()]);
    mrtRoute($this, 'EJEC', ['route_date' => '2026-11-18']);

    $card = mrtCard($this, $this->s->driverUser);

    expect($card)->toMatchArray([
        'count' => 3,
        'breakdown' => [
            ['key' => 'today', 'label' => 'De hoy', 'count' => 2],
            ['key' => 'previous_in_progress', 'label' => 'En ruta de días anteriores', 'count' => 1],
        ],
        // Un solo En ruta (de cualquier día): enlace directo.
        'href' => '/admin/collection-routes/'.$stuck->id,
    ]);
});

test('spec 017 T037a aclaración 27 / SC-002: coincide con las filas de scope=assigned (vigentes; hoy en CONF/EJEC o En ruta de antes); con dos En ruta enlaza a Mis recorridos', function () {
    mrtRoute($this, 'CONF');
    mrtRoute($this, 'EJEC', ['vehicle_id' => $this->s->vehicleWithoutM3->id]);
    mrtRoute($this, 'EJEC', ['route_date' => '2026-11-14', 'vehicle_id' => $this->s->vehicleOutOfService->id]);
    // De otro conductor: no cuenta.
    mrtRoute($this, 'EJEC', ['transport_personnel_id' => $this->s->otherDriver->id]);

    $card = mrtCard($this, $this->s->driverUser);
    $listed = collect($this->actingAs($this->s->driverUser)->getJson('/api/admin/collection-routes?scope=assigned&per_page=50')->assertOk()->json('data'))
        ->filter(fn (array $route) => ! $route['read_only'] && (
            ($route['route_date'] === '2026-11-17' && in_array($route['status']['code'], ['CONF', 'EJEC'], true))
            || ($route['route_date'] < '2026-11-17' && $route['status']['code'] === 'EJEC')
        ));

    expect($card['count'])->toBe($listed->count())->toBe(3)
        ->and($card['href'])->toBe('/admin/my-routes');
});

test('spec 017 T028: tripulación pasada no cuenta (solo vigente); usuario sin ficha ligada -> 0; sin recorridos -> 0 con enlace a Mis recorridos', function () {
    // El conductor salió del recorrido: ya no es el conductor vigente.
    mrtRoute($this, 'EJEC', ['transport_personnel_id' => $this->s->otherDriver->id]);
    mrtRoute($this, 'EJEC', ['route_date' => '2026-11-15', 'transport_personnel_id' => $this->s->otherDriver->id]);

    expect(mrtCard($this, $this->s->driverUser))->toMatchArray(['status' => 'ok', 'count' => 0, 'breakdown' => [], 'href' => '/admin/my-routes']);

    $unlinked = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);
    expect(mrtCard($this, $unlinked))->toMatchArray(['count' => 0, 'href' => '/admin/my-routes']);
});

test('spec 017 T028 SC-003: los recorridos de otra organización no cuentan; Logística sin el permiso de tripulación no recibe la tarjeta', function () {
    TransportRoute::factory()->trip('EJEC')->create([
        'organization_id' => $this->s->subgestor->id, 'vehicle_id' => $this->s->subgestorVehicle->id,
        'transport_personnel_id' => $this->s->subgestorDriver->id, 'route_date' => '2026-11-17',
    ]);

    expect(mrtCard($this, $this->s->driverUser)['count'])->toBe(0)
        ->and(mrtCard($this, $this->s->subgestorDriverUser)['count'])->toBe(1)
        ->and(mrtCard($this, $this->s->gestorUser))->toBeNull();
});

test('spec 017 T034 hallazgo #6: el href de mis recorridos de hoy no repite las consultas del número', function () {
    $onRoute = mrtRoute($this, 'EJEC');
    $card = new \App\Services\HomeSummary\Cards\MyRoutesTodayCard;
    $user = $this->s->driverUser->fresh();

    $card->measure($user, '2026-11-17');
    \Illuminate\Support\Facades\DB::flushQueryLog();
    \Illuminate\Support\Facades\DB::enableQueryLog();
    $href = $card->href($user, '2026-11-17');
    $queries = count(\Illuminate\Support\Facades\DB::getQueryLog());
    \Illuminate\Support\Facades\DB::disableQueryLog();

    expect($href)->toBe('/admin/collection-routes/'.$onRoute->id)->and($queries)->toBe(0);
});
