<?php

use App\Models\TransportRouteCheckpoint;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US1, T016, FR-024, FR-015, contracts §2): marcas en
// `collection_route`: `start_departure` y, por parada, `checkpoints` y
// `permissions.can_arrive/can_depart`.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    Carbon::setTestNow('2026-11-12 12:05:10');
    $this->m = ManifestLoadScenario::make($this);
});

afterEach(fn () => Carbon::setTestNow());

function cpShow($test): array
{
    return $test->actingAs($test->m->s->gestorUser)->getJson("/api/admin/collection-routes/{$test->m->route->id}")->assertOk()->json('collection_route');
}

function cpUserName(User $user): ?string
{
    return $user->person?->full_name ?? $user->username;
}

test('FR-024 / contracts §2: start_departure con id, hora, quién y source', function () {
    $user = $this->m->s->gestorUser;
    $start = TransportRouteCheckpoint::query()->where('transport_route_id', $this->m->route->id)->whereNull('transport_route_stop_id')->sole();

    expect(cpShow($this)['start_departure'])->toBe([
        'id' => $start->id,
        'recorded_at' => '2026-11-12T12:05:10.000000Z',
        'recorded_by' => ['id' => $user->id, 'name' => cpUserName($user)],
        'source' => 'USER',
        // Spec 014 (US4): la única marca vigente, anulable por LOGÍSTICA.
        'can_void' => true,
    ]);
});

test('FR-024: por parada llegada, salida, tiempo en el punto, anuladas y permisos', function () {
    $user = $this->m->s->gestorUser;

    // Antes de llegar: puede llegar, no salir.
    $route = cpShow($this);
    expect($route['stops'][0]['checkpoints'])->toBe(['arrival' => null, 'departure' => null, 'dwell_seconds' => null, 'voided' => []])
        ->and($route['stops'][0]['permissions'])->toMatchArray(['can_arrive' => true, 'can_depart' => false]);

    Carbon::setTestNow('2026-11-12 12:30:00');
    $this->m->arrive($this->m->pickupB)->assertOk();
    $route = cpShow($this);
    expect($route['stops'][1]['checkpoints']['arrival'])->toMatchArray(['recorded_at' => '2026-11-12T12:30:00.000000Z', 'recorded_by' => ['id' => $user->id, 'name' => cpUserName($user)], 'source' => 'USER'])
        ->and($route['stops'][1]['permissions'])->toMatchArray(['can_arrive' => false, 'can_depart' => false]);

    $this->actingAs($user)->postJson("/api/admin/collection-routes/{$this->m->route->id}/stops/{$this->m->pickupB->id}/not-collected", [
        'expected_version' => $this->m->route->fresh()->version, 'reason' => 'Cerrado.',
    ])->assertOk();
    expect(cpShow($this)['stops'][1]['permissions'])->toMatchArray(['can_arrive' => false, 'can_depart' => true]);

    Carbon::setTestNow('2026-11-12 12:51:00');
    $this->m->depart($this->m->pickupB)->assertOk();

    // Una llegada anulada en el historial (FR-015).
    $voider = $this->m->s->staffUser();
    $voided = TransportRouteCheckpoint::factory()->voided('Se marcó en el punto equivocado.')->create([
        'transport_route_id' => $this->m->route->id, 'transport_route_stop_id' => $this->m->pickupA->id,
        'checkpoint_type' => 'ARRIVAL', 'recorded_at' => '2026-11-12 12:20:00', 'recorded_by' => $user->id,
        'voided_at' => '2026-11-12 12:25:00', 'voided_by' => $voider->id,
    ]);

    $route = cpShow($this);
    expect($route['stops'][1]['checkpoints']['departure']['recorded_at'])->toBe('2026-11-12T12:51:00.000000Z')
        ->and($route['stops'][1]['checkpoints']['dwell_seconds'])->toBe(1260)
        ->and($route['stops'][1]['permissions'])->toMatchArray(['can_arrive' => false, 'can_depart' => false])
        ->and($route['stops'][0]['checkpoints']['arrival'])->toBeNull()
        ->and($route['stops'][0]['checkpoints']['voided'])->toBe([[
            'id' => $voided->id,
            'checkpoint_type' => 'ARRIVAL',
            'recorded_at' => '2026-11-12T12:20:00.000000Z',
            'recorded_by' => ['id' => $user->id, 'name' => cpUserName($user)],
            'voided_at' => '2026-11-12T12:25:00.000000Z',
            'voided_by' => ['id' => $voider->id, 'name' => cpUserName($voider)],
            'void_reason' => 'Se marcó en el punto equivocado.',
        ]]);
});

test('contracts §2: una marca BACKFILL lleva recorded_by null', function () {
    TransportRouteCheckpoint::factory()->backfill()->create([
        'transport_route_id' => $this->m->route->id, 'transport_route_stop_id' => $this->m->pickupA->id, 'checkpoint_type' => 'ARRIVAL',
    ]);

    expect(cpShow($this)['stops'][0]['checkpoints']['arrival'])->toMatchArray(['recorded_by' => null, 'source' => 'BACKFILL']);
});

test('FR-024: sin N+1 -- las consultas no crecen con las marcas', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    DB::enableQueryLog();
    cpShow($this);
    $withOne = count(DB::getQueryLog());

    $this->m->arrive($this->m->pickupB)->assertOk();
    $this->m->arrive($this->m->unload)->assertOk();
    DB::flushQueryLog();
    cpShow($this);
    $withThree = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($withThree)->toBe($withOne);
});
