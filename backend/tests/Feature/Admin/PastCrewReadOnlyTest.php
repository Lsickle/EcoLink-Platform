<?php

use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\User;
use App\Notifications\CrewAssignmentChangedNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ManifestLoadScenario;

// Spec 016 (T015, T016; aclaración 7, FR-012; research R7): el conductor o
// auxiliar que sale del recorrido conserva solo lectura de lo que ejecutó y
// de los manifiestos que firmó, con la ventana de 30 días de la 014.

function pcrReassign($test, User $actor, TransportRoute $route, array $payload): TestResponse
{
    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->fresh()->version, ...$payload,
    ]);
}

function pcrShow($test, User $actor, TransportRoute $route): TestResponse
{
    return $test->actingAs($actor)->getJson("/api/admin/collection-routes/{$route->id}");
}

/** @return array<int, bool> id => read_only, del listado "Mis recorridos". */
function pcrAssigned($test, User $actor): array
{
    return collect($test->actingAs($actor)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()->json('data'))
        ->mapWithKeys(fn (array $route) => [$route['id'] => $route['read_only']])->all();
}

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $this->route = $this->m->route;

    // El conductor A llega, recoge, firma en sitio y sale del punto A.
    $this->m->arrive($this->m->pickupA, $this->s->driverUser)->assertOk();
    $this->manifestA = $this->m->signBoth($this->m->collect($this->m->pickupA, 1.0, $this->s->driverUser));
    $this->m->depart($this->m->pickupA, null, $this->s->driverUser)->assertOk();

    // Cambio de conductor en plena ruta (decisión 3): entra B.
    pcrReassign($this, $this->s->gestorUser, $this->route, ['transport_personnel_id' => $this->s->otherDriver->id, 'reason' => 'Conductor enfermo'])->assertOk();

    // El conductor B recoge el punto B y genera su manifiesto.
    $this->m->arrive($this->m->pickupB, $this->s->otherDriverUser)->assertOk();
    $this->manifestB = $this->m->collect($this->m->pickupB, 1.0, $this->s->otherDriverUser);
});

test('aclaración 7: quien salió ve el recorrido en solo lectura con solo las paradas que ejecutó', function () {
    $response = pcrShow($this, $this->s->driverUser, $this->route)
        ->assertOk()
        ->assertJsonPath('collection_route.read_only', true);

    expect(collect($response->json('collection_route.stops'))->pluck('id')->all())->toBe([$this->m->pickupA->id]);

    // La tripulación vigente lo ve completo y sin solo lectura.
    $current = pcrShow($this, $this->s->otherDriverUser, $this->route)
        ->assertOk()
        ->assertJsonPath('collection_route.read_only', false);
    expect(collect($current->json('collection_route.stops'))->pluck('id')->all())
        ->toBe([$this->m->pickupA->id, $this->m->pickupB->id, $this->m->unload->id]);
});

test('aclaración 7: quien salió no ejecuta ni firma (403)', function () {
    $this->m->depart($this->m->pickupB, null, $this->s->driverUser)->assertForbidden();
    $this->actingAs($this->s->driverUser)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$this->m->unload->id}/arrive", ['expected_version' => $this->route->fresh()->version])->assertForbidden();
    $this->m->signAsRepresentative($this->manifestB, $this->s->driverUser)->assertForbidden();
    $this->m->signAsDriver($this->manifestB, $this->s->driverUser)->assertForbidden();
});

test('aclaración 7: quien salió ve los manifiestos que firmó, no los de otros', function () {
    $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifestA->id}")->assertOk();
    $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifestA->id}/pdf")->assertOk();
    $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifestB->id}")->assertForbidden();

    $ids = collect($this->actingAs($this->s->driverUser)->getJson('/api/admin/manifest-loads')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toContain($this->manifestA->id)->not->toContain($this->manifestB->id);

    // El que entró ve los dos (tripulación vigente, spec 014).
    $ids = collect($this->actingAs($this->s->otherDriverUser)->getJson('/api/admin/manifest-loads')->assertOk()->json('data'))->pluck('id')->all();
    expect($ids)->toContain($this->manifestA->id)->toContain($this->manifestB->id);
});

test('aclaración 7: "Mis recorridos" incluye el recorrido en solo lectura para quien salió', function () {
    expect(pcrAssigned($this, $this->s->driverUser))->toHaveKey($this->route->id)
        ->and(pcrAssigned($this, $this->s->driverUser)[$this->route->id])->toBeTrue()
        ->and(pcrAssigned($this, $this->s->otherDriverUser)[$this->route->id])->toBeFalse();
});

// Spec 016 (aclaración 27): quien salió solo conserva el recorrido si tiene
// algo propio en él -- una parada ejecutada (marca vigente o `executed_by`),
// una firma en un manifiesto de cargue o un MDE, o una recepción en la que
// participó --. Aparecer en un tramo no basta.
test('aclaración 27: el que solo aparece en un tramo anterior, sin nada propio, recibe 403 y no lo ve en "Mis recorridos"', function () {
    pcrReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => 'Auxiliar reasignado'])->assertOk();

    pcrShow($this, $this->s->assistantUser, $this->route)->assertForbidden();
    expect(pcrAssigned($this, $this->s->assistantUser))->not->toHaveKey($this->route->id);
});

test('aclaración 27: el que salió conserva el recorrido en solo lectura si tiene algo propio en él', function (string $evidence) {
    $assistant = $this->s->assistantUser;

    match ($evidence) {
        'marca vigente' => DB::table('transport_route_checkpoints')->insert([
            'uuid' => (string) Str::uuid(), 'tenant_organization_id' => $this->route->organization_id, 'transport_route_id' => $this->route->id,
            'transport_route_stop_id' => $this->m->unload->id, 'checkpoint_type' => 'ARRIVAL', 'recorded_at' => now(), 'recorded_by' => $assistant->id,
        ]),
        'parada ejecutada' => DB::table('transport_route_stops')->where('id', $this->m->pickupA->id)->update(['executed_by' => $assistant->id]),
        'firma en un manifiesto de cargue' => (function () use ($assistant) {
            $this->m->signAsRepresentative($this->manifestB, $this->s->otherDriverUser)->assertOk();
            $this->m->signAsDriver($this->manifestB, $assistant)->assertOk();
        })(),
    };

    pcrReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => 'Auxiliar reasignado'])->assertOk();

    pcrShow($this, $assistant, $this->route)->assertOk()->assertJsonPath('collection_route.read_only', true);
    expect(pcrAssigned($this, $assistant))->toHaveKey($this->route->id);
})->with(['marca vigente', 'parada ejecutada', 'firma en un manifiesto de cargue']);

test('aclaración 27: una marca anulada no cuenta como algo propio', function () {
    DB::table('transport_route_checkpoints')->insert([
        'uuid' => (string) Str::uuid(), 'tenant_organization_id' => $this->route->organization_id, 'transport_route_id' => $this->route->id,
        'transport_route_stop_id' => $this->m->unload->id, 'checkpoint_type' => 'ARRIVAL', 'recorded_at' => now(), 'recorded_by' => $this->s->assistantUser->id,
        'voided_at' => now(), 'voided_by' => $this->s->gestorUser->id, 'void_reason' => 'Marca registrada por error.',
    ]);
    pcrReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => 'Auxiliar reasignado'])->assertOk();

    pcrShow($this, $this->s->assistantUser, $this->route)->assertForbidden();
});

test('aclaración 7 / aclaración 27 de la 014: pasada la ventana de 30 días, 403 y fuera del listado', function () {
    $this->route->fresh()->forceFill([
        'transport_status_id' => TransportStatus::query()->where('code', 'FIN')->value('id'),
        'finished_at' => now()->subDays(31),
    ])->save();

    pcrShow($this, $this->s->driverUser, $this->route)->assertForbidden();
    $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifestA->id}")->assertForbidden();
    expect(pcrAssigned($this, $this->s->driverUser))->not->toHaveKey($this->route->id);

    // Dentro de la ventana, en FIN, sí.
    $this->route->fresh()->forceFill(['finished_at' => now()->subDays(29)])->save();
    pcrShow($this, $this->s->driverUser, $this->route)->assertOk()->assertJsonPath('collection_route.read_only', true);
    $this->actingAs($this->s->driverUser)->getJson("/api/admin/manifest-loads/{$this->manifestA->id}")->assertOk();
});

test('R7: un recorrido CANC no se le muestra a quien salió', function () {
    $this->route->fresh()->forceFill(['transport_status_id' => TransportStatus::query()->where('code', 'CANC')->value('id')])->save();

    pcrShow($this, $this->s->driverUser, $this->route)->assertForbidden();
});

test('R7: el listado no hace una consulta por recorrido (sin N+1)', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        pcrAssigned($this, $this->s->driverUser);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    $one = $count();
    $before = count(pcrAssigned($this, $this->s->driverUser));

    // Otros dos recorridos de los que A salió (copias con su tramo y una
    // marca suya: aclaración 27, sin algo propio no se listan).
    foreach (range(1, 2) as $ignored) {
        $copy = $this->route->replicate(['uuid', 'route_code']);
        $copy->route_code = 'R-'.uniqid();
        $copy->save();
        DB::table('transport_route_segments')->insert([
            'tenant_organization_id' => $copy->organization_id, 'transport_route_id' => $copy->id, 'sequence' => 1, 'kind' => 'START',
            'vehicle_id' => $copy->vehicle_id, 'transport_personnel_id' => $this->s->driver->id, 'started_at' => now(), 'recorded_by' => $this->s->gestorUser->id,
        ]);
        DB::table('transport_route_checkpoints')->insert([
            'uuid' => (string) Str::uuid(), 'tenant_organization_id' => $copy->organization_id, 'transport_route_id' => $copy->id,
            'transport_route_stop_id' => null, 'checkpoint_type' => 'DEPARTURE', 'recorded_at' => now(), 'recorded_by' => $this->s->driverUser->id,
        ]);
    }

    expect(pcrAssigned($this, $this->s->driverUser))->toHaveCount($before + 2)
        ->and($count())->toBe($one);
});

// Spec 016 (marca explícita de vista, contracts "Cambios en respuestas
// existentes"): `view` distingue la vista completa, la del Gestor de la
// cadena y la de quien salió, sin deducirlo de `version`.
describe('marca explícita de vista (`view`)', function () {
    test('detalle: quien salió recibe view=past_crew; la tripulación vigente y Logística, view=full', function () {
        pcrShow($this, $this->s->driverUser, $this->route)->assertOk()
            ->assertJsonPath('collection_route.view', 'past_crew')
            ->assertJsonPath('collection_route.read_only', true);
        pcrShow($this, $this->s->otherDriverUser, $this->route)->assertOk()
            ->assertJsonPath('collection_route.view', 'full')
            ->assertJsonPath('collection_route.read_only', false);
        pcrShow($this, $this->s->gestorUser, $this->route)->assertOk()
            ->assertJsonPath('collection_route.view', 'full');
    });

    test('"Mis recorridos" (scope=assigned): view=past_crew para quien salió, view=full para la tripulación vigente', function () {
        $view = fn (User $user) => collect($this->actingAs($user)->getJson('/api/admin/collection-routes?scope=assigned')->assertOk()->json('data'))
            ->firstWhere('id', $this->route->id)['view'] ?? null;

        expect($view($this->s->driverUser))->toBe('past_crew')
            ->and($view($this->s->otherDriverUser))->toBe('full');
    });

    test('Gestor de la cadena: view=chain en el detalle y en el listado; su propio recorrido, view=full', function () {
        $subgestorRoute = $this->s->createRoute($this, $this->s->subgestorUser, $this->s->subgestorRoutePayload([
            $this->s->pickupPayload($this->s->requestC),
            $this->s->unloadPayload($this->s->plant1),
        ]));
        $this->s->confirmRoute($this, $this->s->subgestorUser, $subgestorRoute);

        $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$subgestorRoute->id}")->assertOk()
            ->assertJsonPath('collection_route.view', 'chain')
            ->assertJsonPath('collection_route.read_only', true);

        $views = collect($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes?per_page=50')->assertOk()->json('data'))
            ->mapWithKeys(fn (array $route) => [$route['id'] => $route['view'] ?? null]);
        expect($views[$subgestorRoute->id])->toBe('chain')
            ->and($views[$this->route->id])->toBe('full');
    });
});

test('spec 016 (R4): a quien salió del recorrido, `transferable` va en false', function () {
    $stops = pcrShow($this, $this->s->driverUser, $this->route)->assertOk()->json('collection_route.stops');

    expect($stops)->not->toBeEmpty()
        ->and(collect($stops)->pluck('transferable')->unique()->all())->toBe([false]);
});

describe('`manifest_load.can_view` por parada (ajuste de la prueba en navegador)', function () {
    $manifests = fn ($test, User $actor, TransportRoute $route) => collect(pcrShow($test, $actor, $route)->assertOk()->json('collection_route.stops'))
        ->filter(fn (array $stop) => ($stop['manifest_load'] ?? null) !== null)
        ->mapWithKeys(fn (array $stop) => [$stop['manifest_load']['id'] => $stop['manifest_load']['can_view']])->all();

    test('past_crew: true en el manifiesto que firmó', function () use ($manifests) {
        expect($manifests($this, $this->s->driverUser, $this->route))->toBe([$this->manifestA->id => true]);
    });

    test('past_crew: false en el manifiesto de una parada suya que no firmó (ManifestLoadPolicy::view)', function () use ($manifests) {
        DB::table('transport_route_stops')->where('id', $this->m->pickupA->id)->update(['executed_by' => $this->s->assistantUser->id]);
        pcrReassign($this, $this->s->gestorUser, $this->route, ['assistant_personnel_id' => null, 'reason' => 'Auxiliar reasignado'])->assertOk();

        expect($manifests($this, $this->s->assistantUser, $this->route))->toBe([$this->manifestA->id => false]);
        $this->actingAs($this->s->assistantUser)->getJson("/api/admin/manifest-loads/{$this->manifestA->id}")->assertForbidden();
    });

    test('vista full: siempre true', function () use ($manifests) {
        expect($manifests($this, $this->s->otherDriverUser, $this->route))->toBe([$this->manifestA->id => true, $this->manifestB->id => true])
            ->and($manifests($this, $this->s->gestorUser, $this->route))->toBe([$this->manifestA->id => true, $this->manifestB->id => true]);
    });
});

test('aclaración 27 (ajuste del correo LEFT): quien salió y conserva acceso recibe keeps_read_only=true', function () {
    Notification::assertSentTo($this->s->driverUser, CrewAssignmentChangedNotification::class, fn (CrewAssignmentChangedNotification $notification) => $notification->direction === CrewAssignmentChangedNotification::LEFT
        && $notification->details['keeps_read_only'] === true);
});

