<?php

use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (T028a, aclaración 11): la Solicitud de Descargue de la planta de
// un gestor externo (de referencia, no usa EcoLink) queda en el estado propio
// EXTERNAL ("Gestor externo, sin aprobación en EcoLink"): nadie la aprueba, no
// sale como pendiente de decidir y se cierra (EXTERNAL_CLOSED) al cerrar la
// recepción con el comprobante del gestor.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

function urxsDelegatedRoute($test)
{
    $route = $test->s->createRoute($test, $test->s->subgestorUser, $test->s->subgestorRoutePayload([
        $test->s->pickupPayload($test->s->requestCDelegated),
        $test->s->unloadPayload($test->s->plant1),
    ]));

    return $test->s->confirmRoute($test, $test->s->subgestorUser, $route);
}

test('aclaración 11: el catálogo tiene EXTERNAL (no final) y EXTERNAL_CLOSED (final)', function () {
    $external = UnloadRequestStatus::query()->where('code', 'EXTERNAL')->sole();
    $closed = UnloadRequestStatus::query()->where('code', 'EXTERNAL_CLOSED')->sole();

    expect($external->name)->toBe('Gestor externo, sin aprobación en EcoLink')
        ->and($external->is_final)->toBeFalse()
        ->and($closed->is_final)->toBeTrue();
});

test('aclaración 11: syncForRoute crea la UR de la planta del gestor de referencia en EXTERNAL, sin decisor pendiente', function () {
    $this->r->markAsReference($this->s->gestor);
    $route = urxsDelegatedRoute($this);

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();

    expect($unloadRequest->unloadRequestStatus->code)->toBe('EXTERNAL')
        ->and($unloadRequest->pendingDeciderOrganizationId())->toBeNull();

    // No sale en el listado de "Enviadas" (pendientes de aprobar) y trae decisor null.
    $this->actingAs($this->s->subgestorUser)->getJson('/api/admin/unload-requests?status=SUBMITTED')->assertOk()
        ->assertJsonCount(0, 'data');
    $this->actingAs($this->s->staffUser())->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk()
        ->assertJsonPath('unload_request.pending_decider_organization_id', null);
});

test('aclaración 11: una UR EXTERNAL no se aprueba ni se rechaza', function () {
    $this->r->markAsReference($this->s->gestor);
    $route = urxsDelegatedRoute($this);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();

    foreach (['approve', 'reject'] as $action) {
        $status = $this->actingAs($this->s->staffUser())->postJson("/api/admin/unload-requests/{$unloadRequest->id}/{$action}", ['rejection_reason' => 'x'])->status();
        expect($status)->toBeIn([403, 409, 422]);
    }

    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('EXTERNAL');
});

test('aclaración 11: una UR Enviada pasa a EXTERNAL si la planta queda de un gestor de referencia (y vuelve si opera en EcoLink)', function () {
    $route = $this->m->route;
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();
    expect($unloadRequest->unloadRequestStatus->code)->toBe('SUBMITTED');

    $this->r->markAsReference($this->s->gestor);
    \App\Services\UnloadRequestAutomationService::syncForRoute($route->fresh(), $this->s->gestorUser, authorizeActor: false);
    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('EXTERNAL');

    \App\Models\OrganizationBusinessRole::query()->where('organization_id', $this->s->gestor->id)->update(['operates_in_platform' => true]);
    \App\Services\UnloadRequestAutomationService::syncForRoute($route->fresh(), $this->s->gestorUser, authorizeActor: false);
    expect($unloadRequest->fresh()->unloadRequestStatus->code)->toBe('SUBMITTED');
});

test('aclaración 11: al cerrar la recepción externa la UR pasa a EXTERNAL_CLOSED', function () {
    $this->r->markAsReference($this->s->gestor, '2.00');
    $this->m->withDelegatedFlowTo($this->s->plant1);
    $driver = $this->s->subgestorDriverUser;

    $this->m->signBoth($this->m->collect($this->m->pickupC, 1.0, $driver));
    $this->m->depart($this->m->pickupC, null, $driver)->assertOk();

    $reception = UnloadReceptionScenario::unload($this, $this->m->chainUnload, $driver);

    expect($reception->unloadRequest->fresh()->unloadRequestStatus->code)->toBe('EXTERNAL_CLOSED');
});

test('aclaración 11: también la UR creada Enviada antes de marcar al gestor como de referencia se cierra con la recepción externa', function () {
    $this->r->markAsReference($this->s->gestor, '3.00');
    $this->r->loadOnlyA(200);
    $reception = $this->r->unloadStop($this->m->unload);

    expect($reception->unloadRequest->fresh()->unloadRequestStatus->code)->toBe('EXTERNAL_CLOSED');
});
