<?php

use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteSegment;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 016 (T005, research R1, FR-011): poner En ruta (`start`, salida del
// inicio de la spec 014) abre el tramo START en la misma transacción, y el
// detalle del recorrido trae `segments` (contracts "Cambios en respuestas").

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
});

test('FR-011 / R1: start crea el tramo START con los recursos del recorrido, la hora de la salida y el actor', function () {
    Carbon::setTestNow('2026-11-15 07:05:10');

    $response = $this->s->depart($this, $this->s->gestorUser, $this->route)->assertOk();

    $segment = TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->sole();
    $departure = TransportRouteCheckpoint::query()->where('transport_route_id', $this->route->id)->sole();

    expect($segment->kind)->toBe('START')
        ->and($segment->sequence)->toBe(1)
        ->and($segment->source)->toBe('USER')
        ->and($segment->recorded_by)->toBe($this->s->gestorUser->id)
        ->and($segment->reason)->toBeNull()
        ->and((int) $segment->tenant_organization_id)->toBe($this->s->gestor->id)
        ->and((int) $segment->vehicle_id)->toBe($this->s->vehicle->id)
        ->and((int) $segment->transport_personnel_id)->toBe($this->s->driver->id)
        ->and((int) $segment->assistant_personnel_id)->toBe($this->s->assistant->id)
        ->and($segment->started_at->equalTo($departure->recorded_at))->toBeTrue();

    $response->assertJsonPath('collection_route.segments.0.sequence', 1)
        ->assertJsonPath('collection_route.segments.0.kind', 'START')
        ->assertJsonPath('collection_route.segments.0.vehicle.id', $this->s->vehicle->id)
        ->assertJsonPath('collection_route.segments.0.vehicle.plate_number', $this->s->vehicle->plate_number)
        ->assertJsonPath('collection_route.segments.0.driver.id', $this->s->driver->id)
        ->assertJsonPath('collection_route.segments.0.driver.name', $this->s->driver->person->full_name)
        ->assertJsonPath('collection_route.segments.0.assistant.id', $this->s->assistant->id)
        ->assertJsonPath('collection_route.segments.0.started_at', $segment->started_at->toJSON())
        ->assertJsonPath('collection_route.segments.0.recorded_by.name', $this->s->gestorUser->person?->full_name ?? $this->s->gestorUser->username)
        ->assertJsonPath('collection_route.segments.0.reason', null)
        ->assertJsonPath('collection_route.segments.0.source', 'USER');

    Carbon::setTestNow();
});

test('R1: volver a registrar la salida del inicio anulada no abre otro tramo', function () {
    $this->s->depart($this, $this->s->gestorUser, $this->route)->assertOk();
    $departure = TransportRouteCheckpoint::query()->where('transport_route_id', $this->route->id)->sole();
    $this->s->voidCheckpoint($this, $this->s->gestorUser, $this->route, $departure->id)->assertOk();

    $this->s->depart($this, $this->s->gestorUser, $this->route)->assertOk();

    expect(TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->count())->toBe(1);
});

test('R1: si start falla no queda tramo; un Confirmado sin salir trae segments vacío', function () {
    $this->s->driver->forceFill(['is_active' => false])->save();
    $this->s->depart($this, $this->s->gestorUser, $this->route)->assertUnprocessable();

    expect(TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->count())->toBe(0);

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->route->id}")
        ->assertOk()
        ->assertJsonPath('collection_route.segments', []);
});
