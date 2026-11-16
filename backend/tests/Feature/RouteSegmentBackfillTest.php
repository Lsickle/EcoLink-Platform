<?php

use App\Models\TransportPersonnel;
use App\Models\TransportRoute;
use App\Models\TransportRouteSegment;

// Spec 016 (T004, data-model §1, research R1): los recorridos En ruta o
// Finalizados al desplegar reciben su tramo START con `started_at` y los
// recursos actuales, como "completado al desplegar" (BACKFILL, sin autor).

function runSegmentBackfill(): void
{
    $migration = include database_path('migrations/2026_11_15_000002_backfill_transport_route_segments.php');
    $migration->up();
}

function segmentLegacyRoute(string $status, ?string $startedAt, bool $withAssistant = false): TransportRoute
{
    $route = TransportRoute::factory()->trip($status)->create(['started_at' => $startedAt]);

    if ($withAssistant) {
        $route->forceFill(['assistant_personnel_id' => TransportPersonnel::factory()->create(['organization_id' => $route->organization_id])->id])->save();
    }

    return $route->fresh();
}

test('T004: EJEC y FIN reciben un tramo START con started_at y los recursos actuales, BACKFILL sin autor', function () {
    $executing = segmentLegacyRoute('EJEC', '2026-11-01 12:00:00', withAssistant: true);
    $finished = segmentLegacyRoute('FIN', '2026-11-02 07:30:00');

    runSegmentBackfill();

    $segment = TransportRouteSegment::query()->where('transport_route_id', $executing->id)->sole();
    expect($segment->kind)->toBe('START')
        ->and($segment->sequence)->toBe(1)
        ->and($segment->source)->toBe('BACKFILL')
        ->and($segment->recorded_by)->toBeNull()
        ->and($segment->reason)->toBeNull()
        ->and((int) $segment->tenant_organization_id)->toBe((int) $executing->organization_id)
        ->and((int) $segment->vehicle_id)->toBe((int) $executing->vehicle_id)
        ->and((int) $segment->transport_personnel_id)->toBe((int) $executing->transport_personnel_id)
        ->and((int) $segment->assistant_personnel_id)->toBe((int) $executing->assistant_personnel_id)
        ->and($segment->started_at->toJSON())->toBe('2026-11-01T12:00:00.000000Z');

    $finishedSegment = TransportRouteSegment::query()->where('transport_route_id', $finished->id)->sole();
    expect($finishedSegment->assistant_personnel_id)->toBeNull()
        ->and($finishedSegment->started_at->toJSON())->toBe('2026-11-02T07:30:00.000000Z');
});

test('T004: BOR, CONF, CANC y un EJEC sin started_at no reciben tramo', function () {
    $routes = [
        segmentLegacyRoute('BOR', null),
        segmentLegacyRoute('CONF', null),
        segmentLegacyRoute('CANC', '2026-11-01 12:00:00'),
        segmentLegacyRoute('EJEC', null),
    ];

    runSegmentBackfill();

    foreach ($routes as $route) {
        expect(TransportRouteSegment::query()->where('transport_route_id', $route->id)->count())->toBe(0);
    }
});

test('T004: idempotente -- correrlo dos veces no duplica y no toca un recorrido que ya tiene tramos', function () {
    $legacy = segmentLegacyRoute('EJEC', '2026-11-01 12:00:00');
    $withSegment = segmentLegacyRoute('EJEC', '2026-11-03 12:00:00');
    $existing = TransportRouteSegment::factory()->create(['transport_route_id' => $withSegment->id]);

    runSegmentBackfill();
    runSegmentBackfill();

    expect(TransportRouteSegment::query()->where('transport_route_id', $legacy->id)->count())->toBe(1)
        ->and(TransportRouteSegment::query()->where('transport_route_id', $withSegment->id)->pluck('id')->all())->toBe([$existing->id]);
});
