<?php

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Models\SecurityLog;
use App\Models\TransportRouteSegment;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 016 (US3, T011; aclaración 5, FR-012a; research R6; contracts
// "Firma remota del transportador"): un manifiesto de cargue generado y sin
// firmar al momento de un transbordo o de un cambio de conductor lo puede
// firmar Logística por el transportador de forma remota, a su nombre (amplía
// la aclaración 32 de la spec 014, que solo lo permitía en reemplazos). La
// tripulación vigente sigue firmando en sitio.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->s = $this->m->s;
    $this->route = $this->m->route;
});

afterEach(fn () => Carbon::setTestNow());

/** Reasigna En ruta (cambio de conductor o transbordo) en un minuto posterior. */
function mrsReassign($test, array $resources): void
{
    Carbon::setTestNow(now()->addMinutes(10)->startOfSecond());
    $route = $test->route->fresh();

    $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->version, 'reason' => 'Conductor incapacitado', ...$resources,
    ])->assertOk();
}

function mrsPendingCarrierSignature($test): ManifestLoad
{
    $manifest = $test->m->collect($test->m->pickupA);
    $test->m->signAsRepresentative($manifest, $test->s->driverUser)->assertOk();

    return $manifest->fresh();
}

test('aclaración 5: generado antes de un cambio de conductor -> Logística firma remota como transportador, a su nombre', function () {
    $manifest = mrsPendingCarrierSignature($this);

    mrsReassign($this, ['transport_personnel_id' => $this->s->otherDriver->id]);

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', ['DRIVER'])
        ->assertJsonPath('manifest_load.permissions.can_sign', true)
        ->assertJsonPath('manifest_load.signing_mode', 'REMOTE');

    $this->m->signAsDriver($manifest, $this->s->gestorUser, ['content_hash' => $manifest->content_hash])->assertOk()
        ->assertJsonPath('manifest_load.status.code', 'SIGNED')
        ->assertJsonPath('manifest_load.signatures.1.capture_mode', 'REMOTE');

    $signature = ManifestLoadSignature::query()->where('manifest_load_id', $manifest->id)->where('signer_role', 'DRIVER')->sole();
    expect($signature->person_id)->toBe($this->s->gestorUser->person_id)
        ->and($signature->recorded_by)->toBe($this->s->gestorUser->id)
        ->and($signature->signer_capacity)->toBeNull();
});

test('aclaración 18 (T020): la firma remota registra en la auditoría el tramo que la habilitó', function () {
    $manifest = mrsPendingCarrierSignature($this);

    mrsReassign($this, ['assistant_personnel_id' => null]);
    $segment = TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->where('kind', 'CREW_CHANGE')->sole();

    $this->m->signAsDriver($manifest, $this->s->gestorUser, ['content_hash' => $manifest->content_hash])->assertOk();

    $log = SecurityLog::query()->where('event_type', 'MANIFEST_LOAD_SIGNED')->latest('id')->first();
    expect($log->metadata['capture_mode'])->toBe('REMOTE')
        ->and($log->metadata['remote_enabled_by'])->toBe('segment')
        ->and($log->metadata['remote_enabled_by_segment_id'])->toBe($segment->id);
});

test('aclaración 18 (T020): la firma en sitio no registra tramo', function () {
    $manifest = mrsPendingCarrierSignature($this);
    $this->m->signAsDriver($manifest, $this->s->driverUser)->assertOk();

    $log = SecurityLog::query()->where('event_type', 'MANIFEST_LOAD_SIGNED')->latest('id')->first();
    expect($log->metadata)->not->toHaveKey('remote_enabled_by_segment_id');
});

test('aclaración 5: generado antes de un transbordo -> también admite la firma remota de Logística', function () {
    $manifest = mrsPendingCarrierSignature($this);
    $replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG']);

    mrsReassign($this, ['vehicle_id' => $replacement->id, 'transport_personnel_id' => $this->s->otherDriver->id]);

    $this->m->signAsDriver($manifest, $this->s->gestorUser, ['content_hash' => $manifest->content_hash])->assertOk()
        ->assertJsonPath('manifest_load.signatures.1.capture_mode', 'REMOTE');

    expect($manifest->fresh()->vehicle_id)->toBe($this->s->vehicle->id);
});

test('aclaración 5: la tripulación vigente sigue firmando en sitio el manifiesto generado antes; la que salió ya no firma', function () {
    $manifest = mrsPendingCarrierSignature($this);

    mrsReassign($this, ['transport_personnel_id' => $this->s->otherDriver->id]);

    $this->actingAs($this->s->otherDriverUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.signing_mode', 'ON_SITE');

    $this->m->signAsDriver($manifest, $this->s->driverUser)->assertForbidden();
    $this->m->signAsDriver($manifest, $this->s->otherDriverUser)->assertOk()
        ->assertJsonPath('manifest_load.signatures.1.capture_mode', 'ON_SITE')
        ->assertJsonPath('manifest_load.signatures.1.signer_capacity', 'CONDUCTOR');

    expect(ManifestLoadSignature::query()->where('manifest_load_id', $manifest->id)->where('signer_role', 'DRIVER')->sole()->person_id)
        ->toBe($this->s->otherDriver->person_id);
});

test('aclaración 5: generado después del tramo -> 422 REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED', function () {
    mrsReassign($this, ['transport_personnel_id' => $this->s->otherDriver->id]);

    Carbon::setTestNow(now()->addMinutes(10));
    $manifest = $this->m->collect($this->m->pickupA);
    $this->m->signAsRepresentative($manifest, $this->s->otherDriverUser)->assertOk();

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', [])
        ->assertJsonPath('manifest_load.permissions.can_sign', false);

    $this->m->signAsDriver($manifest, $this->s->gestorUser, ['content_hash' => $manifest->fresh()->content_hash])
        ->assertUnprocessable()->assertJsonPath('code', 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED');

    expect($manifest->fresh()->statusCode())->toBe('PARTIALLY_SIGNED');
});

test('aclaración 5: sin reasignación, el tramo START no habilita la firma remota en un original', function () {
    $manifest = mrsPendingCarrierSignature($this);

    $this->m->signAsDriver($manifest, $this->s->gestorUser, ['content_hash' => $manifest->content_hash])
        ->assertUnprocessable()->assertJsonPath('code', 'REMOTE_CARRIER_SIGNATURE_NOT_ALLOWED');
});

test('spec 014 (aclaración 32): el reemplazo sigue admitiendo la firma remota de Logística', function () {
    $original = $this->m->collect($this->m->pickupA);
    $route = $this->route->fresh();
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula de la sede corrigió el valor',
        'items' => $this->m->items($this->m->pickupA, 0.9),
        'confirm_void' => true,
    ])->assertOk();
    $replacement = $this->m->manifestFor($this->m->pickupA);
    expect($original->fresh()->replaced_by_manifest_load_id)->toBe($replacement->id);

    $this->m->signAsRepresentative($replacement, $this->s->driverUser)->assertOk();
    $this->m->signAsDriver($replacement, $this->s->gestorUser, ['content_hash' => $replacement->fresh()->content_hash])->assertOk()
        ->assertJsonPath('manifest_load.signatures.1.capture_mode', 'REMOTE');
});

test('aclaración 18 (revisión de código): en un reemplazo la auditoría registra remote_enabled_by "replacement" y no el tramo', function () {
    $this->m->collect($this->m->pickupA);
    $route = $this->route->fresh();
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$this->m->pickupA->id}/correct-quantities", [
        'expected_version' => $route->version,
        'reason' => 'Pesaje en báscula de la sede corrigió el valor',
        'items' => $this->m->items($this->m->pickupA, 0.9),
        'confirm_void' => true,
    ])->assertOk();
    $replacement = $this->m->manifestFor($this->m->pickupA);
    $this->m->signAsRepresentative($replacement, $this->s->driverUser)->assertOk();

    // Un tramo posterior a la generación del reemplazo: también lo habilitaría, pero lo habilita el reemplazo.
    mrsReassign($this, ['assistant_personnel_id' => null]);
    expect($replacement->fresh()->reassignmentSegmentEnablingRemoteSignature())->not->toBeNull();

    $this->m->signAsDriver($replacement, $this->s->gestorUser, ['content_hash' => $replacement->fresh()->content_hash])->assertOk()
        ->assertJsonPath('manifest_load.signatures.1.capture_mode', 'REMOTE');

    $log = SecurityLog::query()->where('event_type', 'MANIFEST_LOAD_SIGNED')->latest('id')->first();
    expect($log->metadata['capture_mode'])->toBe('REMOTE')
        ->and($log->metadata['remote_enabled_by'])->toBe('replacement')
        ->and($log->metadata)->not->toHaveKey('remote_enabled_by_segment_id');
});

test('N1 (revisión de seguridad, aclaración 18): la auditoría usa lo que decidió la firma dentro de la transacción, no un recálculo tras el commit', function () {
    $manifest = mrsPendingCarrierSignature($this);

    mrsReassign($this, ['assistant_personnel_id' => null]);
    $segment = TransportRouteSegment::query()->where('transport_route_id', $this->route->id)->where('kind', 'CREW_CHANGE')->sole();

    // Entre el commit de la firma y la auditoría la parada se traspasa a otro
    // recorrido (sin ese tramo): un recálculo ya no lo encontraría.
    $other = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->unloadPayload($this->s->plant1)]));
    ManifestLoadSignature::created(function () use ($other, $manifest) {
        DB::afterCommit(fn () => DB::table('transport_route_stops')->where('id', $manifest->transport_route_stop_id)->update(['transport_route_id' => $other->id]));
    });

    $this->m->signAsDriver($manifest, $this->s->gestorUser, ['content_hash' => $manifest->content_hash])->assertOk();

    $signature = ManifestLoadSignature::query()->where('manifest_load_id', $manifest->id)->where('signer_role', 'DRIVER')->sole();
    $log = SecurityLog::query()->where('event_type', 'MANIFEST_LOAD_SIGNED')->latest('id')->first();
    expect($manifest->fresh()->reassignmentSegmentEnablingRemoteSignature())->toBeNull()
        ->and($log->metadata['capture_mode'])->toBe($signature->capture_mode)
        ->and($log->metadata['remote_enabled_by'])->toBe('segment')
        ->and($log->metadata['remote_enabled_by_segment_id'])->toBe($segment->id);
});
