<?php

use App\Models\TransportRouteCheckpoint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US1, T015, FR-005, edge case "doble pulsación"): dos llegadas a
// la vez sobre la misma parada dejan una sola marca y el segundo intento
// recibe 422 ALREADY_RECORDED o 409, nunca 500. T061a (I1): la versión
// desactualizada ya no da 409 en llegada/salida; el 409 queda para la carrera
// que resuelve el índice único.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

function ccArrive($test, int $version)
{
    return $test->actingAs($test->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$test->m->route->id}/stops/{$test->m->pickupA->id}/arrive", ['expected_version' => $version]);
}

test('FR-005 / T061a (I1): dos pestañas con la misma versión -> la primera 200, la segunda 422 ALREADY_RECORDED (no 409); una sola marca', function () {
    $version = $this->m->route->fresh()->version;

    ccArrive($this, $version)->assertOk();
    ccArrive($this, $version)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED');

    expect(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->count())->toBe(1);
});

test('FR-005: la segunda pestaña que recargó -> 422 ALREADY_RECORDED', function () {
    ccArrive($this, $this->m->route->fresh()->version)->assertOk();
    ccArrive($this, $this->m->route->fresh()->version)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED');

    expect(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->count())->toBe(1);
});

test('FR-005: si otra transacción inserta la misma marca entre la validación y el insert, el índice único responde 409 y no 500', function () {
    $route = $this->m->route->fresh();

    // Simula la carrera: justo antes del insert, "otra" sesión ya guardó la llegada.
    TransportRouteCheckpoint::creating(function (TransportRouteCheckpoint $checkpoint) use ($route) {
        if ($checkpoint->checkpoint_type !== 'ARRIVAL') {
            return;
        }

        DB::table('transport_route_checkpoints')->insert([
            'tenant_organization_id' => $route->organization_id,
            'transport_route_id' => $route->id,
            'transport_route_stop_id' => $checkpoint->transport_route_stop_id,
            'checkpoint_type' => 'ARRIVAL',
            'recorded_at' => now(),
            'recorded_by' => $checkpoint->recorded_by,
            'source' => 'USER',
            'created_at' => now(),
        ]);
    });

    ccArrive($this, $route->version)->assertStatus(409);

    expect(TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->count())->toBe(0);
});
