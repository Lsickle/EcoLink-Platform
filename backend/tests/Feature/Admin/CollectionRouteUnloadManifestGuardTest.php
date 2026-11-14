<?php

use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use App\Models\TransportRouteStop;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 013 (US2, FR-014, FR-015, SC-002, RN-193, research R4, P11, T047):
// sin manifiesto firmado no hay "Descargado" (spec 015: no se abre la recepción del punto).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

function guardUnload($test)
{
    // Spec 014 (FR-006, T023): "Descargado" exige la llegada.
    ManifestLoadScenario::ensureArrived($test, $test->m->unload, $test->m->s->gestorUser);

    // Spec 015 (FR-016, T012): la exigencia la valida la apertura de la recepción del punto.
    return UnloadReceptionScenario::receptionResponse($test, $test->m->unload, $test->m->s->gestorUser);
}

test('RN-193: con una recolección SIGNED y otra GENERATED -> 422 que nombra la que falta', function () {
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $pending = $this->m->collect($this->m->pickupB);
    // Spec 014 (FR-006): la llegada al descargue va antes de medir la versión.
    ManifestLoadScenario::ensureArrived($this, $this->m->unload, $this->m->s->gestorUser);
    $versionBefore = $this->m->route->fresh()->version;

    $response = guardUnload($this)->assertUnprocessable()->assertJsonValidationErrors('manifests')->assertJsonPath('code', 'MANIFEST_NOT_SIGNED');

    expect($response->json('errors.manifests.0'))->toContain('parada 2')
        ->toContain($this->m->s->generatorB->legal_name)
        ->toContain('Sede B')
        ->toContain($pending->manifest_number)
        ->toContain('Generado')
        ->and($response->json('missing_manifests'))->toHaveCount(1)
        ->and($response->json('missing_manifests.0'))->toMatchArray([
            'stop_id' => $this->m->pickupB->id, 'stop_sequence' => 2, 'branch' => 'Sede B',
            'manifest_load_id' => $pending->id, 'manifest_number' => $pending->manifest_number,
        ])
        ->and($response->json('missing_manifests.0.status.code'))->toBe('GENERATED');

    // Rechazado: no cambia ni la versión ni el estado.
    expect($this->m->route->fresh()->version)->toBe($versionBefore)
        ->and($this->m->unload->fresh()->execution_status)->toBe('PENDING');
});

test('RN-193: una recolección Recogida sin manifiesto activo aparece con manifest_load_id null', function () {
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $manifestB = $this->m->collect($this->m->pickupB);
    $manifestB->forceFill([
        'manifest_status_id' => ManifestStatus::query()->where('code', 'VOIDED')->value('id'),
        'is_active' => false, 'voided_at' => now(), 'void_reason' => 'Prueba',
    ])->save();

    $response = guardUnload($this)->assertUnprocessable();

    expect($response->json('missing_manifests.0.manifest_load_id'))->toBeNull()
        ->and($response->json('missing_manifests.0.status'))->toBeNull()
        ->and($response->json('errors.manifests.0'))->toContain('sin manifiesto');
});

test('P11: con todas SIGNED o IN_TRANSIT -> 200', function () {
    $this->m->signBoth($this->m->collect($this->m->pickupA));
    $b = $this->m->signBoth($this->m->collect($this->m->pickupB));
    $b->forceFill(['manifest_status_id' => ManifestStatus::query()->where('code', 'IN_TRANSIT')->value('id')])->save();

    guardUnload($this)->assertOk()->assertJsonPath('reception.status', 'OPEN');
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);

    expect($this->m->unload->fresh()->execution_status)->toBe('UNLOADED');
});

test('US2-3: las NOT_COLLECTED no se exigen; Recogido sigue siendo posible sin firma (FR-015)', function () {
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->pickupB, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/not-collected", [
        'expected_version' => $route->version, 'reason' => 'Cerrado.',
    ])->assertOk();

    $manifestA = $this->m->collect($this->m->pickupA);
    expect($manifestA->statusCode())->toBe('GENERATED')
        ->and($this->m->pickupA->fresh()->execution_status)->toBe(TransportRouteStop::STATUS_COLLECTED);

    guardUnload($this)->assertUnprocessable();

    $this->m->signBoth($manifestA);
    guardUnload($this)->assertOk();

    expect(ManifestLoad::query()->count())->toBe(1);
});
