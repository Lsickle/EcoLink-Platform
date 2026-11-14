<?php

use App\Models\ManifestLoad;
use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use App\Models\TransportScheduleItem;
use App\Models\TransportStatus;
use App\Models\User;
use App\Policies\ManifestLoadPolicy;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (US3, T033, FR-022, FR-022b, FR-023, research R7): el
// Conductor/Auxiliar ejecuta en el punto SOLO su recorrido y firma o ve
// solo los manifiestos de sus recorridos.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    // Recorrido En ruta del Gestor: conductor = driver, auxiliar = assistant.
    $this->m = ManifestLoadScenario::make($this);
    $this->conductor = caeLinked($this->m->s->driver);
    $this->auxiliar = caeLinked($this->m->s->assistant);
    // Misma organización, ficha no asignada a este recorrido.
    $this->outsider = caeLinked($this->m->s->otherDriver);
});

/** Spec 014 (T066): la cuenta que el escenario ya ligó a la ficha (misma persona). */
function caeLinked(TransportPersonnel $personnel): User
{
    return $personnel->fresh()->user ?? CollectionRouteScenario::crewAccount($personnel);
}

function caePost($test, User $actor, TransportRouteStop $stop, string $action, array $body = [])
{
    $route = $stop->transportRoute()->first();

    return $test->actingAs($actor)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/{$action}", [
        'expected_version' => $route->version, ...$body,
    ]);
}

test('FR-022: el conductor registra la salida del inicio de su recorrido Confirmado', function () {
    $s = CollectionRouteScenario::make($this);
    $conductor = caeLinked($s->driver);
    $route = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ])));
    $outsider = caeLinked($s->otherDriver);

    $s->depart($this, $outsider, $route)->assertForbidden();
    $s->depart($this, $conductor, $route)->assertOk()->assertJsonPath('collection_route.status.code', 'EJEC');
});

test('FR-022 / FR-022b: en su recorrido el conductor llega, marca Recogido con cantidades, toma las dos firmas, sale, marca No recogido y Descargado y finaliza', function () {
    $m = $this->m;

    caePost($this, $this->conductor, $m->pickupA, 'arrive')->assertOk();
    $item = TransportScheduleItem::query()->where('transport_schedule_id', $m->pickupA->transport_schedule_id)->where('is_active', true)->firstOrFail();
    caePost($this, $this->conductor, $m->pickupA, 'collect', ['items' => [['transport_schedule_item_id' => $item->id, 'actual_quantity' => 95.5]]])->assertOk();
    expect((float) $item->fresh()->actual_quantity)->toBe(95.5);

    $manifest = $m->manifestFor($m->pickupA);
    $this->actingAs($this->conductor)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk()
        ->assertJsonPath('manifest_load.permissions.signable_roles', ['GENERATOR_REPRESENTATIVE', 'DRIVER']);

    $m->signAsRepresentative($manifest, $this->conductor)->assertOk();
    $m->signAsDriver($manifest, $this->conductor)->assertOk()->assertJsonPath('manifest_load.status.code', 'SIGNED');
    expect($manifest->fresh()->driver_signer_person_id)->toBe($m->s->driver->person_id);
    $this->actingAs($this->conductor)->get("/api/admin/manifest-loads/{$manifest->id}/pdf")->assertOk();

    caePost($this, $this->conductor, $m->pickupA, 'depart')->assertOk();

    // El auxiliar también ejecuta.
    caePost($this, $this->auxiliar, $m->pickupB, 'arrive')->assertOk();
    caePost($this, $this->auxiliar, $m->pickupB, 'not-collected', ['reason' => 'Sede cerrada'])->assertOk();
    caePost($this, $this->auxiliar, $m->pickupB, 'depart')->assertOk();

    caePost($this, $this->conductor, $m->unload, 'arrive')->assertOk();
    // Spec 015 (FR-016, T012): el conductor abre la recepción del punto y la cierra.
    UnloadReceptionScenario::unload($this, $m->unload, $this->conductor);
    caePost($this, $this->conductor, $m->unload, 'depart')->assertOk()->assertJsonPath('collection_route.status.code', 'FIN');
});

test('FR-022: las mismas acciones en un recorrido no asignado de su organización -> 403', function () {
    $m = $this->m;
    $item = TransportScheduleItem::query()->where('transport_schedule_id', $m->pickupA->transport_schedule_id)->firstOrFail();

    caePost($this, $this->outsider, $m->pickupA, 'arrive')->assertForbidden();
    caePost($this, $m->s->gestorUser, $m->pickupA, 'arrive')->assertOk();
    caePost($this, $this->outsider, $m->pickupA, 'collect', ['items' => [['transport_schedule_item_id' => $item->id, 'actual_quantity' => 1]]])->assertForbidden();
    caePost($this, $this->outsider, $m->pickupA, 'not-collected', ['reason' => 'Sede cerrada'])->assertForbidden();
    caePost($this, $this->outsider, $m->pickupA, 'depart')->assertForbidden();
    caePost($this, $this->outsider, $m->unload, 'unload')->assertForbidden();
    UnloadReceptionScenario::receptionResponse($this, $m->unload, $this->outsider)->assertForbidden();
});

test('FR-023: un conductor de otra organización -> 403 en ejecución y en el manifiesto', function () {
    $foreign = caeLinked($this->m->s->subgestorDriver);
    $manifest = $this->m->collect($this->m->pickupA);

    caePost($this, $foreign, $this->m->pickupB, 'arrive')->assertForbidden();
    $this->actingAs($foreign)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertForbidden();
    $this->m->signAsDriver($manifest, $foreign)->assertForbidden();
});

test('R7: ver, descargar o firmar un manifiesto de un recorrido no asignado -> 403', function () {
    $manifest = $this->m->collect($this->m->pickupA);

    $this->actingAs($this->outsider)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertForbidden();
    $this->m->signAsRepresentative($manifest, $this->outsider)->assertForbidden();
    $this->m->signAsDriver($manifest, $this->outsider)->assertForbidden();

    $policy = new ManifestLoadPolicy;
    expect($policy->signableRoles($this->outsider, $manifest))->toBe([])
        ->and($policy->recordSignature($this->conductor, $manifest, 'DRIVER'))->toBeTrue();

    $signed = $this->m->signBoth($manifest);
    $this->actingAs($this->outsider)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertForbidden();
    $this->actingAs($this->conductor)->get("/api/admin/manifest-loads/{$signed->id}/pdf")->assertOk();
});

test('R7: el listado de manifiestos se acota a los recorridos asignados', function () {
    $s = $this->m->s;
    $manifestA = $this->m->collect($this->m->pickupA);

    // Otro recorrido del Gestor, con la ficha del "outsider" como conductor.
    $request = $s->approvedRequest($s->generatorA, $s->branchA, 'DIRECT', [['KG', 50]]);
    $other = $s->confirmRoute($this, $s->gestorUser, $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($request),
        $s->unloadPayload($s->plant1),
    ], ['transport_personnel_id' => $s->otherDriver->id, 'assistant_personnel_id' => null, 'departure_at' => now()->addDays(2)->setTime(12, 0)->toIso8601ZuluString()])));
    $s->depart($this, $s->gestorUser, $other)->assertOk();
    $otherPickup = TransportRouteStop::query()->where('transport_route_id', $other->id)->orderBy('stop_sequence')->firstOrFail();
    $manifestOther = $this->m->collect($otherPickup);

    $ids = fn (User $actor) => collect($this->actingAs($actor)->getJson('/api/admin/manifest-loads')->assertOk()->json('data'))->pluck('id')->all();

    expect($ids($this->conductor))->toBe([$manifestA->id])
        ->and($ids($this->auxiliar))->toBe([$manifestA->id])
        ->and($ids($this->outsider))->toBe([$manifestOther->id])
        ->and($ids($s->gestorUser))->toEqualCanonicalizing([$manifestA->id, $manifestOther->id])
        ->and($ids(actorWithSeededRoles(['CONDUCTOR_AUXILIAR'], $s->gestor->id)))->toBe([]);

    // El Generador no cambia: ve los suyos.
    expect($ids($s->generatorAUser))->toEqualCanonicalizing([$manifestA->id, $manifestOther->id]);
});

test('R7: cambiar el conductor del recorrido quita el acceso al manifiesto', function () {
    $manifest = $this->m->collect($this->m->pickupA);
    $this->actingAs($this->conductor)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk();

    TransportRoute::query()->whereKey($this->m->route->id)->update(['transport_personnel_id' => $this->m->s->otherDriver->id]);

    $this->actingAs($this->conductor)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertForbidden();
    $this->actingAs($this->outsider)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk();
    expect(ManifestLoad::query()->whereKey($manifest->id)->exists())->toBeTrue();
});

test('T038a / aclaración 22: el Conductor/Auxiliar ve los manifiestos de sus recorridos solo en CONF, EJEC o FIN', function (string $code, bool $visible) {
    $manifest = $this->m->collect($this->m->pickupA);
    $this->m->route->forceFill([
        'transport_status_id' => TransportStatus::query()->where('code', $code)->value('id'),
        ...($code === 'FIN' ? ['finished_at' => now()] : []),
    ])->save();
    $ids = fn (User $actor) => collect($this->actingAs($actor)->getJson('/api/admin/manifest-loads')->assertOk()->json('data'))->pluck('id')->all();

    foreach ([$this->conductor, $this->auxiliar] as $actor) {
        $show = $this->actingAs($actor)->getJson("/api/admin/manifest-loads/{$manifest->id}");
        $visible ? $show->assertOk() : $show->assertForbidden();
        $visible ? expect($ids($actor))->toBe([$manifest->id]) : expect($ids($actor))->toBe([]);
        expect(ManifestLoadPolicy::withinAssignment($actor, $manifest->fresh()))->toBe($visible);
    }

    // Logística no cambia.
    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk();
})->with([
    'BOR' => ['BOR', false],
    'CONF' => ['CONF', true],
    'EJEC' => ['EJEC', true],
    'FIN' => ['FIN', true],
    'CANC' => ['CANC', false],
]);

test('T049b / aclaración 27: los manifiestos de un recorrido FIN se ven 30 días desde la finalización', function (int $daysAgo, bool $visible) {
    $this->travelTo(now()->startOfMinute());
    $manifest = $this->m->collect($this->m->pickupA);
    $this->m->route->forceFill([
        'transport_status_id' => TransportStatus::query()->where('code', 'FIN')->value('id'),
        'finished_at' => now()->subDays($daysAgo)->subMinutes($visible ? 0 : 1),
    ])->save();
    $ids = fn (User $actor) => collect($this->actingAs($actor)->getJson('/api/admin/manifest-loads')->assertOk()->json('data'))->pluck('id')->all();

    foreach ([$this->conductor, $this->auxiliar] as $actor) {
        $show = $this->actingAs($actor)->getJson("/api/admin/manifest-loads/{$manifest->id}");
        $visible ? $show->assertOk() : $show->assertForbidden();
        $pdf = $this->actingAs($actor)->get("/api/admin/manifest-loads/{$manifest->id}/pdf");
        $visible ? expect($pdf->status())->not->toBe(403) : $pdf->assertForbidden();
        expect($ids($actor))->toBe($visible ? [$manifest->id] : [])
            ->and(ManifestLoadPolicy::withinAssignment($actor, $manifest->fresh()))->toBe($visible);
    }

    $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/manifest-loads/{$manifest->id}")->assertOk();
    expect($ids($this->m->s->gestorUser))->toContain($manifest->id);
})->with([
    'hace 29 días' => [29, true],
    'justo 30 días' => [30, true],
    'pasados 30 días' => [30, false],
]);
