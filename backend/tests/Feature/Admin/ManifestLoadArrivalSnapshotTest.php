<?php

use App\Models\ManifestLoad;
use App\Models\ManifestStatus;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportSchedule;
use App\Services\ManifestLoadCanonical;
use App\Services\ManifestLoadIssuer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US2, FR-011, FR-013, research R8, data-model §4, T024): la
// llegada vigente al punto queda congelada en la instantánea del manifiesto
// de cargue (plantilla v3).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

/** Llega a las 15:00 UTC y marca Recogido a las 15:20 UTC. */
function arriveThenCollect($test, $stop, array $quantities = [120]): ManifestLoad
{
    $test->m->arrive($stop)->assertOk();
    Carbon::setTestNow('2026-11-12 15:20:00 UTC');

    return $test->m->collect($stop, $quantities);
}

test('FR-011: el manifiesto nuevo congela arrived_at = llegada vigente, timezone America/Bogota y plantilla v3', function () {
    $manifest = arriveThenCollect($this, $this->m->pickupA);
    $arrival = TransportRouteCheckpoint::query()->where('transport_route_stop_id', $this->m->pickupA->id)->where('checkpoint_type', 'ARRIVAL')->active()->sole();

    expect($manifest->template_version)->toBe('v3')
        ->and(ManifestLoad::TEMPLATE_VERSION)->toBe('v3')
        ->and($manifest->content_snapshot['template_version'])->toBe('v3')
        ->and($manifest->content_snapshot['arrived_at'])->toBe('2026-11-12T15:00:00Z')
        ->and($manifest->content_snapshot['arrived_at'])->toBe(ManifestLoadCanonical::utc($arrival->recorded_at))
        ->and($manifest->content_snapshot['collected_at'])->toBe('2026-11-12T15:20:00Z')
        ->and($manifest->content_snapshot['timezone'])->toBe('America/Bogota')
        ->and($manifest->content_hash)->toBe(ManifestLoadCanonical::contentHash($manifest->content_snapshot));
});

test('FR-011 / R8: timezone es America/Bogota aunque la transportadora tenga otra zona', function () {
    $this->m->s->gestor->forceFill(['timezone' => 'America/Lima'])->save();

    $manifest = arriveThenCollect($this, $this->m->pickupA);

    expect($manifest->content_snapshot['timezone'])->toBe('America/Bogota');
});

test('FR-011: el manifiesto del flujo sin recorrido no tiene llegada (arrived_at null)', function () {
    $schedule = TransportSchedule::query()->findOrFail($this->m->pickupB->transport_schedule_id);
    $draft = ManifestLoadIssuer::createDraft($schedule);

    $snapshot = ManifestLoadIssuer::buildSnapshot($draft);

    expect($snapshot)->toHaveKey('arrived_at')
        ->and($snapshot['arrived_at'])->toBeNull()
        ->and($snapshot['timezone'])->toBe('America/Bogota');
});

test('FR-011: "Corregir" genera el reemplazo con la misma arrived_at', function () {
    $original = arriveThenCollect($this, $this->m->pickupA);
    Carbon::setTestNow('2026-11-12 15:40:00 UTC');
    $route = $this->m->route->fresh();

    $response = $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula de la sede corrigió el valor',
        'items' => $this->m->items($this->m->pickupA, [115]),
        'confirm_void' => true,
    ])->assertOk();

    $replacement = ManifestLoad::query()->findOrFail($response->json('manifest_load.id'));

    expect($replacement->id)->not->toBe($original->id)
        ->and($replacement->template_version)->toBe('v3')
        ->and($replacement->content_snapshot['arrived_at'])->toBe('2026-11-12T15:00:00Z')
        ->and($replacement->content_snapshot['arrived_at'])->toBe($original->fresh()->content_snapshot['arrived_at']);
});

test('FR-013: GET /manifest-loads/{id} expone arrived_at de la instantánea', function () {
    $manifest = arriveThenCollect($this, $this->m->pickupA);

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")
        ->assertOk()
        ->assertJsonPath('manifest_load.arrived_at', '2026-11-12T15:00:00Z');
});

test('data-model §4: un manifiesto v2 existente queda intacto (hash igual) y su arrived_at es null', function () {
    $schedule = TransportSchedule::query()->findOrFail($this->m->pickupB->transport_schedule_id);
    $manifest = ManifestLoadIssuer::createDraft($schedule);
    $v2Snapshot = collect(ManifestLoadIssuer::buildSnapshot($manifest))->except('arrived_at')->replace(['template_version' => 'v2', 'timezone' => 'America/Lima'])->all();
    $v2Hash = ManifestLoadCanonical::contentHash($v2Snapshot);
    $manifest->forceFill([
        'content_snapshot' => $v2Snapshot,
        'content_hash' => $v2Hash,
        'template_version' => 'v2',
        'manifest_status_id' => ManifestStatus::query()->where('code', 'GENERATED')->value('id'),
    ])->save();

    // Actividad posterior del recorrido con plantilla v3.
    arriveThenCollect($this, $this->m->pickupA);

    $fresh = $manifest->fresh();

    expect($fresh->template_version)->toBe('v2')
        ->and($fresh->content_hash)->toBe($v2Hash)
        ->and(ManifestLoadCanonical::contentHash($fresh->content_snapshot))->toBe($v2Hash)
        ->and($fresh->content_snapshot)->not->toHaveKey('arrived_at')
        ->and($fresh->content_snapshot['timezone'])->toBe('America/Lima');

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")
        ->assertOk()
        ->assertJsonPath('manifest_load.arrived_at', null);
});
