<?php

use App\Models\ManifestLoad;
use App\Models\ManifestLoadItem;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013, quinta ronda: una parada marcada "Recogido" antes de la spec 013
// no tiene manifiesto y bloquearía su descargue para siempre (RN-193). El
// transportador lo genera con las cantidades reales que ya tiene.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);

    // Se simula una parada recogida con la 012: se borra el manifiesto que hoy genera "Recogido".
    $manifest = $this->m->collect($this->m->pickupA, [120]);
    ManifestLoadItem::query()->where('manifest_load_id', $manifest->id)->forceDelete();
    ManifestLoad::query()->whereKey($manifest->id)->forceDelete();
});

function issueMissing($test, $stop, $actor = null, ?int $version = null)
{
    $route = $test->m->route->fresh();

    return $test->actingAs($actor ?? $test->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/issue-manifest", [
        'expected_version' => $version ?? $route->version,
    ]);
}

test('can_generate_manifest solo en la parada Recogida sin manifiesto activo', function () {
    $stops = $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk()->json('collection_route.stops');

    expect($stops[0]['can_generate_manifest'])->toBeTrue()
        ->and($stops[0]['manifest_load'])->toBeNull()
        ->and($stops[1]['can_generate_manifest'])->toBeFalse()
        ->and($stops[2])->not->toHaveKey('can_generate_manifest');
});

test('genera el manifiesto GENERATED con las cantidades reales que ya tenía la parada', function () {
    $response = issueMissing($this, $this->m->pickupA)->assertCreated();
    $manifest = $this->m->manifestFor($this->m->pickupA);

    expect($manifest->statusCode())->toBe('GENERATED')
        ->and((float) $manifest->items()->sole()->declared_quantity)->toBe(120.0)
        ->and($manifest->transport_route_stop_id)->toBe($this->m->pickupA->id)
        ->and($response->json('manifest_load.id'))->toBe($manifest->id)
        ->and($response->json('collection_route.stops.0.manifest_load.id'))->toBe($manifest->id)
        ->and($response->json('collection_route.stops.0.can_generate_manifest'))->toBeFalse();

    // RN-193 sigue aplicando hasta que se firme.
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->pickupB, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupB->id}/not-collected", ['expected_version' => $route->version, 'reason' => 'Cerrado.'])->assertOk();
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->unload, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->unload->id}/unload", ['expected_version' => $route->version])->assertUnprocessable();

    $this->m->signBoth($manifest);
    // Spec 014 (FR-006, T023): primero la llegada.
    ManifestLoadScenario::ensureArrived($this, $this->m->unload, $this->m->s->gestorUser);
    $route = $this->m->route->fresh();
    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->unload->id}/unload", ['expected_version' => $route->version])->assertOk();
});

test('idempotente: si ya tiene manifiesto activo responde 409 con el existente', function () {
    issueMissing($this, $this->m->pickupA)->assertCreated();
    $existing = $this->m->manifestFor($this->m->pickupA);

    issueMissing($this, $this->m->pickupA)->assertStatus(409)->assertJsonPath('manifest_load.id', $existing->id);

    expect(ManifestLoad::query()->where('transport_schedule_id', $this->m->pickupA->transport_schedule_id)->count())->toBe(1);
});

test('una parada pendiente o un descargue -> 422; quien no programa -> 403; versión vieja -> 409', function () {
    issueMissing($this, $this->m->pickupB)->assertUnprocessable()->assertJsonValidationErrors('stop');
    issueMissing($this, $this->m->unload)->assertUnprocessable()->assertJsonValidationErrors('stop');
    issueMissing($this, $this->m->pickupA, $this->m->s->generatorAUser)->assertForbidden();
    issueMissing($this, $this->m->pickupA, null, 1)->assertStatus(409);

    expect(ManifestLoad::query()->count())->toBe(0);
});
