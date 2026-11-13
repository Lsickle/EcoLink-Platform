<?php

use App\Models\Role;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportStatus;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
use Carbon\CarbonInterface;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (US3, T032, FR-021, FR-023, SC-005, research R7): el usuario
// Conductor/Auxiliar solo ve los recorridos donde su ficha ligada es el
// conductor o el auxiliar; nada de planificación.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    // Recorrido asignado: conductor = driver, auxiliar = assistant.
    $this->assigned = $this->s->confirmRoute($this, $this->s->gestorUser, $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ])));
    // Recorrido de la misma organización, sin la ficha del conductor.
    $this->unassigned = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ], ['transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => null, 'departure_at' => now()->addDays(2)->setTime(12, 0)->toIso8601ZuluString()]));

    $this->conductor = casLinked($this->s->driver);
    $this->auxiliar = casLinked($this->s->assistant);
});

/** Spec 014 (T066): la cuenta que el escenario ya ligó a la ficha (misma persona). */
function casLinked(TransportPersonnel $personnel): User
{
    return $personnel->fresh()->user ?? CollectionRouteScenario::crewAccount($personnel);
}

function casForceStatus(TransportRoute $route, string $code, ?CarbonInterface $finishedAt = null): TransportRoute
{
    // T049b / aclaración 27: un Finalizado lleva su `finished_at` (la ventana de 30 días se cuenta desde ahí).
    $route->forceFill([
        'transport_status_id' => TransportStatus::query()->where('code', $code)->value('id'),
        ...($code === 'FIN' ? ['finished_at' => $finishedAt ?? now()] : []),
    ])->save();

    return $route->fresh();
}

function casIds($response): array
{
    return collect($response->json('data'))->pluck('id')->all();
}

test('FR-021: GET /collection-routes solo trae los recorridos donde la ficha es conductor o auxiliar', function () {
    $assistantOnly = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->unloadPayload($this->s->plant2),
    ], ['transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => $this->s->driver->id, 'departure_at' => now()->addDays(3)->setTime(12, 0)->toIso8601ZuluString()]));
    // T038a: un Borrador no se lista; sin recolecciones no se confirma por API,
    // así que se fuerza a Finalizado (visible y distinto del filtro CONF).
    casForceStatus($assistantOnly, 'FIN');

    $response = $this->actingAs($this->conductor)->getJson('/api/admin/collection-routes')->assertOk();
    expect(casIds($response))->toEqualCanonicalizing([$this->assigned->id, $assistantOnly->id])
        ->and($response->json('meta.unlinked'))->toBeFalse()
        ->and($response->json('meta.total'))->toBe(2);

    expect(casIds($this->actingAs($this->auxiliar)->getJson('/api/admin/collection-routes')->assertOk()))->toBe([$this->assigned->id]);

    // Los filtros se siguen aplicando dentro de lo asignado.
    expect(casIds($this->actingAs($this->conductor)->getJson('/api/admin/collection-routes?status=CONF')->assertOk()))->toBe([$this->assigned->id]);
});

test('FR-020: sin ficha ligada -> lista vacía con meta.unlinked', function () {
    $unlinked = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);

    $this->actingAs($unlinked)->getJson('/api/admin/collection-routes')
        ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.unlinked', true)->assertJsonPath('meta.total', 0);
});

test('Logística sigue viendo todos los recorridos de su organización, sin meta.unlinked', function () {
    $response = $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes')->assertOk();

    expect(casIds($response))->toEqualCanonicalizing([$this->assigned->id, $this->unassigned->id])
        ->and($response->json('meta'))->not->toHaveKey('unlinked');
});

test('FR-021: GET /collection-routes/{id} del recorrido asignado -> 200 (conductor y auxiliar); de otro de la misma organización -> 403', function () {
    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$this->assigned->id}")
        ->assertOk()->assertJsonPath('collection_route.id', $this->assigned->id);
    $this->actingAs($this->auxiliar)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertOk();

    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$this->unassigned->id}")->assertForbidden();
    $this->actingAs($this->auxiliar)->getJson("/api/admin/collection-routes/{$this->unassigned->id}")->assertForbidden();
});

test('FR-022: board, pending-items, resources, unload-branches y el mapa de pendientes -> 403', function (string $uri) {
    $this->actingAs($this->conductor)->getJson($uri)->assertForbidden();
})->with([
    '/api/admin/collection-routes/board',
    '/api/admin/collection-routes/pending-items',
    '/api/admin/collection-routes/pending-items/map',
    '/api/admin/collection-routes/resources',
    '/api/admin/collection-routes/unload-branches',
]);

test('FR-022: crear, editar, confirmar, cancelar, km, sugerir orden, corregir cantidades, emitir manifiesto y anular marcas -> 403 en su propio recorrido', function () {
    $route = $this->assigned;
    $stop = $route->stops()->orderBy('stop_sequence')->first();
    $version = ['expected_version' => $route->fresh()->version];

    $this->actingAs($this->conductor)->postJson('/api/admin/collection-routes', $this->s->routePayload())->assertForbidden();
    $this->actingAs($this->conductor)->putJson("/api/admin/collection-routes/{$route->id}", [...$this->s->routePayload(), ...$version])->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$this->unassigned->id}/confirm", ['expected_version' => $this->unassigned->fresh()->version])->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/confirm", $version)->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/cancel", [...$version, 'reason' => 'x'])->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/km", $version)->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/suggest-order", $version)->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/correct-quantities", [...$version, 'reason' => 'x', 'items' => [['transport_schedule_item_id' => 1, 'actual_quantity' => 1]]])->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/issue-manifest", $version)->assertForbidden();

    // Anular la salida del inicio (registrada por Logística) -> 403.
    $this->s->depart($this, $this->s->gestorUser, $route)->assertOk();
    $checkpointId = $route->checkpoints()->value('id');
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/checkpoints/{$checkpointId}/void", ['expected_version' => $route->fresh()->version, 'reason' => 'Por error'])->assertForbidden();

    $policy = new CollectionRoutePolicy;
    expect($policy->voidCheckpoint($this->conductor, $route))->toBeFalse()
        ->and($policy->manage($this->conductor, $route))->toBeFalse();
});

test('FR-021: cambiar el conductor del recorrido Confirmado quita el acceso', function () {
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/collection-routes/{$this->assigned->id}", [
        ...$this->s->routePayload([
            $this->s->pickupPayload($this->s->requestA),
            $this->s->unloadPayload($this->s->plant1),
        ], ['transport_personnel_id' => $this->s->otherDriver->id]),
        'expected_version' => $this->assigned->fresh()->version,
    ])->assertOk();

    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertForbidden();
    $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$this->assigned->id}/start", ['expected_version' => $this->assigned->fresh()->version])->assertForbidden();
    expect(casIds($this->actingAs($this->conductor)->getJson('/api/admin/collection-routes')->assertOk()))->toBe([]);

    // El auxiliar sigue asignado.
    $this->actingAs($this->auxiliar)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertOk();
});

test('ficha inactiva o borrada no da acceso', function () {
    $this->s->driver->forceFill(['is_active' => false])->save();

    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertForbidden();
    $this->actingAs($this->conductor)->getJson('/api/admin/collection-routes')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.unlinked', true);

    $this->s->assistant->delete();
    $this->actingAs($this->auxiliar)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertForbidden();
});

test('rol revocado (permiso ausente) no da acceso aunque la ficha siga ligada', function () {
    $this->conductor->roles()->updateExistingPivot(Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->value('id'), ['is_active' => false]);

    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertForbidden();
});

test('FR-023: otra organización -> 403 aunque la ficha del usuario coincida por id', function () {
    // Conductor del Subgestor: su ficha no es del Gestor.
    $foreign = casLinked($this->s->subgestorDriver);

    $this->actingAs($foreign)->getJson("/api/admin/collection-routes/{$this->assigned->id}")->assertForbidden();
    expect(casIds($this->actingAs($foreign)->getJson('/api/admin/collection-routes')->assertOk()))->toBe([]);

    // Usuario de otra organización ligado (a mano) a una ficha del Gestor.
    $smuggled = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->subgestor->id);
    $this->s->otherDriver->forceFill(['user_id' => $smuggled->id])->save();
    $route = TransportRoute::query()->findOrFail($this->unassigned->id);

    expect(CollectionRoutePolicy::isAssignedTo($smuggled, $route))->toBeFalse();
    $this->actingAs($smuggled)->getJson("/api/admin/collection-routes/{$route->id}")->assertForbidden();
    expect(casIds($this->actingAs($smuggled)->getJson('/api/admin/collection-routes')->assertOk()))->toBe([]);
});

test('isAssignedTo: conductor y auxiliar sí; no asignado no', function () {
    expect(CollectionRoutePolicy::isAssignedTo($this->conductor, $this->assigned))->toBeTrue()
        ->and(CollectionRoutePolicy::isAssignedTo($this->auxiliar, $this->assigned))->toBeTrue()
        ->and(CollectionRoutePolicy::isAssignedTo($this->conductor, $this->unassigned))->toBeFalse()
        ->and(CollectionRoutePolicy::isAssignedTo($this->s->gestorUser, $this->assigned))->toBeFalse();
});

/**
 * T038a / aclaración 22: el Conductor/Auxiliar ve y ejecuta sus recorridos
 * solo en Confirmado, En ruta o Finalizado. BOR y CANC se alcanzan por API
 * (crear sin confirmar; cancelar el Confirmado); FIN se fuerza porque llegar
 * ahí exige ejecutar el recorrido entero (cubierto en otros tests).
 */
dataset('cas_route_states', [
    'BOR' => [fn ($test) => $test->s->createRoute($test, $test->s->gestorUser, $test->s->routePayload([
        $test->s->unloadPayload($test->s->plant2),
    ], ['departure_at' => now()->addDays(4)->setTime(12, 0)->toIso8601ZuluString()])), false],
    'CONF' => [fn ($test) => $test->assigned, true],
    'EJEC' => [function ($test) {
        $test->s->depart($test, $test->s->gestorUser, $test->assigned)->assertOk();

        return $test->assigned->fresh();
    }, true],
    'FIN' => [fn ($test) => casForceStatus($test->assigned, 'FIN'), true],
    'CANC' => [function ($test) {
        $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$test->assigned->id}/cancel", [
            'expected_version' => $test->assigned->fresh()->version, 'reason' => 'Se reprograma.',
        ])->assertOk();

        return $test->assigned->fresh();
    }, false],
]);

test('T038a / aclaración 22: el Conductor/Auxiliar ve su recorrido solo en CONF, EJEC o FIN (show y listado)', function (Closure $arrange, bool $visible) {
    $route = $arrange($this);
    expect(CollectionRoutePolicy::isAssignedTo($this->conductor, $route))->toBe($visible);

    foreach ([$this->conductor, $this->auxiliar] as $actor) {
        if ($actor === $this->auxiliar && $route->assistant_personnel_id !== $this->s->assistant->id) {
            continue;
        }

        $show = $this->actingAs($actor)->getJson("/api/admin/collection-routes/{$route->id}");
        $visible ? $show->assertOk() : $show->assertForbidden();

        $listed = casIds($this->actingAs($actor)->getJson('/api/admin/collection-routes')->assertOk());
        $visible ? expect($listed)->toContain($route->id) : expect($listed)->not->toContain($route->id);
    }

    // El filtro por estado tampoco los trae.
    $filtered = casIds($this->actingAs($this->conductor)->getJson('/api/admin/collection-routes?status='.$route->statusCode())->assertOk());
    $visible ? expect($filtered)->toContain($route->id) : expect($filtered)->toBe([]);
})->with('cas_route_states');

test('T038a / aclaración 22: en BOR y CANC el Conductor/Auxiliar no ejecuta (403); Logística sigue viéndolos', function (Closure $arrange, bool $visible) {
    $route = $arrange($this);
    $stop = $route->stops()->orderBy('stop_sequence')->first();

    $execution = $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/arrive", ['expected_version' => $route->fresh()->version]);
    $visible ? expect($execution->status())->not->toBe(403) : $execution->assertForbidden();

    $start = $this->actingAs($this->conductor)->postJson("/api/admin/collection-routes/{$route->id}/start", ['expected_version' => $route->fresh()->version]);
    $visible ? expect($start->status())->not->toBe(403) : $start->assertForbidden();

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk();
    expect(casIds($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes')->assertOk()))->toContain($route->id);
})->with('cas_route_states');

/**
 * T049b / aclaración 27 (H6): el Conductor/Auxiliar ve un recorrido
 * Finalizado solo durante 30 días desde `finished_at`
 * (`CollectionRoutePolicy::ASSIGNED_FINISHED_VISIBLE_DAYS`). Logística no cambia.
 */
test('T049b / aclaración 27: un recorrido FIN se ve 30 días desde la finalización; después, ni en show ni en el listado', function (int $daysAgo, bool $visible) {
    $this->travelTo(now()->startOfMinute());
    $route = casForceStatus($this->assigned, 'FIN', now()->subDays($daysAgo)->subMinutes($visible ? 0 : 1));

    expect(CollectionRoutePolicy::ASSIGNED_FINISHED_VISIBLE_DAYS)->toBe(30);

    foreach ([$this->conductor, $this->auxiliar] as $actor) {
        expect(CollectionRoutePolicy::isAssignedTo($actor, $route))->toBe($visible);
        $show = $this->actingAs($actor)->getJson("/api/admin/collection-routes/{$route->id}");
        $visible ? $show->assertOk() : $show->assertForbidden();
        $listed = casIds($this->actingAs($actor)->getJson('/api/admin/collection-routes')->assertOk());
        $visible ? expect($listed)->toContain($route->id) : expect($listed)->not->toContain($route->id);
        expect(CollectionRoutePolicy::assignedRoutes(CollectionRoutePolicy::assignablePersonnel($actor))->whereKey($route->id)->exists())->toBe($visible);
    }

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk();
    expect(casIds($this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes')->assertOk()))->toContain($route->id);
})->with([
    'hoy' => [0, true],
    'hace 29 días' => [29, true],
    'justo 30 días' => [30, true],
    'pasados 30 días' => [30, false],
    'hace 45 días' => [45, false],
]);

test('T049b / aclaración 27: un recorrido FIN sin finished_at no se le muestra al Conductor/Auxiliar', function () {
    $route = casForceStatus($this->assigned, 'FIN');
    $route->forceFill(['finished_at' => null])->save();

    expect(CollectionRoutePolicy::isAssignedTo($this->conductor, $route->fresh()))->toBeFalse();
    $this->actingAs($this->conductor)->getJson("/api/admin/collection-routes/{$route->id}")->assertForbidden();
});

test('T049b / aclaración 27: la ventana no afecta CONF ni EJEC aunque tengan finished_at viejo', function () {
    $this->assigned->forceFill(['finished_at' => now()->subDays(90)])->save();

    expect(CollectionRoutePolicy::isAssignedTo($this->conductor, $this->assigned->fresh()))->toBeTrue();
});

test('T049b / aclaración 27: el Conductor/Auxiliar no ve el documento del otro miembro de la tripulación; el suyo sí', function () {
    $driverPerson = $this->s->driver->person;
    $assistantPerson = $this->s->assistant->person;
    $uri = "/api/admin/collection-routes/{$this->assigned->id}";

    $asConductor = $this->actingAs($this->conductor)->getJson($uri)->assertOk();
    expect($asConductor->json('collection_route.driver.person'))->toBe([
        'full_name' => $driverPerson->full_name, 'document_type' => $driverPerson->document_type, 'document_number' => $driverPerson->document_number,
    ])
        ->and($asConductor->json('collection_route.assistant.person'))->toBe(['full_name' => $assistantPerson->full_name]);

    $asAuxiliar = $this->actingAs($this->auxiliar)->getJson($uri)->assertOk();
    expect($asAuxiliar->json('collection_route.assistant.person'))->toBe([
        'full_name' => $assistantPerson->full_name, 'document_type' => $assistantPerson->document_type, 'document_number' => $assistantPerson->document_number,
    ])
        ->and($asAuxiliar->json('collection_route.driver.person'))->toBe(['full_name' => $driverPerson->full_name]);

    // Logística sigue viendo los dos documentos.
    $asLogistics = $this->actingAs($this->s->gestorUser)->getJson($uri)->assertOk();
    expect($asLogistics->json('collection_route.driver.person.document_number'))->toBe($driverPerson->document_number)
        ->and($asLogistics->json('collection_route.assistant.person.document_number'))->toBe($assistantPerson->document_number);
});
