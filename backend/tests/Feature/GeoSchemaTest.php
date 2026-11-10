<?php

use App\Models\Branch;
use App\Models\TransportRoute;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (data-model.md, T007): esquema de ubicación de sedes, lote de
// sugerencias y tramos calculados.

function geoConstraintNames(string $table): array
{
    return collect(DB::select('SELECT conname FROM pg_constraint WHERE conrelid = ?::regclass', [$table]))->pluck('conname')->all();
}

function geoIndexDefinition(string $index): ?string
{
    return DB::selectOne('SELECT indexdef FROM pg_indexes WHERE indexname = ?', [$index])?->indexdef;
}

test('FR-001: branches tiene las 13 columnas de ubicación, sus CHECKs y el índice por estado', function () {
    expect(Schema::hasColumns('branches', [
        'latitude', 'longitude', 'location_status', 'location_source', 'location_confirmed_by',
        'location_confirmed_by_organization_id', 'location_confirmed_at', 'suggested_latitude',
        'suggested_longitude', 'location_suggested_at', 'location_suggestion_status',
        'location_suggestion_provider', 'location_version',
    ]))->toBeTrue();

    expect(geoConstraintNames('branches'))
        ->toContain('branches_location_status_check')
        ->toContain('branches_location_source_check')
        ->toContain('branches_location_confirmed_check')
        ->toContain('branches_location_range_check');

    expect(geoIndexDefinition('branches_organization_id_location_status_index'))->not->toBeNull();

    $branch = Branch::factory()->create()->fresh();
    expect($branch->location_status)->toBe('NONE')
        ->and($branch->location_version)->toBe(0);
});

test('FR-001/SC-006: CONFIRMED exige punto y fecha; estados y rangos fuera de catálogo se rechazan', function () {
    $branch = Branch::factory()->create();

    expect(fn () => DB::table('branches')->where('id', $branch->id)->update(['location_status' => 'CONFIRMED']))->toThrow(QueryException::class);
    expect(fn () => DB::table('branches')->where('id', $branch->id)->update(['location_status' => 'OTRO']))->toThrow(QueryException::class);
    expect(fn () => DB::table('branches')->where('id', $branch->id)->update(['location_source' => 'AUTO']))->toThrow(QueryException::class);
    expect(fn () => DB::table('branches')->where('id', $branch->id)->update(['suggested_latitude' => 95]))->toThrow(QueryException::class);
});

test('FR-005: branch_location_batches con un solo lote activo por alcance', function () {
    expect(Schema::hasColumns('branch_location_batches', [
        'uuid', 'organization_id', 'status', 'include_not_found', 'total', 'processed', 'found', 'not_found',
        'failed', 'cache_hits', 'last_branch_id', 'message', 'requested_by', 'started_at', 'finished_at',
    ]))->toBeTrue();

    expect(geoIndexDefinition('branch_location_batches_active_unique'))->toContain('COALESCE');

    DB::table('branch_location_batches')->insert(['organization_id' => null, 'status' => 'RUNNING', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('branch_location_batches')->insert(['organization_id' => null, 'status' => 'DONE', 'created_at' => now(), 'updated_at' => now()]);

    expect(fn () => DB::table('branch_location_batches')->insert(['organization_id' => null, 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]))
        ->toThrow(QueryException::class);
});

test('FR-008/FR-010: transport_route_stops y transport_routes tienen las columnas de tramo y de cálculo', function () {
    expect(Schema::hasColumns('transport_route_stops', [
        'leg_km_source', 'leg_duration_seconds', 'leg_geometry', 'leg_km_signature', 'leg_km_provider', 'leg_calculated_at',
    ]))->toBeTrue();

    expect(Schema::hasColumns('transport_routes', [
        'return_leg_km_source', 'return_leg_duration_seconds', 'return_leg_geometry', 'return_leg_km_signature',
        'return_leg_km_provider', 'return_leg_calculated_at', 'total_duration_seconds', 'km_calc_status',
        'km_calc_version', 'km_calc_requested_at', 'km_calc_finished_at', 'km_calc_message',
    ]))->toBeTrue();

    expect(geoConstraintNames('transport_route_stops'))
        ->toContain('transport_route_stops_leg_km_source_check')
        ->toContain('transport_route_stops_leg_km_calculated_check');
    expect(geoConstraintNames('transport_routes'))
        ->toContain('transport_routes_return_leg_km_source_check')
        ->toContain('transport_routes_return_leg_km_calculated_check')
        ->toContain('transport_routes_km_calc_status_check');

    $group = TransportRoute::factory()->create()->fresh();
    expect($group->km_calc_status)->toBe('IDLE');
});

test('FR-010: el backfill deja MANUAL los km de la 012 e IDLE todas las filas, también las GROUP', function () {
    $s = CollectionRouteScenario::make($this);
    $route = $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA, ['leg_km' => 12.5]),
        $s->unloadPayload($s->plant1),
    ], ['return_leg_km' => 5]));
    $group = TransportRoute::factory()->create();

    $stops = require database_path('migrations/2026_11_11_000003_add_leg_calculation_columns_to_transport_route_stops_table.php');
    $routes = require database_path('migrations/2026_11_11_000004_add_km_calculation_columns_to_transport_routes_table.php');
    $routes->down();
    $stops->down();
    $stops->up();
    $routes->up();

    $sources = DB::table('transport_route_stops')->where('transport_route_id', $route->id)->orderBy('stop_sequence')->pluck('leg_km_source')->all();
    expect($sources)->toBe(['MANUAL', null])
        ->and(DB::table('transport_routes')->where('id', $route->id)->value('return_leg_km_source'))->toBe('MANUAL')
        ->and(DB::table('transport_routes')->whereIn('id', [$route->id, $group->id])->pluck('km_calc_status')->unique()->all())->toBe(['IDLE']);
});
