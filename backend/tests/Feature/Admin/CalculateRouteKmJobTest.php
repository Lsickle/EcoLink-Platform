<?php

use App\Jobs\CalculateRouteKmJob;
use App\Models\TransportRoute;
use App\Services\CollectionRouteEditor;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\RouteLegsResult;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\NullRoutingService;
use App\Services\RouteKmService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (US2, research R4, T066): el job de km no sube la versión,
// descarta si el recorrido cambió y deja los km existentes ante una caída.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    Queue::fake();
    $this->route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]))->fresh();
});

function geoRunJob(TransportRoute $route, ?int $version = null, ?int $attempts = null): void
{
    $job = new CalculateRouteKmJob($route->id, $version ?? $route->fresh()->version);
    $job->forceFinalAttempt = $attempts === null ? true : $attempts >= $job->tries;
    app()->call([$job, 'handle']);
}

test('R4: escribe km, duración, geometría, proveedor y totales sin subir version', function () {
    $version = $this->route->version;
    geoRunJob($this->route);

    $route = $this->route->fresh();
    [$pickup, $unload] = RouteKmHelpers::stops($route);

    expect($route->version)->toBe($version)
        ->and($pickup->leg_km_source)->toBe('CALCULATED')
        ->and($pickup->leg_calculated_at)->not->toBeNull()
        ->and($route->km_calc_status)->toBe('DONE')
        ->and($route->km_calc_finished_at)->not->toBeNull()
        ->and((float) $route->total_km)->toBe(round((float) $pickup->leg_km + (float) $unload->leg_km + (float) $route->return_leg_km, 2))
        ->and($route->total_duration_seconds)->toBe($pickup->leg_duration_seconds + $unload->leg_duration_seconds + $route->return_leg_duration_seconds);
});

test('R4: si version ≠ km_calc_version o el recorrido está Cancelado, descarta sin escribir', function () {
    geoRunJob($this->route, $this->route->version - 1);
    expect(RouteKmHelpers::stops($this->route)[0]->leg_km)->toBeNull();

    $this->route->forceFill(['transport_status_id' => CollectionRouteEditor::statusId('CANC')])->save();
    geoRunJob($this->route);
    expect(RouteKmHelpers::stops($this->route)[0]->leg_km)->toBeNull();
});

test('R4: PARTIAL si faltan coordenadas; UNAVAILABLE y QUOTA_EXCEEDED dejan los km existentes; NOT_CONFIGURED sin reintentar', function () {
    $this->s->withoutLocation($this->s->plant1);
    geoRunJob($this->route);
    expect($this->route->fresh()->km_calc_status)->toBe('PARTIAL');

    $this->s->confirmLocation($this->s->plant1, 4.7059, -74.2302);
    app(RouteKmService::class)->recalculateWithoutBump($this->route->id);
    geoRunJob($this->route);
    $kept = (float) RouteKmHelpers::stops($this->route)[0]->leg_km;

    // Un tramo pendiente más, con el servicio caído.
    $this->s->confirmLocation($this->s->plant1, 4.7100, -74.2200);
    app(RouteKmService::class)->recalculateWithoutBump($this->route->id);

    app(FakeRoutingService::class)->failWith('unavailable');
    geoRunJob($this->route, attempts: 1);
    expect($this->route->fresh()->km_calc_status)->toBe('PENDING');
    geoRunJob($this->route, attempts: 3);
    expect($this->route->fresh()->km_calc_status)->toBe('UNAVAILABLE')
        ->and((float) RouteKmHelpers::stops($this->route)[0]->leg_km)->toBe($kept);

    app(FakeRoutingService::class)->failWith('quota');
    geoRunJob($this->route, attempts: 1);
    expect($this->route->fresh()->km_calc_status)->toBe('QUOTA_EXCEEDED');

    $this->app->instance(RoutingService::class, new NullRoutingService);
    geoRunJob($this->route, attempts: 1);
    expect($this->route->fresh()->km_calc_status)->toBe('NOT_CONFIGURED');
});

test('R8: GeoRequestRejected deja el tramo sin calcular con km_calc_message', function () {
    app(FakeRoutingService::class)->failWith('rejected');
    geoRunJob($this->route);

    $route = $this->route->fresh();
    expect(RouteKmHelpers::stops($route)[0]->leg_km)->toBeNull()
        ->and($route->km_calc_status)->toBe('PARTIAL')
        ->and($route->km_calc_message)->toContain('No se encontró una vía');
});

test('R4: configuración del job', function () {
    $job = new CalculateRouteKmJob($this->route->id, $this->route->version);

    expect($job)->toBeInstanceOf(ShouldBeUnique::class)
        ->and($job->tries)->toBe(3)
        ->and($job->backoff)->toBe([5, 20])
        ->and($job->timeout)->toBe(60)
        ->and($job->queue)->toBe('geo-routing')
        ->and($job->uniqueId())->toBe($this->route->id.':'.$this->route->version);
});

test('R4: la llamada al proveedor ocurre fuera de transacción, una sola legs() para base, paradas y regreso', function () {
    $observed = new class extends FakeRoutingService
    {
        public array $levels = [];

        public function legs(array $points): RouteLegsResult
        {
            $this->levels[] = DB::transactionLevel();

            return parent::legs($points);
        }
    };
    $this->app->instance(RoutingService::class, $observed);

    geoRunJob($this->route);

    // RefreshDatabase envuelve el test en una transacción: el nivel base es 1.
    expect($observed->levels)->toBe([1])
        ->and(count($observed->calls[0]))->toBe(4);
});
