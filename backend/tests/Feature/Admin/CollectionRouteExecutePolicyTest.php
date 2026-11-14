<?php

use App\Models\TransportRoute;
use App\Policies\CollectionRoutePolicy;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (research R7, contracts §1, T009): `CollectionRoutePolicy::execute()`
// autoriza las acciones de ejecución (start, collect, not-collected, unload y,
// más adelante, arrive/depart). Logística (`transport_schedules.update`)
// ejecuta cualquier recorrido de su organización, como hoy. La rama por
// asignación del rol CONDUCTOR_AUXILIAR se prueba en ConductorAuxiliar*Test (US3).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
    $this->policy = new CollectionRoutePolicy;
});

function crepStart(TransportRoute $route): array
{
    return ['expected_version' => $route->fresh()->version];
}

test('R7: con transport_schedules.update (LOGÍSTICA o ADMINISTRADOR) ejecuta cualquier recorrido de su organización', function () {
    $administrador = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->gestor->id);

    expect($this->policy->execute($this->s->gestorUser, $this->route))->toBeTrue()
        ->and($this->policy->execute($administrador, $this->route))->toBeTrue()
        ->and($this->policy->execute($this->s->staffUser(), $this->route))->toBeTrue();

    $this->actingAs($administrador)->postJson("/api/admin/collection-routes/{$this->route->id}/start", crepStart($this->route))->assertOk();
});

test('R7: sin transport_routes.execute ni transport_schedules.update -> 403 en start, collect, not-collected y unload', function () {
    $withoutRoles = actorWithSeededRoles([], $this->s->gestor->id);

    expect($this->policy->execute($withoutRoles, $this->route))->toBeFalse();

    $this->actingAs($withoutRoles)->postJson("/api/admin/collection-routes/{$this->route->id}/start", crepStart($this->route))->assertForbidden();

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/start", crepStart($this->route))->assertOk();
    [$pickup, $unload] = $this->route->stops()->get()->all();

    $this->actingAs($withoutRoles)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$pickup->id}/collect", [...crepStart($this->route), 'items' => []])->assertForbidden();
    $this->actingAs($withoutRoles)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$pickup->id}/not-collected", [...crepStart($this->route), 'reason' => 'Cerrado'])->assertForbidden();
    $this->actingAs($withoutRoles)->postJson("/api/admin/collection-routes/{$this->route->id}/stops/{$unload->id}/unload", crepStart($this->route))->assertForbidden();
    // Spec 015 (FR-016): la recepción del punto usa la misma autorización.
    UnloadReceptionScenario::receptionResponse($this, $unload, $withoutRoles)->assertForbidden();
});

test('R7: CONDUCTOR_AUXILIAR sin ficha ligada no ejecuta (la rama por asignación se prueba en ConductorAuxiliarExecutionTest, T033)', function () {
    $conductor = actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $this->s->gestor->id);

    expect($conductor->hasPermission('transport_routes.execute'))->toBeTrue()
        ->and($this->policy->execute($conductor, $this->route))->toBeFalse();

    $this->actingAs($conductor)->postJson("/api/admin/collection-routes/{$this->route->id}/start", crepStart($this->route))->assertForbidden();
});

test('R7: Logística de otra organización -> 403', function () {
    expect($this->policy->execute($this->s->subgestorUser, $this->route))->toBeFalse();

    $this->actingAs($this->s->subgestorUser)->postJson("/api/admin/collection-routes/{$this->route->id}/start", crepStart($this->route))->assertForbidden();
});
