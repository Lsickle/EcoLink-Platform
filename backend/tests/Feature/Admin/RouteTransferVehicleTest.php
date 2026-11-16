<?php

use App\Models\ManifestUnload;
use App\Models\ManifestUnloadSignature;
use App\Models\TransportRoute;
use App\Models\TransportRouteSegment;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\ManifestUnloadPdfRenderer;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 016 (US3, T010; decisión 2, FR-010, FR-011; research R5; contracts
// "Cambios en respuestas existentes"): transbordo en plena ruta. Los
// manifiestos de cargue firmados no cambian (su huella y su PDF se conservan)
// y su detalle muestra el transbordo como anexo (`transfers`); lo que se
// genera después, incluido el MDE, sale con el vehículo y el conductor
// nuevos, y el snapshot del MDE menciona el transbordo.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
    $this->route = $this->m->route;
    $this->replacement = Vehicle::factory()->create(['organization_id' => $this->s->gestor->id, 'max_load_capacity' => 5000, 'capacity_unit' => 'KG']);
});

afterEach(fn () => Carbon::setTestNow());

/** Transbordo al vehículo de reemplazo con el otro conductor, en un minuto posterior. */
function rtvTransfer($test, int $minutes = 10): TestResponse
{
    Carbon::setTestNow(now()->addMinutes($minutes)->startOfSecond());
    $route = $test->route->fresh();

    return $test->actingAs($test->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/reassign", [
        'expected_version' => $route->version,
        'vehicle_id' => $test->replacement->id,
        'transport_personnel_id' => $test->s->otherDriver->id,
        'reason' => 'Vehículo varado en la vía',
    ])->assertOk();
}

function rtvTransferSegment(TransportRoute $route): TransportRouteSegment
{
    return TransportRouteSegment::query()->where('transport_route_id', $route->id)->where('kind', TransportRouteSegment::KIND_TRANSFER)->sole();
}

function rtvDetail($test, int $manifestId, ?User $actor = null): TestResponse
{
    return $test->actingAs($actor ?? $test->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifestId}")->assertOk();
}

test('decisión 2 / R5: EJEC con cambio de vehículo crea un tramo TRANSFER con el vehículo y el conductor nuevos', function () {
    rtvTransfer($this)->assertJsonPath('collection_route.segments.1.kind', 'TRANSFER');

    $segment = rtvTransferSegment($this->route);
    expect((int) $segment->vehicle_id)->toBe($this->replacement->id)
        ->and((int) $segment->transport_personnel_id)->toBe($this->s->otherDriver->id)
        ->and($segment->sequence)->toBe(2);
});

test('decisión 2 / R5: el manifiesto firmado conserva su huella y su detalle muestra transfers; uno generado después no', function () {
    $signed = $this->m->signBoth($this->m->collect($this->m->pickupA));
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->m->pickupA);
    $before = $signed->only(['document_hash', 'content_hash', 'pdf_sha256', 'pdf_file_id', 'version']);
    $snapshotBefore = $signed->content_snapshot;

    rtvDetail($this, $signed->id)->assertJsonPath('manifest_load.transfers', []);

    rtvTransfer($this);
    $segment = rtvTransferSegment($this->route);

    $fresh = $signed->fresh();
    expect($fresh->only(['document_hash', 'content_hash', 'pdf_sha256', 'pdf_file_id', 'version']))->toBe($before)
        ->and($fresh->content_snapshot)->toBe($snapshotBefore)
        ->and($fresh->vehicle_id)->toBe($this->s->vehicle->id)
        ->and($fresh->content_snapshot)->not->toHaveKey('transfers');

    $response = rtvDetail($this, $signed->id)
        ->assertJsonPath('manifest_load.vehicle.plate_number', $this->s->vehicle->plate_number)
        ->assertJsonCount(1, 'manifest_load.transfers')
        ->assertJsonPath('manifest_load.transfers.0.from_plate', $this->s->vehicle->plate_number)
        ->assertJsonPath('manifest_load.transfers.0.to_plate', $this->replacement->plate_number)
        ->assertJsonPath('manifest_load.transfers.0.at', $segment->started_at->toJSON())
        ->assertJsonPath('manifest_load.transfers.0.new_driver_name', $this->s->otherDriver->person->full_name);
    expect($response->json('manifest_load.preview'))->toBeNull()
        // Aclaración 10: el anexo no lleva el motivo, para ningún actor.
        ->and($response->json('manifest_load.transfers.0'))->not->toHaveKey('reason');

    // El Generador del manifiesto también ve el anexo, sin el motivo (aclaración 10).
    $generatorView = rtvDetail($this, $signed->id, $this->s->generatorAUser)->assertJsonCount(1, 'manifest_load.transfers');
    expect($generatorView->json('manifest_load.transfers.0'))->not->toHaveKey('reason')
        ->and($generatorView->getContent())->not->toContain('Vehículo varado en la vía');

    // Generado después del transbordo: sale con el vehículo nuevo y sin anexo.
    Carbon::setTestNow(now()->addMinutes(10));
    $after = $this->m->collect($this->m->pickupB);
    expect($after->vehicle_id)->toBe($this->replacement->id)
        ->and($after->transport_personnel_id)->toBe($this->s->otherDriver->id)
        ->and($after->content_snapshot['vehicle']['plate_number'] ?? null)->toBe($this->replacement->plate_number);
    rtvDetail($this, $after->id)->assertJsonPath('manifest_load.transfers', []);
});

test('decisión 2 / R5 y aclaración 10: el MDE usa el vehículo y el conductor nuevos y su snapshot trae transfers sin motivo; el PDF lo menciona', function () {
    $this->m->signBoth($this->m->collect($this->m->pickupA, [100]));
    ManifestLoadScenario::departAll($this, $this->s->gestorUser, $this->m->pickupA);

    rtvTransfer($this);
    $segment = rtvTransferSegment($this->route);

    Carbon::setTestNow(now()->addMinutes(10));
    $manifestB = $this->m->signBoth($this->m->collect($this->m->pickupB));
    expect($manifestB->vehicle_id)->toBe($this->replacement->id);
    ManifestLoadScenario::departAll($this, $this->s->otherDriverUser, $this->m->pickupB);

    $this->r->declare($this->m->unload)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);
    $this->r->weigh($reception)->assertOk();

    $mde = ManifestUnload::query()->where('transport_route_stop_id', $this->m->unload->id)->where('is_active', true)->sole();
    expect((int) $mde->vehicle_id)->toBe($this->replacement->id)
        ->and((int) $mde->transport_personnel_id)->toBe($this->s->otherDriver->id)
        ->and($mde->content_snapshot['vehicle']['plate_number'])->toBe($this->replacement->plate_number)
        ->and($mde->content_snapshot['driver']['full_name'])->toBe($this->s->otherDriver->person->full_name)
        // jsonb no conserva el orden de las claves.
        ->and($mde->content_snapshot['transfers'])->toEqual([[
            'from_plate' => $this->s->vehicle->plate_number,
            'to_plate' => $this->replacement->plate_number,
            'at' => $segment->started_at->utc()->format('Y-m-d\TH:i:s\Z'),
            'new_driver_name' => $this->s->otherDriver->person->full_name,
        ]]);

    $html = ManifestUnloadPdfRenderer::renderHtml($mde->content_snapshot, [], str_repeat('a', 64));
    expect($html)->toContain('Transbordo')
        ->and($html)->toContain(e($this->s->vehicle->plate_number))
        ->and($html)->not->toContain(e('Vehículo varado en la vía'))
        ->and($html)->not->toContain('Motivo')
        // El snapshot cambió de forma (sin motivo): plantilla v2.
        ->and($mde->template_version)->toBe('v2')
        ->and($mde->content_snapshot['template_version'])->toBe('v2');
});

test('decisión 2: sin transbordo el MDE trae transfers vacío y el PDF no tiene la sección', function () {
    $this->r->loadOnlyA(100);
    $this->r->declare($this->m->unload)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);
    $this->r->weigh($reception)->assertOk();

    $mde = $reception->fresh()->manifestUnload()->first();
    expect($mde->content_snapshot['transfers'])->toBe([])
        ->and(ManifestUnloadPdfRenderer::renderHtml($mde->content_snapshot, [], str_repeat('a', 64)))->not->toContain('Transbordo');
});

test('decisión 2 / FR-012: la recepción declarada antes del transbordo sigue y la tripulación nueva firma el MDE; la que sale no', function () {
    $this->r->loadOnlyA(100);
    $this->r->declare($this->m->unload, [], $this->s->driverUser)->assertOk();
    $reception = $this->r->receptionFor($this->m->unload);
    $declaredVersion = $reception->version;

    rtvTransfer($this);

    expect($reception->fresh()->version)->toBe($declaredVersion);
    $this->r->weigh($reception)->assertOk();
    $mde = $reception->fresh()->manifestUnload()->first();
    expect((int) $mde->vehicle_id)->toBe($this->replacement->id)
        ->and($mde->content_snapshot['transfers'])->toHaveCount(1);

    $this->r->signAsReceiver($reception)->assertOk();
    $this->r->signAsCarrier($reception, $this->s->driverUser)->assertForbidden();
    $this->r->signAsCarrier($reception, $this->s->otherDriverUser)->assertOk()
        ->assertJsonPath('manifest_unload.status.code', 'SIGNED')
        ->assertJsonPath('manifest_unload.signatures.1.signer_capacity', 'CONDUCTOR');

    expect(ManifestUnloadSignature::query()->where('signer_role', 'CARRIER')->sole()->person_id)->toBe($this->s->otherDriver->person_id)
        ->and($reception->fresh()->status)->toBe('CLOSED');
});

test('aclaración 10: el motivo queda en segments para el transportador; el Generador no ve el recorrido', function () {
    rtvTransfer($this);
    $route = $this->route->fresh();

    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertOk()
        ->assertJsonPath('collection_route.segments.1.reason', 'Vehículo varado en la vía');

    $this->actingAs($this->s->generatorAUser)->getJson("/api/admin/collection-routes/{$route->id}")->assertForbidden();
});
