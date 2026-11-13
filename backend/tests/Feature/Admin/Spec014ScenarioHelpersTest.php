<?php

use App\Models\TransportRouteStop;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (T011): ayudantes de escenario para las marcas de paso. `depart`
// sin parada es la salida del punto de inicio (`POST …/start`, FR-001);
// `arrive`, `depart` con parada y `voidCheckpoint` llaman a los endpoints
// de contracts §1, que llegan en US1/US2.

test('T011: CollectionRouteScenario::depart() sin parada registra la salida del inicio (start)', function () {
    $s = CollectionRouteScenario::make($this);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));

    $s->depart($this, $s->gestorUser, $route)->assertOk();

    expect($route->fresh()->statusCode())->toBe('EJEC');
});

test('T011: ManifestLoadScenario expone depart/arrive/voidCheckpoint sobre el recorrido en ejecución', function () {
    $m = ManifestLoadScenario::make($this);

    expect($m->route->fresh()->statusCode())->toBe('EJEC')
        ->and($m->pickupA)->toBeInstanceOf(TransportRouteStop::class)
        ->and(method_exists($m, 'arrive'))->toBeTrue()
        ->and(method_exists($m, 'depart'))->toBeTrue()
        ->and(method_exists($m, 'voidCheckpoint'))->toBeTrue();
});
