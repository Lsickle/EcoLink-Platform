<?php

use App\Models\TransportRouteCheckpoint;
use Illuminate\Support\Carbon;
use Tests\Support\CollectionRouteScenario;

// Spec 014 (US1, T012, FR-001, CU-035.5, RN-186): "Registrar salida" del
// punto de inicio = `POST …/start`; crea la marca DEPARTURE sin parada en la
// misma transacción que el paso a En ruta.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    $this->route = $this->s->confirmRoute($this, $this->s->gestorUser, $route);
});

test('FR-001 / CU-035.5 / RN-186: start crea la salida del inicio con la hora del servidor; started_at = recorded_at; recorded_by = actor', function () {
    Carbon::setTestNow('2026-11-12 07:05:10');

    $response = $this->s->depart($this, $this->s->gestorUser, $this->route)->assertOk()
        ->assertJsonPath('collection_route.status.code', 'EJEC');

    $checkpoint = TransportRouteCheckpoint::query()->where('transport_route_id', $this->route->id)->sole();
    $route = $this->route->fresh();

    expect($checkpoint->transport_route_stop_id)->toBeNull()
        ->and($checkpoint->checkpoint_type)->toBe('DEPARTURE')
        ->and($checkpoint->source)->toBe('USER')
        ->and($checkpoint->recorded_by)->toBe($this->s->gestorUser->id)
        ->and((int) $checkpoint->tenant_organization_id)->toBe((int) $route->organization_id)
        ->and($checkpoint->recorded_at->equalTo(Carbon::parse('2026-11-12 07:05:10')))->toBeTrue()
        ->and($route->started_at->equalTo($checkpoint->recorded_at))->toBeTrue()
        ->and($response->json('collection_route.start_departure.id'))->toBe($checkpoint->id);

    Carbon::setTestNow();
});

test('FR-001 / FR-005: un segundo start -> 422 y sigue habiendo una sola marca', function () {
    $this->s->depart($this, $this->s->gestorUser, $this->route)->assertOk();
    $this->s->depart($this, $this->s->gestorUser, $this->route)->assertUnprocessable();

    expect(TransportRouteCheckpoint::query()->where('transport_route_id', $this->route->id)->count())->toBe(1);
});

test('FR-001: si start falla por validación no queda marca', function () {
    $this->s->driver->forceFill(['is_active' => false])->save();
    $this->s->depart($this, $this->s->gestorUser, $this->route)->assertUnprocessable();

    expect(TransportRouteCheckpoint::query()->where('transport_route_id', $this->route->id)->count())->toBe(0);
});
