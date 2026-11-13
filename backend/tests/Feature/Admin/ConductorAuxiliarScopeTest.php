<?php

use App\Models\Role;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\User;
use App\Policies\CollectionRoutePolicy;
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

function casLinked(TransportPersonnel $personnel): User
{
    $user = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $personnel->organization_id);
    $personnel->forceFill(['user_id' => $user->id])->save();

    return $user;
}

function casIds($response): array
{
    return collect($response->json('data'))->pluck('id')->all();
}

test('FR-021: GET /collection-routes solo trae los recorridos donde la ficha es conductor o auxiliar', function () {
    $assistantOnly = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->unloadPayload($this->s->plant2),
    ], ['transport_personnel_id' => $this->s->otherDriver->id, 'assistant_personnel_id' => $this->s->driver->id, 'departure_at' => now()->addDays(3)->setTime(12, 0)->toIso8601ZuluString()]));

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
