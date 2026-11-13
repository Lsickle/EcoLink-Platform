<?php

use App\Models\Role;
use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\User;
use App\Models\UserRole;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (revisión de código, hallazgos 3 y 5; FR-021, aclaraciones 22 y
// 27): "Mis recorridos" es un alcance explícito `scope=assigned` en
// `GET /collection-routes`, para cualquier usuario con
// `transport_routes.read_assigned` -- también el que además es LOGÍSTICA o
// ADMINISTRADOR. Sin `scope`, el listado no cambia.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->day = 2;
});

/** Recorrido solo con descargue (sin consumir solicitudes), con tripulación y estado forzados. */
function arsRoute($test, string $status, ?int $driverId, ?int $assistantId = null, ?int $departureDay = null, ?int $finishedDaysAgo = null): TransportRoute
{
    $day = $departureDay ?? $test->day++;
    $route = $test->s->createRoute($test, $test->s->gestorUser, $test->s->routePayload([
        $test->s->unloadPayload($test->s->plant2),
    ], ['transport_personnel_id' => $driverId, 'assistant_personnel_id' => $assistantId, 'departure_at' => now()->addDays($day)->setTime(12, 0)->toIso8601ZuluString()]));

    $route->forceFill([
        'transport_status_id' => TransportStatus::query()->where('code', $status)->value('id'),
        ...($status === 'FIN' ? ['finished_at' => now()->subDays($finishedDaysAgo ?? 1)] : []),
    ])->save();

    return $route->fresh();
}

/**
 * LOGÍSTICA (o ADMINISTRADOR) + CONDUCTOR_AUXILIAR: la cuenta del conductor
 * del escenario (misma persona, ligada) con el rol de gestión además. Sin
 * `$linked`, una cuenta nueva con los dos roles y sin ficha.
 */
function arsMixedUser($test, string $managerRole = 'LOGÍSTICA', bool $linked = true): User
{
    if (! $linked) {
        return actorWithSeededRoles([$managerRole, 'CONDUCTOR_AUXILIAR'], $test->s->gestor->id);
    }

    $user = $test->s->driverUser;
    $roleId = Role::query()->where('code', $managerRole)->value('id');

    if (! $user->roles()->whereKey($roleId)->exists()) {
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => $roleId, 'is_active' => true]);
    }

    return $user->fresh();
}

function arsIds($response): array
{
    return collect($response->json('data'))->pluck('id')->all();
}

test('hallazgo 3: LOGÍSTICA + Conductor/Auxiliar con scope=assigned ve solo los recorridos de su ficha; sin scope, toda la organización', function (string $managerRole) {
    $assigned = arsRoute($this, 'CONF', $this->s->driver->id);
    $asAssistant = arsRoute($this, 'CONF', $this->s->otherDriver->id, $this->s->driver->id);
    $others = arsRoute($this, 'CONF', $this->s->otherDriver->id);
    $user = arsMixedUser($this, $managerRole);

    $response = $this->actingAs($user)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()
        ->assertJsonPath('meta.unlinked', false);

    expect(arsIds($response))->toEqualCanonicalizing([$assigned->id, $asAssistant->id]);

    $all = arsIds($this->actingAs($user)->getJson('/api/admin/collection-routes')->assertOk()->assertJsonMissingPath('meta.unlinked'));
    expect($all)->toContain($others->id, $assigned->id, $asAssistant->id);
})->with(['LOGÍSTICA', 'ADMINISTRADOR']);

test('hallazgo 3: scope=assigned aplica estados CONF/EJEC/FIN y la ventana de 30 días (aclaraciones 22 y 27)', function () {
    $visible = [
        arsRoute($this, 'CONF', $this->s->driver->id),
        arsRoute($this, 'EJEC', $this->s->driver->id),
        arsRoute($this, 'FIN', $this->s->driver->id, finishedDaysAgo: 5),
    ];
    arsRoute($this, 'BOR', $this->s->driver->id);
    arsRoute($this, 'CANC', $this->s->driver->id);
    arsRoute($this, 'FIN', $this->s->driver->id, finishedDaysAgo: 40);

    $ids = arsIds($this->actingAs(arsMixedUser($this))->getJson('/api/admin/collection-routes?scope=assigned')->assertOk());

    expect($ids)->toEqualCanonicalizing(collect($visible)->pluck('id')->all());
});

test('hallazgo 5: scope=assigned ordena en el servidor -- EJEC, luego CONF por salida ascendente, luego FIN del más reciente al más viejo', function () {
    $conf2 = arsRoute($this, 'CONF', $this->s->driver->id, $this->s->assistant->id, departureDay: 9);
    $fin1 = arsRoute($this, 'FIN', $this->s->driver->id, $this->s->assistant->id, departureDay: 3, finishedDaysAgo: 10);
    $conf1 = arsRoute($this, 'CONF', $this->s->driver->id, $this->s->assistant->id, departureDay: 5);
    $ejec = arsRoute($this, 'EJEC', $this->s->driver->id, $this->s->assistant->id, departureDay: 7);
    $fin2 = arsRoute($this, 'FIN', $this->s->driver->id, $this->s->assistant->id, departureDay: 4, finishedDaysAgo: 2);

    $expected = [$ejec->id, $conf1->id, $conf2->id, $fin2->id, $fin1->id];

    expect(arsIds($this->actingAs(arsMixedUser($this))->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()))->toBe($expected)
        // El Conductor/Auxiliar puro obtiene el mismo orden con scope=assigned.
        ->and(arsIds($this->actingAs($this->s->assistantUser)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()))->toBe($expected);

    // Paginado como hoy: el orden se mantiene entre páginas.
    $page2 = $this->actingAs(arsMixedUser($this))->getJson('/api/admin/collection-routes?scope=assigned&per_page=2&page=2')->assertOk()
        ->assertJsonPath('meta.current_page', 2)->assertJsonPath('meta.last_page', 3)->assertJsonPath('meta.total', 5);
    expect(arsIds($page2))->toBe([$conf2->id, $fin2->id]);
});

test('hallazgo 3: scope=assigned sin ficha ligada -> lista vacía con meta.unlinked', function () {
    arsRoute($this, 'CONF', $this->s->driver->id);

    $this->actingAs(arsMixedUser($this, linked: false))->getJson('/api/admin/collection-routes?scope=assigned')
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.unlinked', true)->assertJsonPath('meta.total', 0);
});

test('hallazgo 3: scope=assigned sin transport_routes.read_assigned -> 403 (aunque tenga transport_schedules.read)', function () {
    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes?scope=assigned')->assertForbidden();
});

test('hallazgo 3: un valor de scope desconocido -> 422', function () {
    $this->actingAs(arsMixedUser($this))->getJson('/api/admin/collection-routes?scope=all')
        ->assertUnprocessable()->assertJsonValidationErrors('scope');
});
