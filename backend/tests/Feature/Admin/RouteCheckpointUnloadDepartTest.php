<?php

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US2, T019, aclaración 8, FR-014a, contracts §1 "Salida del
// punto"): en una parada de descargue la salida exige la recepción CLOSED; si
// no, 422 RECEPTION_NOT_CLOSED con el estado y lo que falta.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->r->loadOnlyA(100);
});

function urdDepart($test)
{
    return $test->m->depart($test->m->unload, null, $test->s->driverUser);
}

test('FR-014a: sin recepción (o OPEN) -> 422 RECEPTION_NOT_CLOSED, falta declarar', function () {
    urdDepart($this)->assertUnprocessable()
        ->assertJsonPath('code', 'RECEPTION_NOT_CLOSED')
        ->assertJsonPath('reception_status', null)
        ->assertJsonPath('missing', ['DECLARATION']);

    $this->r->openReception($this->m->unload)->assertOk();
    urdDepart($this)->assertUnprocessable()
        ->assertJsonPath('reception_status', 'OPEN')
        ->assertJsonPath('missing', ['DECLARATION']);
});

test('aclaración 8: DECLARED en PLATFORM -> falta el peso de la planta; WEIGHED -> faltan las firmas', function () {
    $this->r->declare($this->m->unload)->assertOk();
    $response = urdDepart($this)->assertUnprocessable()
        ->assertJsonPath('code', 'RECEPTION_NOT_CLOSED')
        ->assertJsonPath('reception_status', 'DECLARED')
        ->assertJsonPath('missing', ['PLANT_WEIGHT']);
    expect($response->json('message'))->toContain('falta el peso de la planta');

    $reception = $this->r->receptionFor($this->m->unload);
    $this->r->weigh($reception)->assertOk();
    $this->r->signAsReceiver($reception)->assertOk();

    $response = urdDepart($this)->assertUnprocessable()
        ->assertJsonPath('reception_status', 'WEIGHED')
        ->assertJsonPath('missing', ['SIGNATURES']);
    expect($response->json('message'))->toContain('faltan las firmas del manifiesto');
});

test('FR-014a: EXTERNAL DECLARED -> falta el registro y el comprobante', function () {
    $this->r->markAsReference($this->s->gestor);
    $this->r->declare($this->m->unload)->assertOk();

    $response = urdDepart($this)->assertUnprocessable()
        ->assertJsonPath('reception_status', 'DECLARED')
        ->assertJsonPath('missing', ['RECEIPT']);
    expect($response->json('message'))->toContain('falta el comprobante');
});

test('FR-014a: con la recepción CLOSED la salida se acepta (y al ser el último punto, finaliza el recorrido)', function () {
    $this->r->unloadStop($this->m->unload);

    urdDepart($this)->assertOk();

    expect($this->m->route->fresh()->statusCode())->toBe('FIN');
});
