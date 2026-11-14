<?php

use App\Models\TransportRouteStop;
use App\Models\UnloadReception;
use App\Models\UnloadRequest;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (US3, T025a, aclaración 9, que modifica la decisión de la 012 "en
// la delegada solo se descarga en plantas del Subgestor"): en la delegada el
// recorrido del Subgestor también puede descargar en la sede del tratamiento
// aprobado cuando su gestor es de referencia (no usa EcoLink). La recepción
// ahí va en modo EXTERNAL. La Solicitud de Descargue de esa planta se crea
// en EXTERNAL (T028a, aclaración 11) y se cierra con la recepción
// (EXTERNAL_CLOSED): el descargue no exige UR aprobada (R8). El enmascarado
// D9/D10 del Generador no cambia.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Storage::fake(config('filesystems.default'));
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

function urdrPayload($test): array
{
    return $test->s->subgestorRoutePayload([
        $test->s->pickupPayload($test->s->requestCDelegated),
        $test->s->unloadPayload($test->s->plant1),
    ]);
}

test('aclaración 9 y 11: el editor acepta en la delegada la sede del tratamiento del gestor de referencia; al confirmar se crea su UR, Externa', function () {
    $this->r->markAsReference($this->s->gestor);

    $route = $this->s->createRoute($this, $this->s->subgestorUser, urdrPayload($this));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);

    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->where('is_active', true)->sole();
    expect($unloadRequest->receiving_branch_id)->toBe($this->s->plant1->id)
        ->and($unloadRequest->unloadRequestStatus->code)->toBe('EXTERNAL');

    $branches = $this->actingAs($this->s->subgestorUser)
        ->getJson('/api/admin/collection-routes/unload-branches?'.http_build_query(['service_request_ids' => [$this->s->requestCDelegated->id]]))
        ->assertOk()->json();
    expect(json_encode($branches))->toContain('Planta Mosquera');
});

test('aclaración 9: si el gestor opera en EcoLink, la delegada sigue sin poder descargar en su sede (422)', function () {
    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', urdrPayload($this))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('stops.1.unload_branch_id');
});

test('aclaración 9, R4: en esa planta la recepción es EXTERNAL de punta a punta y el recorrido finaliza', function () {
    $this->r->markAsReference($this->s->gestor, '2.00');
    $this->m->withDelegatedFlowTo($this->s->plant1);
    $driver = $this->s->subgestorDriverUser;

    $this->m->signBoth($this->m->collect($this->m->pickupC, 1.0, $driver));
    $this->m->depart($this->m->pickupC, null, $driver)->assertOk();

    $opened = $this->r->openReception($this->m->chainUnload, $driver)->assertOk()->assertJsonPath('reception.mode', 'EXTERNAL');
    expect($opened->json('reception.groups.0.gestor.id'))->toBe($this->s->gestor->id);

    $reception = UnloadReceptionScenario::unload($this, $this->m->chainUnload, $driver);

    expect($reception->status)->toBe(UnloadReception::STATUS_CLOSED)
        ->and($reception->mode)->toBe(UnloadReception::MODE_EXTERNAL)
        ->and($reception->receiving_organization_id)->toBe($this->s->gestor->id)
        ->and($reception->manifest_unload_id)->toBeNull()
        ->and($reception->groups()->sole()->tolerance_percent)->toBe('2.00')
        ->and($this->m->chainUnload->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_UNLOADED)
        ->and($reception->unloadRequest->unloadRequestStatus->code)->toBe('EXTERNAL_CLOSED');

    $this->m->depart($this->m->chainUnload, null, $driver)->assertOk();
    expect($this->m->chainRoute->fresh()->statusCode())->toBe('FIN');
});

test('D9/D10: el Generador de la delegada no ve la planta del gestor de referencia', function () {
    $this->r->markAsReference($this->s->gestor);
    $route = $this->s->createRoute($this, $this->s->subgestorUser, urdrPayload($this));
    $this->s->confirmRoute($this, $this->s->subgestorUser, $route);
    $unloadRequest = UnloadRequest::query()->where('transport_route_id', $route->id)->sole();

    $responses = [
        $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/service-requests/{$this->s->requestCDelegated->id}")->assertOk(),
        $this->actingAs($this->s->generatorCUser)->getJson('/api/admin/unload-requests')->assertOk(),
        $this->actingAs($this->s->generatorCUser)->getJson("/api/admin/unload-requests/{$unloadRequest->id}")->assertOk(),
    ];

    foreach ($responses as $response) {
        expect(json_encode($response->json()))->not->toContain('Planta Mosquera');
    }
});
