<?php

use App\Models\ManifestLoad;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (FR-003, research R2.3, T045): una programación que está en un
// recorrido no se crea a mano; su manifiesto nace al marcarla Recogido.
// El resto del flujo viejo se prueba en ManifestLoadControllerTest.

beforeEach(function () {
    Notification::fake();
    $this->m = ManifestLoadScenario::make($this);
});

test('FR-003: POST /manifest-loads con una programación de un recorrido -> 422', function () {
    $this->actingAs($this->m->s->gestorUser)->postJson('/api/admin/manifest-loads', [
        'transport_schedule_id' => $this->m->pickupA->transport_schedule_id,
    ])->assertUnprocessable()
        ->assertJsonPath('errors.transport_schedule_id.0', 'El manifiesto de esta recolección se genera al marcarla Recogido en el recorrido.');

    expect(ManifestLoad::query()->count())->toBe(0);
});
