<?php

use App\Models\TransportRoute;
use App\Models\TransportRouteStop;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Spec 012 (data-model.md, T004): esquema del planificador de recorridos.

function crsConstraintNames(string $table): array
{
    return collect(DB::select(
        'SELECT conname FROM pg_constraint WHERE conrelid = ?::regclass',
        [$table],
    ))->pluck('conname')->all();
}

function crsIndexDefinition(string $index): ?string
{
    return DB::selectOne('SELECT indexdef FROM pg_indexes WHERE indexname = ?', [$index])?->indexdef;
}

test('spec 012: transport_routes tiene las columnas del recorrido (TRIP)', function () {
    expect(Schema::hasColumns('transport_routes', [
        'route_kind', 'transport_status_id', 'vehicle_id', 'transport_personnel_id', 'assistant_personnel_id',
        'start_branch_id', 'departure_at', 'planned_end_at', 'return_leg_km', 'total_km', 'km_is_partial',
        'pickup_count', 'unload_count', 'planned_max_load_kg', 'planned_max_load_m3',
        'has_missing_weight', 'has_missing_volume', 'version',
        'confirmed_at', 'confirmed_by', 'started_at', 'started_by', 'finished_at', 'finished_by',
        'cancelled_at', 'cancelled_by', 'cancellation_reason',
    ]))->toBeTrue();

    expect(crsConstraintNames('transport_routes'))
        ->toContain('transport_routes_trip_required_check')
        ->toContain('transport_routes_assistant_differs_check');
});

test('spec 012: una ruta GROUP no exige recursos; un TRIP sí (D-PRG-03)', function () {
    $group = TransportRoute::factory()->create();

    expect($group->fresh()->route_kind)->toBe('GROUP');

    expect(fn () => DB::table('transport_routes')->insert([
        'organization_id' => $group->organization_id,
        'route_code' => 'RUTA-SIN-VEHICULO',
        'name' => 'x',
        'route_kind' => 'TRIP',
    ]))->toThrow(QueryException::class);
});

test('spec 012: transport_route_stops admite descargues sin programación y su orden es diferible', function () {
    expect(Schema::hasColumns('transport_route_stops', [
        'stop_type', 'unload_branch_id', 'unload_stop_id', 'unload_request_id', 'planned_arrival_at',
        'leg_km', 'execution_status', 'not_collected_reason', 'executed_at', 'executed_by',
    ]))->toBeTrue();

    $nullable = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_name = 'transport_route_stops' AND column_name = 'transport_schedule_id'");
    expect($nullable->is_nullable)->toBe('YES');

    $sequence = DB::selectOne("SELECT condeferrable, condeferred FROM pg_constraint WHERE conname = 'transport_route_stops_route_sequence_unique'");
    expect($sequence)->not->toBeNull()
        ->and($sequence->condeferrable)->toBeTrue()
        ->and($sequence->condeferred)->toBeTrue();

    expect(crsConstraintNames('transport_route_stops'))->toContain('transport_route_stops_type_check');

    $stop = TransportRouteStop::factory()->create();
    expect($stop->fresh()->stop_type)->toBe('PICKUP');
});

test('spec 012: columnas de recolección, capacidad m3 y flow_type', function () {
    $destination = DB::selectOne("SELECT is_nullable FROM information_schema.columns WHERE table_name = 'transport_schedules' AND column_name = 'destination_branch_id'");
    expect($destination->is_nullable)->toBe('YES');

    expect(Schema::hasColumns('transport_schedule_items', ['actual_quantity', 'actual_weight_kg', 'actual_volume_m3']))->toBeTrue()
        ->and(Schema::hasColumn('vehicles', 'max_volume_m3'))->toBeTrue()
        ->and(Schema::hasColumn('waste_service_requests', 'flow_type'))->toBeTrue();

    expect(crsConstraintNames('waste_service_requests'))->toContain('waste_service_requests_flow_type_check');
});

test('spec 012: la Solicitud de Descargue se liga al recorrido con una por planta (SC-006) y sus líneas al residuo programado (D4)', function () {
    expect(Schema::hasColumn('unload_requests', 'transport_route_id'))->toBeTrue()
        ->and(Schema::hasColumns('unload_request_items', ['transport_schedule_item_id', 'origin_branch_id', 'generator_organization_id']))->toBeTrue()
        ->and(Schema::hasColumn('plant_reception_schedule_notification_recipients', 'recipient_organization_id'))->toBeTrue();

    // Spec 016 (aclaración 22, migración 2026_11_15_000004): la unicidad por
    // planta y recorrido cuenta solo las UR abiertas y la aplica un trigger;
    // el índice queda como no único para las búsquedas.
    expect(crsIndexDefinition('unload_requests_route_branch_active_unique'))->toBeNull();
    $definition = crsIndexDefinition('unload_requests_route_branch_active_index');
    expect($definition)->not->toBeNull()
        ->and($definition)->not->toContain('UNIQUE')
        ->and($definition)->toContain('transport_route_id')
        ->and($definition)->toContain('receiving_branch_id')
        ->and($definition)->toContain('is_active')
        ->and(DB::selectOne("SELECT 1 AS present FROM pg_trigger WHERE tgname = 'unload_requests_route_branch_open_unique' AND NOT tgisinternal"))->not->toBeNull();

    expect(crsIndexDefinition('unload_request_items_generator_organization_id_index'))->not->toBeNull();
});
