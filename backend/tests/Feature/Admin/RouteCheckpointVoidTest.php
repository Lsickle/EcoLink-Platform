<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SecurityLog;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Services\CollectionRouteEditor;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 014 (US4, T029, FR-014 a FR-018, research R5, contracts §1 "void"):
// anular una marca hecha por error, con motivo, en orden inverso y con las
// reglas de manifiesto y resultado.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 15:00:00 UTC');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

function vdMark(TransportRouteStop|int|null $stop, string $type): TransportRouteCheckpoint
{
    return TransportRouteCheckpoint::query()
        ->when($stop === null, fn ($query) => $query->whereNull('transport_route_stop_id'), fn ($query) => $query->where('transport_route_stop_id', $stop instanceof TransportRouteStop ? $stop->id : $stop))
        ->where('checkpoint_type', $type)->active()->sole();
}

function vdPost($test, TransportRouteStop $stop, string $action, array $body = [])
{
    $route = $test->m->route->fresh();

    return $test->actingAs($test->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/stops/{$stop->id}/{$action}", [
        'expected_version' => $route->version, ...$body,
    ]);
}

test('FR-014 / FR-015: anular con motivo deja voided_*, sube la versión, registra el evento y habilita registrar de nuevo', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    $version = $this->m->route->fresh()->version;
    Carbon::setTestNow('2026-11-12 15:10:00 UTC');

    $response = $this->m->voidCheckpoint($arrival->id, reason: 'Se marcó en el punto equivocado.')->assertOk();

    $voided = $arrival->fresh();
    expect($voided->voided_at->equalTo(Carbon::parse('2026-11-12 15:10:00 UTC')))->toBeTrue()
        ->and($voided->voided_by)->toBe($this->m->s->gestorUser->id)
        ->and($voided->void_reason)->toBe('Se marcó en el punto equivocado.')
        ->and($this->m->route->fresh()->version)->toBe($version + 1)
        ->and($response->json('collection_route.version'))->toBe($version + 1)
        ->and($response->json('collection_route.stops.1.checkpoints.arrival'))->toBeNull()
        ->and($response->json('collection_route.stops.1.permissions.can_arrive'))->toBeTrue();

    $log = SecurityLog::query()->where('event_type', 'COLLECTION_ROUTE_CHECKPOINT_VOIDED')->sole();
    expect($log->result)->toBe('SUCCESS')
        ->and($log->metadata['checkpoint_id'])->toBe($arrival->id)
        ->and($log->metadata['transport_route_id'])->toBe($this->m->route->id);

    // El botón vuelve a estar disponible: una nueva llegada vigente.
    $this->m->arrive($this->m->pickupB)->assertOk();
    expect(vdMark($this->m->pickupB, 'ARRIVAL')->id)->not->toBe($arrival->id);
});

test('FR-015: anular una salida permite registrarla de nuevo', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    vdPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->depart($this->m->pickupB)->assertOk();
    $departure = vdMark($this->m->pickupB, 'DEPARTURE');

    $this->m->voidCheckpoint($departure->id)->assertOk()
        ->assertJsonPath('collection_route.stops.1.checkpoints.departure', null)
        ->assertJsonPath('collection_route.stops.1.permissions.can_depart', true);

    $this->m->depart($this->m->pickupB)->assertOk();
    expect(vdMark($this->m->pickupB, 'DEPARTURE')->id)->not->toBe($departure->id);
});

test('FR-014: sin motivo, o con menos de 3 caracteres o más de 1000 -> 422 y la marca sigue vigente', function (?string $reason) {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    $route = $this->m->route->fresh();

    $body = ['expected_version' => $route->version];

    if ($reason !== null) {
        $body['reason'] = $reason;
    }

    $this->actingAs($this->m->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/checkpoints/{$arrival->id}/void", $body)
        ->assertUnprocessable()->assertJsonValidationErrors('reason');

    expect($arrival->fresh()->isVoided())->toBeFalse();
})->with([
    'sin motivo' => [null],
    'vacío' => [''],
    'corto' => ['ab'],
    'largo' => [str_repeat('x', 1001)],
]);

test('R5: sin transport_routes.void_checkpoint -> 403 aunque pueda ejecutar el recorrido', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    RolePermission::query()
        ->where('role_id', Role::query()->where('code', 'LOGÍSTICA')->value('id'))
        ->where('permission_id', Permission::query()->where('code', 'transport_routes.void_checkpoint')->value('id'))
        ->update(['is_active' => false]);

    $show = $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk();
    expect($show->json('collection_route.stops.1.checkpoints.arrival.can_void'))->toBeFalse();

    $this->m->voidCheckpoint($arrival->id)->assertForbidden();

    expect($arrival->fresh()->isVoided())->toBeFalse();
});

test('R5: un usuario de otra organización con el permiso -> 403', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');

    $this->m->voidCheckpoint($arrival->id, actor: $this->m->s->subgestorUser)->assertForbidden();

    expect($arrival->fresh()->isVoided())->toBeFalse();
});

test('contracts §1: una marca de otro recorrido -> 404', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    $other = TransportRoute::factory()->trip('EJEC')->create(['organization_id' => $this->m->s->gestor->id]);

    $this->m->voidCheckpoint($arrival->id, $other)->assertNotFound();

    expect($arrival->fresh()->isVoided())->toBeFalse();
});

test('FR-017: LATER_CHECKPOINT_EXISTS -- hay una marca vigente posterior en el recorrido (desempate por id con la misma hora)', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    $this->m->arrive($this->m->pickupB)->assertOk();
    $first = vdMark($this->m->pickupA, 'ARRIVAL');
    $later = vdMark($this->m->pickupB, 'ARRIVAL');
    expect($first->recorded_at->equalTo($later->recorded_at))->toBeTrue();

    $this->m->voidCheckpoint($first->id)->assertUnprocessable()
        ->assertJsonPath('code', 'LATER_CHECKPOINT_EXISTS')
        ->assertJsonPath('later_checkpoint.id', $later->id)
        ->assertJsonPath('later_checkpoint.checkpoint_type', 'ARRIVAL')
        ->assertJsonPath('later_checkpoint.transport_route_stop_id', $this->m->pickupB->id);

    // La salida del inicio tampoco, con marcas posteriores.
    $this->m->voidCheckpoint(vdMark(null, 'DEPARTURE')->id)->assertUnprocessable()->assertJsonPath('code', 'LATER_CHECKPOINT_EXISTS');

    // En orden inverso sí.
    $this->m->voidCheckpoint($later->id)->assertOk();
    $this->m->voidCheckpoint($first->id)->assertOk();

    expect($first->fresh()->isVoided())->toBeTrue();
});

test('FR-017: LATER_CHECKPOINT_EXISTS con horas distintas -- la marca posterior por recorded_at manda', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    Carbon::setTestNow('2026-11-12 15:30:00 UTC');
    $this->m->arrive($this->m->pickupA)->assertOk();

    $this->m->voidCheckpoint(vdMark($this->m->pickupB, 'ARRIVAL')->id)->assertUnprocessable()
        ->assertJsonPath('code', 'LATER_CHECKPOINT_EXISTS')
        ->assertJsonPath('later_checkpoint.id', vdMark($this->m->pickupA, 'ARRIVAL')->id);
});

test('FR-016: MANIFEST_EXISTS -- la llegada a un PICKUP con manifiesto remite a Corregir', function () {
    $manifest = $this->m->collect($this->m->pickupA, [120]);
    $arrival = vdMark($this->m->pickupA, 'ARRIVAL');

    $this->m->voidCheckpoint($arrival->id)->assertUnprocessable()
        ->assertJsonPath('code', 'MANIFEST_EXISTS')
        ->assertJsonPath('errors.checkpoint.0', "La llegada ya está en el manifiesto {$manifest->manifest_number}; use Corregir.")
        ->assertJsonPath('manifest_load.id', $manifest->id);

    expect($arrival->fresh()->isVoided())->toBeFalse();
});

test('FR-016 / aclaración 10: OUTCOME_EXISTS -- llegada a un No recogido con resultado', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    vdPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();

    $this->m->voidCheckpoint(vdMark($this->m->pickupB, 'ARRIVAL')->id)->assertUnprocessable()
        ->assertJsonPath('code', 'OUTCOME_EXISTS');
});

test('FR-016 / aclaración 10: OUTCOME_EXISTS -- llegada a un descargue Descargado', function () {
    $this->m->signBoth($this->m->collect($this->m->pickupA, [120]));
    $this->m->depart($this->m->pickupA)->assertOk();
    $this->m->arrive($this->m->pickupB)->assertOk();
    vdPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->depart($this->m->pickupB)->assertOk();
    $this->m->arrive($this->m->unload)->assertOk();
    // Spec 015 (FR-016, T012, T023): el descargue se cierra en la recepción del punto (declarar, pesar y firmar).
    UnloadReceptionScenario::unload($this, $this->m->unload, $this->m->s->gestorUser);

    $this->m->voidCheckpoint(vdMark($this->m->unload, 'ARRIVAL')->id)->assertUnprocessable()
        ->assertJsonPath('code', 'OUTCOME_EXISTS');
});

test('FR-016: la llegada a un descargue sin resultado sí se anula', function () {
    $this->m->arrive($this->m->unload)->assertOk();

    $this->m->voidCheckpoint(vdMark($this->m->unload, 'ARRIVAL')->id)->assertOk();
});

test('FR-017: ROUTE_CLOSED en un recorrido Finalizado o Cancelado', function (string $status) {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    $this->m->route->forceFill(['transport_status_id' => CollectionRouteEditor::statusId($status)])->save();

    $this->m->voidCheckpoint($arrival->id)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_CLOSED');

    expect($arrival->fresh()->isVoided())->toBeFalse();
})->with(['FIN', 'CANC']);

test('FR-017: ROUTE_CLOSED tras la salida del último punto (auto-finalizado)', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    vdPost($this, $this->m->pickupA, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->arrive($this->m->pickupB)->assertOk();
    vdPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    $this->m->depart($this->m->pickupA)->assertOk();
    $this->m->depart($this->m->pickupB)->assertOk()->assertJsonPath('collection_route.status.code', 'FIN');

    $this->m->voidCheckpoint(vdMark($this->m->pickupB, 'DEPARTURE')->id)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_CLOSED');
});

test('ALREADY_VOIDED: una marca ya anulada', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    $this->m->voidCheckpoint($arrival->id)->assertOk();

    $this->m->voidCheckpoint($arrival->id)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_VOIDED');
});

test('FR-018: anular la salida del inicio no cambia el estado (sigue EJEC) y se puede registrar de nuevo sin tocar started_at', function () {
    $start = vdMark(null, 'DEPARTURE');
    $startedAt = $this->m->route->fresh()->started_at;

    $this->m->voidCheckpoint($start->id)->assertOk()
        ->assertJsonPath('collection_route.status.code', 'EJEC')
        ->assertJsonPath('collection_route.start_departure', null);

    $route = $this->m->route->fresh();
    expect($route->statusCode())->toBe('EJEC')
        ->and($route->started_at->equalTo($startedAt))->toBeTrue();

    // Sin la salida del inicio no está En ruta: no se puede llegar.
    $this->m->arrive($this->m->pickupA)->assertUnprocessable()->assertJsonPath('code', 'ROUTE_NOT_EXECUTING');

    Carbon::setTestNow('2026-11-12 15:45:00 UTC');
    $version = $route->version;
    $this->m->depart(null)->assertOk()
        ->assertJsonPath('collection_route.status.code', 'EJEC')
        ->assertJsonPath('collection_route.start_departure.recorded_at', '2026-11-12T15:45:00.000000Z')
        ->assertJsonPath('collection_route.version', $version + 1);

    expect($this->m->route->fresh()->started_at->equalTo($startedAt))->toBeTrue()
        ->and(vdMark(null, 'DEPARTURE')->id)->not->toBe($start->id);

    // Con la salida vigente, un segundo start -> ALREADY_RECORDED.
    $this->m->depart(null)->assertUnprocessable()->assertJsonPath('code', 'ALREADY_RECORDED');
    $this->m->arrive($this->m->pickupA)->assertOk();
});

test('FR-015: la marca anulada aparece en voided[] con motivo, quién y cuándo', function () {
    $this->m->arrive($this->m->pickupB)->assertOk();
    $arrival = vdMark($this->m->pickupB, 'ARRIVAL');
    Carbon::setTestNow('2026-11-12 15:10:00 UTC');

    $response = $this->m->voidCheckpoint($arrival->id, reason: 'Se marcó en el punto equivocado.')->assertOk();

    expect($response->json('collection_route.stops.1.checkpoints.voided'))->toHaveCount(1)
        ->and($response->json('collection_route.stops.1.checkpoints.voided.0'))->toMatchArray([
            'id' => $arrival->id,
            'checkpoint_type' => 'ARRIVAL',
            'recorded_at' => '2026-11-12T15:00:00.000000Z',
            'voided_at' => '2026-11-12T15:10:00.000000Z',
            'void_reason' => 'Se marcó en el punto equivocado.',
        ])
        ->and($response->json('collection_route.stops.1.checkpoints.voided.0.voided_by.id'))->toBe($this->m->s->gestorUser->id);
});

test('contracts §2: can_void solo en la última marca vigente anulable', function () {
    $show = fn () => $this->actingAs($this->m->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk()->json('collection_route');

    expect($show()['start_departure']['can_void'])->toBeTrue();

    $this->m->arrive($this->m->pickupB)->assertOk();
    $route = $show();
    expect($route['start_departure']['can_void'])->toBeFalse()
        ->and($route['stops'][1]['checkpoints']['arrival']['can_void'])->toBeTrue();

    // Con resultado (No recogido) la llegada ya no es anulable.
    vdPost($this, $this->m->pickupB, 'not-collected', ['reason' => 'Cerrado.'])->assertOk();
    expect($show()['stops'][1]['checkpoints']['arrival']['can_void'])->toBeFalse();

    $this->m->depart($this->m->pickupB)->assertOk();
    $route = $show();
    expect($route['stops'][1]['checkpoints']['departure']['can_void'])->toBeTrue()
        ->and($route['stops'][1]['checkpoints']['arrival']['can_void'])->toBeFalse();

    // La llegada con manifiesto tampoco.
    $this->m->collect($this->m->pickupA, [120]);
    expect($show()['stops'][0]['checkpoints']['arrival']['can_void'])->toBeFalse();
});
