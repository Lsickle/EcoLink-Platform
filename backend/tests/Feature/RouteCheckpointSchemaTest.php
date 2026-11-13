<?php

use App\Models\TransportRoute;
use App\Models\TransportRouteCheckpoint;
use App\Models\TransportRouteStop;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 014 (data-model §1, research R1/R2, T002): tabla de marcas de paso
// `transport_route_checkpoints` y su trigger de solo inserción (FR-003,
// FR-004, FR-005, RN-187).

/** @return array<string, mixed> */
function rcsRow(TransportRoute $route, ?TransportRouteStop $stop, string $type, array $overrides = []): array
{
    return array_replace([
        'tenant_organization_id' => $route->organization_id,
        'transport_route_id' => $route->id,
        'transport_route_stop_id' => $stop?->id,
        'checkpoint_type' => $type,
        'recorded_at' => now(),
        'recorded_by' => User::factory()->create()->id,
        'created_at' => now(),
    ], $overrides);
}

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function rcsFails(callable $statement): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class);
}

beforeEach(function () {
    $this->route = TransportRoute::factory()->create();
    $this->stop = TransportRouteStop::factory()->create(['transport_route_id' => $this->route->id]);
});

test('data-model §1: columnas de transport_route_checkpoints (FR-003, RN-184, RN-185)', function () {
    expect(Schema::hasColumns('transport_route_checkpoints', [
        'id', 'uuid', 'tenant_organization_id', 'transport_route_id', 'transport_route_stop_id', 'checkpoint_type',
        'recorded_at', 'recorded_by', 'source', 'sync_status', 'device_captured_at', 'offline_integrity_hash',
        'voided_at', 'voided_by', 'void_reason', 'created_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('transport_route_checkpoints', 'updated_at'))->toBeFalse();

    $id = DB::table('transport_route_checkpoints')->insertGetId(rcsRow($this->route, $this->stop, 'ARRIVAL'));
    $row = DB::table('transport_route_checkpoints')->find($id);

    expect($row->uuid)->not->toBeNull()
        ->and($row->source)->toBe('USER')
        ->and($row->sync_status)->toBe('SYNCED');

    $index = DB::selectOne("SELECT indexdef FROM pg_indexes WHERE tablename = 'transport_route_checkpoints' AND indexdef LIKE '%(transport_route_id, recorded_at)%'");
    expect($index)->not->toBeNull();
});

test('data-model §1: CHECKs de tipo, origen, punto de inicio, autor y anulación', function () {
    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'PASS')));
    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'ARRIVAL', ['source' => 'GPS'])));
    // Sin autor solo con BACKFILL.
    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'ARRIVAL', ['recorded_by' => null])));
    // Anulación incompleta.
    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'ARRIVAL', ['voided_at' => now()])));

    DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'ARRIVAL', ['source' => 'BACKFILL', 'recorded_by' => null]));

    expect(DB::table('transport_route_checkpoints')->count())->toBe(1);
});

test('FR-001: el punto de inicio (parada NULL) solo admite salida', function () {
    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, null, 'ARRIVAL')));

    DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, null, 'DEPARTURE'));

    expect(DB::table('transport_route_checkpoints')->whereNull('transport_route_stop_id')->count())->toBe(1);
});

test('FR-005: una sola marca vigente por punto y tipo; tras anular se admite una nueva', function () {
    $id = DB::table('transport_route_checkpoints')->insertGetId(rcsRow($this->route, $this->stop, 'ARRIVAL'));

    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'ARRIVAL')));

    // Otro tipo en el mismo punto sí.
    DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'DEPARTURE'));

    // Punto de inicio: también una sola salida vigente (COALESCE(parada, 0)).
    DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, null, 'DEPARTURE'));
    rcsFails(fn () => DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, null, 'DEPARTURE')));

    $voider = User::factory()->create();
    DB::table('transport_route_checkpoints')->where('id', $id)->update(['voided_at' => now(), 'voided_by' => $voider->id, 'void_reason' => 'Error de marcación']);

    DB::table('transport_route_checkpoints')->insert(rcsRow($this->route, $this->stop, 'ARRIVAL'));

    expect(DB::table('transport_route_checkpoints')->where('checkpoint_type', 'ARRIVAL')->count())->toBe(2)
        ->and(DB::table('transport_route_checkpoints')->where('checkpoint_type', 'ARRIVAL')->whereNull('voided_at')->count())->toBe(1);
});

test('RN-187, FR-004: DELETE falla', function () {
    $id = DB::table('transport_route_checkpoints')->insertGetId(rcsRow($this->route, $this->stop, 'ARRIVAL'));

    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->delete());

    expect(DB::table('transport_route_checkpoints')->where('id', $id)->exists())->toBeTrue();
});

test('RN-187, FR-004: UPDATE de recorded_at, recorded_by o checkpoint_type falla', function () {
    $id = DB::table('transport_route_checkpoints')->insertGetId(rcsRow($this->route, $this->stop, 'ARRIVAL'));
    $other = User::factory()->create();

    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->update(['recorded_at' => now()->subHour()]));
    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->update(['recorded_by' => $other->id]));
    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->update(['checkpoint_type' => 'DEPARTURE']));
    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->update(['source' => 'BACKFILL']));
});

test('FR-014, RN-187: se anula una sola vez', function () {
    $id = DB::table('transport_route_checkpoints')->insertGetId(rcsRow($this->route, $this->stop, 'ARRIVAL'));
    $voider = User::factory()->create();

    DB::table('transport_route_checkpoints')->where('id', $id)->update(['voided_at' => now(), 'voided_by' => $voider->id, 'void_reason' => 'Primera']);

    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->update(['void_reason' => 'Segunda']));
    rcsFails(fn () => DB::table('transport_route_checkpoints')->where('id', $id)->update(['voided_at' => null, 'voided_by' => null, 'void_reason' => null]));

    expect(DB::table('transport_route_checkpoints')->find($id)->void_reason)->toBe('Primera');
});

test('T004: modelo TransportRouteCheckpoint, factory, scope active() y relaciones del recorrido y la parada', function () {
    $arrival = TransportRouteCheckpoint::factory()->create([
        'transport_route_id' => $this->route->id,
        'transport_route_stop_id' => $this->stop->id,
        'checkpoint_type' => TransportRouteCheckpoint::TYPE_ARRIVAL,
    ]);
    $voided = TransportRouteCheckpoint::factory()->voided()->create([
        'transport_route_id' => $this->route->id,
        'transport_route_stop_id' => $this->stop->id,
        'checkpoint_type' => TransportRouteCheckpoint::TYPE_DEPARTURE,
    ]);
    $start = TransportRouteCheckpoint::factory()->create([
        'transport_route_id' => $this->route->id,
        'transport_route_stop_id' => null,
        'checkpoint_type' => TransportRouteCheckpoint::TYPE_DEPARTURE,
    ]);

    expect($arrival->fresh()->source)->toBe(TransportRouteCheckpoint::SOURCE_USER)
        ->and($arrival->tenant_organization_id)->toBe($this->route->organization_id)
        ->and($arrival->recorded_at)->toBeInstanceOf(Carbon\CarbonInterface::class)
        ->and($arrival->route->is($this->route))->toBeTrue()
        ->and($arrival->stop->is($this->stop))->toBeTrue()
        ->and($arrival->recordedBy)->toBeInstanceOf(User::class)
        ->and($voided->voidedBy)->toBeInstanceOf(User::class)
        ->and($start->stop)->toBeNull();

    expect($this->route->checkpoints()->pluck('id')->all())->toEqualCanonicalizing([$arrival->id, $voided->id, $start->id])
        ->and($this->route->checkpoints()->active()->pluck('id')->all())->toEqualCanonicalizing([$arrival->id, $start->id])
        ->and($this->stop->checkpoints()->pluck('id')->all())->toEqualCanonicalizing([$arrival->id, $voided->id])
        ->and(TransportRouteCheckpoint::SOURCE_BACKFILL)->toBe('BACKFILL');
});
