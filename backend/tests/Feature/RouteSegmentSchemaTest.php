<?php

use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteSegment;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 016 (data-model §1, research R1, T002): tramos del recorrido
// `transport_route_segments`, solo inserción (FR-011, decisión 2). Gap de
// esquema declarado: la tabla no está en `esquema-bd`.

/** @return array<string, mixed> */
function rssRow(TransportRoute $route, array $overrides = []): array
{
    return array_replace([
        'tenant_organization_id' => $route->organization_id,
        'transport_route_id' => $route->id,
        'sequence' => 1,
        'kind' => 'START',
        'vehicle_id' => $route->vehicle_id,
        'transport_personnel_id' => $route->transport_personnel_id,
        'assistant_personnel_id' => null,
        'started_at' => now(),
        'recorded_by' => User::factory()->create()->id,
        'reason' => null,
        'created_at' => now(),
    ], $overrides);
}

/** Ejecuta la sentencia en un savepoint para que el error no aborte la transacción del test. */
function rssFails(callable $statement): void
{
    expect(fn () => DB::transaction($statement))->toThrow(QueryException::class);
}

beforeEach(function () {
    $this->route = TransportRoute::factory()->trip('EJEC')->create();
});

test('data-model §1: columnas de transport_route_segments (FR-011)', function () {
    expect(Schema::hasColumns('transport_route_segments', [
        'id', 'uuid', 'tenant_organization_id', 'transport_route_id', 'sequence', 'kind', 'vehicle_id',
        'transport_personnel_id', 'assistant_personnel_id', 'started_at', 'recorded_by', 'reason', 'source', 'created_at',
    ]))->toBeTrue()
        ->and(Schema::hasColumn('transport_route_segments', 'updated_at'))->toBeFalse()
        ->and(Schema::hasColumn('transport_route_segments', 'deleted_at'))->toBeFalse();

    $id = DB::table('transport_route_segments')->insertGetId(rssRow($this->route));
    $row = DB::table('transport_route_segments')->find($id);

    expect($row->uuid)->not->toBeNull()
        ->and($row->source)->toBe('USER');
});

test('data-model §1: CHECKs de kind, source, motivo, autor y auxiliar distinto del conductor', function () {
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['kind' => 'DETOUR'])));
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['source' => 'GPS'])));
    // Sin motivo solo en START.
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['sequence' => 2, 'kind' => 'TRANSFER'])));
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['sequence' => 2, 'kind' => 'CREW_CHANGE'])));
    // Sin autor solo con BACKFILL.
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['recorded_by' => null])));
    // Auxiliar distinto del conductor.
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['assistant_personnel_id' => $this->route->transport_personnel_id])));
    // Conductor y vehículo obligatorios.
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['vehicle_id' => null])));
    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route, ['transport_personnel_id' => null])));

    DB::table('transport_route_segments')->insert(rssRow($this->route, ['source' => 'BACKFILL', 'recorded_by' => null]));
    DB::table('transport_route_segments')->insert(rssRow($this->route, [
        'sequence' => 2, 'kind' => 'CREW_CHANGE', 'reason' => 'Conductor incapacitado',
        'transport_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $this->route->organization_id])->id,
    ]));
    DB::table('transport_route_segments')->insert(rssRow($this->route, [
        'sequence' => 3, 'kind' => 'TRANSFER', 'reason' => 'Vehículo varado',
        'vehicle_id' => Vehicle::factory()->create(['organization_id' => $this->route->organization_id])->id,
    ]));

    expect(DB::table('transport_route_segments')->count())->toBe(3);
});

test('data-model §1: UNIQUE (transport_route_id, sequence)', function () {
    DB::table('transport_route_segments')->insert(rssRow($this->route));

    rssFails(fn () => DB::table('transport_route_segments')->insert(rssRow($this->route)));

    // Otro recorrido puede usar la misma secuencia.
    $other = TransportRoute::factory()->trip('EJEC')->create();
    DB::table('transport_route_segments')->insert(rssRow($other));

    expect(DB::table('transport_route_segments')->count())->toBe(2);
});

test('FR-011: UPDATE y DELETE fallan (solo inserción)', function () {
    $id = DB::table('transport_route_segments')->insertGetId(rssRow($this->route));

    rssFails(fn () => DB::table('transport_route_segments')->where('id', $id)->update(['started_at' => now()->subHour()]));
    rssFails(fn () => DB::table('transport_route_segments')->where('id', $id)->update(['reason' => 'Otro motivo']));
    rssFails(fn () => DB::table('transport_route_segments')->where('id', $id)->update(['transport_personnel_id' => TransportPersonnel::factory()->create()->id]));
    rssFails(fn () => DB::table('transport_route_segments')->where('id', $id)->delete());

    expect(DB::table('transport_route_segments')->where('id', $id)->exists())->toBeTrue();
});

test('T020 (B3): TRUNCATE también falla (solo inserción)', function () {
    DB::table('transport_route_segments')->insert(rssRow($this->route));

    rssFails(fn () => DB::statement('TRUNCATE transport_route_segments'));

    expect(DB::table('transport_route_segments')->count())->toBe(1);
});

test('T003: modelo TransportRouteSegment, factory y relación TransportRoute::segments() en orden', function () {
    $second = TransportRouteSegment::factory()->create([
        'transport_route_id' => $this->route->id, 'sequence' => 2,
        'kind' => TransportRouteSegment::KIND_CREW_CHANGE, 'reason' => 'Ausencia',
    ]);
    $first = TransportRouteSegment::factory()->create(['transport_route_id' => $this->route->id, 'sequence' => 1]);

    expect($first->fresh()->source)->toBe(TransportRouteSegment::SOURCE_USER)
        ->and($first->kind)->toBe(TransportRouteSegment::KIND_START)
        ->and((int) $first->tenant_organization_id)->toBe((int) $this->route->organization_id)
        ->and($first->started_at)->toBeInstanceOf(CarbonInterface::class)
        ->and($first->route->is($this->route))->toBeTrue()
        ->and($first->vehicle)->toBeInstanceOf(Vehicle::class)
        ->and($first->driver)->toBeInstanceOf(TransportPersonnel::class)
        ->and($first->assistant)->toBeNull()
        ->and($first->recordedBy)->toBeInstanceOf(User::class)
        ->and($this->route->segments()->pluck('id')->all())->toBe([$first->id, $second->id])
        ->and(TransportRouteSegment::KIND_TRANSFER)->toBe('TRANSFER')
        ->and(TransportRouteSegment::SOURCE_BACKFILL)->toBe('BACKFILL');
});
