<?php

use App\Models\ManifestLoad;
use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 014 (US1, T017, FR-026, aclaración 14, research R9): los recorridos
// En ruta o Finalizados al desplegar reciben las marcas faltantes con las
// horas que ya existen, como "completada al desplegar" (BACKFILL, sin autor).

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
});

function runCheckpointBackfill(): void
{
    $migration = include database_path('migrations/2026_11_13_000004_backfill_transport_route_checkpoints.php');
    $migration->up();
}

/** Recorrido "anterior a la spec": estado y horas, sin marcas. */
function legacyRoute(string $status, ?string $startedAt, array $stopStatuses): TransportRoute
{
    $route = TransportRoute::factory()->trip($status)->create(['started_at' => $startedAt]);

    foreach (array_values($stopStatuses) as $index => [$type, $executionStatus, $executedAt]) {
        $factory = $type === 'PICKUP' ? TransportRouteStop::factory()->pickup() : TransportRouteStop::factory()->unload();
        $factory->create([
            'transport_route_id' => $route->id, 'stop_sequence' => $index + 1,
            'execution_status' => $executionStatus, 'executed_at' => $executedAt,
        ]);
    }

    return $route;
}

function checkpointsOf(TransportRoute $route)
{
    return TransportRouteCheckpoint::query()->where('transport_route_id', $route->id)->orderBy('transport_route_stop_id')->orderBy('checkpoint_type')->get();
}

test('FR-026: EJEC y FIN reciben la salida del inicio (started_at) y llegada + salida (executed_at) por parada resuelta, BACKFILL sin autor', function () {
    $executing = legacyRoute('EJEC', '2026-11-01 12:00:00', [
        ['PICKUP', 'COLLECTED', '2026-11-01 13:00:00'],
        ['PICKUP', 'PENDING', null],
        ['UNLOAD', 'PENDING', null],
    ]);
    $finished = legacyRoute('FIN', '2026-11-02 12:00:00', [
        ['PICKUP', 'NOT_COLLECTED', '2026-11-02 13:00:00'],
        ['PICKUP', 'COLLECTED', '2026-11-02 14:00:00'],
        ['UNLOAD', 'UNLOADED', '2026-11-02 15:00:00'],
        ['UNLOAD', 'SKIPPED', '2026-11-02 13:00:00'],
    ]);

    runCheckpointBackfill();

    $executingMarks = checkpointsOf($executing);
    $firstStop = $executing->stops()->first();
    expect($executingMarks)->toHaveCount(3)
        ->and($executingMarks->every(fn ($c) => $c->source === 'BACKFILL' && $c->recorded_by === null && (int) $c->tenant_organization_id === (int) $executing->organization_id))->toBeTrue()
        ->and($executingMarks->whereNull('transport_route_stop_id')->sole()->recorded_at->toJSON())->toBe('2026-11-01T12:00:00.000000Z')
        ->and($executingMarks->where('transport_route_stop_id', $firstStop->id)->pluck('checkpoint_type')->sort()->values()->all())->toBe(['ARRIVAL', 'DEPARTURE'])
        ->and($executingMarks->where('transport_route_stop_id', $firstStop->id)->every(fn ($c) => $c->recorded_at->toJSON() === '2026-11-01T13:00:00.000000Z'))->toBeTrue();

    // 1 salida del inicio + 3 paradas resueltas x 2 (SKIPPED no recibe marcas).
    $finishedMarks = checkpointsOf($finished);
    expect($finishedMarks)->toHaveCount(7)
        ->and($finishedMarks->pluck('transport_route_stop_id')->filter()->unique()->count())->toBe(3);
});

test('FR-026: BOR, CONF y CANC no cambian', function () {
    $routes = [
        legacyRoute('BOR', null, [['PICKUP', 'PENDING', null]]),
        legacyRoute('CONF', null, [['PICKUP', 'PENDING', null]]),
        legacyRoute('CANC', '2026-11-01 12:00:00', [['PICKUP', 'COLLECTED', '2026-11-01 13:00:00']]),
    ];

    runCheckpointBackfill();

    foreach ($routes as $route) {
        expect(checkpointsOf($route))->toHaveCount(0);
    }
});

test('FR-026: idempotente -- correrlo dos veces no duplica y no toca marcas USER vigentes', function () {
    $legacy = legacyRoute('FIN', '2026-11-02 12:00:00', [['PICKUP', 'NOT_COLLECTED', '2026-11-02 13:00:00']]);
    // El recorrido del escenario ya salió con la regla nueva y tiene su marca USER.
    $userMarksBefore = checkpointsOf($this->m->route)->count();

    runCheckpointBackfill();
    runCheckpointBackfill();

    expect(checkpointsOf($legacy))->toHaveCount(3)
        ->and(checkpointsOf($this->m->route)->count())->toBe($userMarksBefore)
        ->and(checkpointsOf($this->m->route)->every(fn ($c) => $c->source === 'USER'))->toBeTrue();
});

test('FR-026: los manifiestos existentes conservan su content_hash', function () {
    $this->m->arrive($this->m->pickupA)->assertOk();
    $manifest = $this->m->collect($this->m->pickupA);
    $hashes = ManifestLoad::query()->pluck('content_hash', 'id')->all();
    $updatedAt = DB::table('manifest_loads')->pluck('updated_at', 'id')->all();

    runCheckpointBackfill();

    expect(ManifestLoad::query()->pluck('content_hash', 'id')->all())->toBe($hashes)
        ->and(DB::table('manifest_loads')->pluck('updated_at', 'id')->all())->toBe($updatedAt)
        ->and($manifest->fresh()->content_hash)->toBe($hashes[$manifest->id]);
});
