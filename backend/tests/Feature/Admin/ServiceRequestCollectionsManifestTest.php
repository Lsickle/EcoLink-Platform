<?php

use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US5, P9, T063): el bloque de recolecciones de la Solicitud de
// Cargue (solo para el Generador dueño, spec 012) suma el manifiesto.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

function srCollections($test, $actor, $serviceRequest): ?array
{
    return $test->actingAs($actor)->getJson("/api/admin/service-requests/{$serviceRequest->id}")->assertOk()->json('service_request.collections');
}

test('P9: cada recolección trae manifest_load con can_sign (firma remota) y pdf_available', function () {
    expect(srCollections($this, $this->m->s->generatorAUser, $this->m->s->requestA)[0]['manifest_load'])->toBeNull();

    $manifest = $this->m->collect($this->m->pickupA);
    $collection = srCollections($this, $this->m->s->generatorAUser, $this->m->s->requestA)[0];

    expect($collection['manifest_load'])->toMatchArray([
        'id' => $manifest->id, 'manifest_number' => $manifest->manifest_number, 'pdf_available' => false, 'can_sign' => true,
    ])->and($collection['manifest_load']['status']['code'])->toBe('GENERATED');

    $this->m->signBoth($manifest);
    $collection = srCollections($this, $this->m->s->generatorAUser, $this->m->s->requestA)[0];

    expect($collection['manifest_load']['pdf_available'])->toBeTrue()
        ->and($collection['manifest_load']['can_sign'])->toBeFalse();
});

test('D9: en la cadena el bloque no trae datos de la planta', function () {
    $this->m->withChainFlow();
    $this->m->collect($this->m->pickupC);

    $collections = srCollections($this, $this->m->s->generatorCUser, $this->m->s->requestC);

    expect($collections[0]['manifest_load'])->not->toBeNull()
        ->and(json_encode($collections))->not->toContain('Planta Mosquera')
        ->and($collections[0])->not->toHaveKey('plant');
});
