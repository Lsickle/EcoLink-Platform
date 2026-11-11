<?php

use App\Models\ManifestLoad;
use App\Services\ManifestLoadWorkflowService;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\Support\ManifestLoadScenario;

// Spec 013, revisión de código: las transiciones leen el estado de origen de
// la base con bloqueo (no del modelo viejo), y en un recorrido no se cancela
// a mano ni se pasa a "En tránsito" (P2, P11).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->manifest = $this->m->collect($this->m->pickupA);
});

test('carrera: cancelar con el modelo viejo (Parcialmente firmado) después de que quedó Firmado falla y sigue SIGNED', function () {
    $this->m->signAsRepresentative($this->manifest)->assertOk();
    $stale = ManifestLoad::query()->findOrFail($this->manifest->id);
    expect($stale->statusCode())->toBe('PARTIALLY_SIGNED');

    // Otro camino firma como conductor mientras el modelo viejo sigue en memoria.
    $this->m->signAsDriver($this->manifest)->assertOk();

    expect(fn () => ManifestLoadWorkflowService::transition($stale, $this->m->s->gestorUser, 'CANCELLED'))
        ->toThrow(ValidationException::class);

    $fresh = $this->manifest->fresh();
    expect($fresh->statusCode())->toBe('SIGNED')
        ->and($fresh->is_active)->toBeTrue();
});

test('carrera: "En tránsito" con el modelo viejo (Firmado) de un manifiesto ya anulado falla', function () {
    $signed = $this->m->signBoth($this->manifest);
    $stale = ManifestLoad::query()->findOrFail($signed->id);
    ManifestLoadWorkflowService::transition($signed->fresh(), $this->m->s->gestorUser, 'VOIDED', authorizeActor: false, attributes: [
        'voided_at' => now(), 'void_reason' => 'Prueba', 'voided_by' => $this->m->s->gestorUser->id,
    ]);

    expect(fn () => ManifestLoadWorkflowService::transition($stale, $this->m->s->gestorUser, 'IN_TRANSIT'))
        ->toThrow(ValidationException::class);

    expect($signed->fresh()->statusCode())->toBe('VOIDED');
});

test('P2: un manifiesto de recorrido no se cancela a mano (422)', function () {
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/manifest-loads/{$this->manifest->id}/cancel")
        ->assertUnprocessable()->assertJsonValidationErrors('manifest_status');

    expect($this->manifest->fresh()->statusCode())->toBe('GENERATED');
});

test('P11: un manifiesto de recorrido no pasa a En tránsito (422)', function () {
    $signed = $this->m->signBoth($this->manifest);

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/manifest-loads/{$signed->id}/start-transit")
        ->assertUnprocessable()->assertJsonValidationErrors('manifest_status');

    expect($signed->fresh()->statusCode())->toBe('SIGNED');
});
