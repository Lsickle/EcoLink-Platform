<?php

use App\Models\TransportRouteCheckpoint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (ajuste sobre la 014, US4 de la 014 "anular marca"): la llegada a
// un punto de descargue no se anula si su recepción ya está DECLARED, WEIGHED
// o CLOSED -- la llegada entra en el snapshot del MDE y en lo ya declarado.
// Con la recepción OPEN sí (nada se registró todavía).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->r->loadOnlyA(100);
});

function urvArrivalId($test): int
{
    return TransportRouteCheckpoint::query()->where('transport_route_stop_id', $test->m->unload->id)
        ->where('checkpoint_type', TransportRouteCheckpoint::TYPE_ARRIVAL)->active()->value('id');
}

function urvCanVoid($test): bool
{
    return $test->actingAs($test->s->gestorUser)->getJson("/api/admin/collection-routes/{$test->m->route->id}")->assertOk()
        ->json('collection_route.stops.2.checkpoints.arrival.can_void');
}

test('con la recepción OPEN la llegada al descargue se puede anular', function () {
    $this->r->openReception($this->m->unload)->assertOk();
    expect(urvCanVoid($this))->toBeTrue();

    $this->m->voidCheckpoint(urvArrivalId($this), null, 'Marca registrada por error.', $this->s->gestorUser)->assertOk();
});

test('con la recepción DECLARED -> 422 RECEPTION_EXISTS y can_void = false', function () {
    $this->r->declare($this->m->unload)->assertOk();
    expect(urvCanVoid($this))->toBeFalse();

    $this->m->voidCheckpoint(urvArrivalId($this), null, 'Marca registrada por error.', $this->s->gestorUser)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'RECEPTION_EXISTS')
        ->assertJsonPath('reception_status', 'DECLARED');
});

test('con la recepción WEIGHED (MDE generado) -> 422 RECEPTION_EXISTS', function () {
    $this->r->declare($this->m->unload)->assertOk();
    $this->r->weigh($this->r->receptionFor($this->m->unload))->assertOk();

    $this->m->voidCheckpoint(urvArrivalId($this), null, 'Marca registrada por error.', $this->s->gestorUser)
        ->assertUnprocessable()
        ->assertJsonPath('code', 'RECEPTION_EXISTS')
        ->assertJsonPath('reception_status', 'WEIGHED');
});
