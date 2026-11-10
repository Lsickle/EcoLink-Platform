<?php

use App\Jobs\CalculateRouteKmJob;
use App\Models\Branch;
use App\Models\TransportRoute;
use App\Services\BranchGeolocationService;
use App\Services\CollectionRouteEditor;
use App\Services\Geo\Contracts\RouteOptimizer;
use App\Services\Geo\Contracts\RoutingService;
use App\Services\Geo\Data\RouteLegsResult;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\GeoDailyQuota;
use App\Services\Geo\NullRouteOptimizer;
use App\Services\Geo\NullRoutingService;
use App\Services\RouteKmService;
use App\Services\RouteOrderSuggester;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b (US2, US4, FR-009, FR-011, FR-022, M2, R4): hallazgos de
// /code-review del 2026-11-10 sobre km, cuotas y "Sugerir orden".

beforeEach(function () {
    Notification::fake();
    $this->s = CollectionRouteScenario::make($this)->withConfirmedLocations();
});

function geoReviewRoute($test): TransportRoute
{
    return $test->s->createRoute($test, $test->s->gestorUser, $test->s->routePayload([
        $test->s->pickupPayload($test->s->requestA),
        $test->s->unloadPayload($test->s->plant1),
    ]))->fresh();
}

function geoJobQuotaKey(int $organizationId): string
{
    return 'geo-daily-job:'.GeoDailyQuota::KM_JOBS.':org:'.$organizationId;
}

test('M2: la cuota diaria KM_JOBS se cobra una vez por cálculo exitoso, no en cada reintento', function () {
    Queue::fake();
    $route = geoReviewRoute($this);
    $key = geoJobQuotaKey((int) $route->organization_id);
    $before = RateLimiter::attempts($key);

    app(FakeRoutingService::class)->failWith('unavailable');
    $job = new CalculateRouteKmJob($route->id, (int) $route->version);
    $job->forceFinalAttempt = false;
    app()->call([$job, 'handle']);

    expect(RateLimiter::attempts($key))->toBe($before)
        ->and($route->fresh()->km_calc_status)->toBe('PENDING');

    app(FakeRoutingService::class)->failWith(null);
    $retry = new CalculateRouteKmJob($route->id, (int) $route->version);
    $retry->forceFinalAttempt = true;
    app()->call([$retry, 'handle']);

    expect(RateLimiter::attempts($key))->toBe($before + 1)
        ->and($route->fresh()->km_calc_status)->toBe('DONE');
});

test('M2: con el cupo KM_JOBS agotado el job no llama al proveedor y queda QUOTA_EXCEEDED', function () {
    Queue::fake();
    $route = geoReviewRoute($this);
    config(['services.geo.daily_limits.km_jobs' => 1]);
    RateLimiter::hit(geoJobQuotaKey((int) $route->organization_id), 86400);
    $fake = app(FakeRoutingService::class);
    $calls = count($fake->calls);

    $job = new CalculateRouteKmJob($route->id, (int) $route->version);
    app()->call([$job, 'handle']);

    expect(count($fake->calls))->toBe($calls)
        ->and($route->fresh()->km_calc_status)->toBe('QUOTA_EXCEEDED');
});

test('M2/FR-022: "Calcular km" solo cobra el cupo diario cuando el pedido es válido (no en 503 ni en 422)', function () {
    Queue::fake();
    $route = geoReviewRoute($this);
    config(['services.geo.daily_limits.km' => 1]);
    $url = "/api/admin/collection-routes/{$route->id}/km";

    $this->app->instance(RoutingService::class, new NullRoutingService);
    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_NOT_CONFIGURED');
    $this->app->forgetInstance(RoutingService::class);

    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => 999])->assertStatus(409);

    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->version])->assertStatus(202);
    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_QUOTA_EXCEEDED')->assertHeader('Retry-After');
});

test('M2/FR-022: "Calcular km" en un recorrido no elegible (Cancelado) no cobra el cupo diario', function () {
    Queue::fake();
    $route = geoReviewRoute($this);
    $cancelled = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ], ['vehicle_id' => $this->s->vehicleWithoutM3->id]))->fresh();
    $cancelled->forceFill(['transport_status_id' => CollectionRouteEditor::statusId('CANC')])->save();
    config(['services.geo.daily_limits.km' => 1]);

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$cancelled->id}/km", ['expected_version' => $cancelled->version])->assertStatus(422);
    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/km", ['expected_version' => $route->version])->assertStatus(202);
});

test('M2/FR-022: "Sugerir orden" solo cobra el cupo diario cuando el pedido es válido (no en 422 ni en 503)', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA),
        $this->s->pickupPayload($this->s->requestB),
        $this->s->unloadPayload($this->s->plant1),
    ]));
    config(['services.geo.daily_limits.suggest_order' => 1]);
    $url = "/api/admin/collection-routes/{$route->id}/suggest-order";

    $this->s->withoutLocation($this->s->base);
    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->fresh()->version])
        ->assertStatus(422)->assertJsonPath('code', 'BASE_WITHOUT_LOCATION');
    $this->s->confirmLocation($this->s->base, 4.6782, -74.1469);

    $this->app->instance(RouteOptimizer::class, new NullRouteOptimizer);
    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_NOT_CONFIGURED');
    $this->app->forgetInstance(RouteOptimizer::class);

    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->fresh()->version])->assertOk();
    $this->actingAs($this->s->gestorUser)->postJson($url, ['expected_version' => $route->fresh()->version])
        ->assertStatus(503)->assertJsonPath('code', 'ROUTING_QUOTA_EXCEEDED');
});

test('FR-011: un regreso MANUAL vacío es un faltante: km_is_partial y km_calc_status coinciden (base sin ubicación)', function () {
    $this->s->withoutLocation($this->s->base);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 5, 'leg_km_source' => 'MANUAL']),
    ], ['return_leg_km' => null, 'return_leg_km_source' => 'MANUAL']));

    app(RouteKmService::class)->recalculateWithoutBump($route->id);
    $fresh = $route->fresh();

    expect($fresh->return_leg_km_source)->toBe('MANUAL')
        ->and($fresh->km_is_partial)->toBeTrue()
        ->and($fresh->km_calc_status)->toBe('PARTIAL');
});

test('FR-011: un regreso MANUAL vacío con la base confirmada también es PARTIAL en km_calc_status', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 5, 'leg_km_source' => 'MANUAL']),
    ], ['return_leg_km' => null, 'return_leg_km_source' => 'MANUAL']));

    app(RouteKmService::class)->recalculateWithoutBump($route->id);
    $fresh = $route->fresh();

    expect($fresh->km_is_partial)->toBeTrue()->and($fresh->km_calc_status)->toBe('PARTIAL');
});

test('FR-011: con la base sin ubicación el regreso sin km sigue opcional en los dos (DONE y no parcial)', function () {
    $this->s->withoutLocation($this->s->base);
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestA, ['leg_km' => 10, 'leg_km_source' => 'MANUAL']),
        $this->s->unloadPayload($this->s->plant1, ['leg_km' => 5, 'leg_km_source' => 'MANUAL']),
    ]));

    app(RouteKmService::class)->recalculateWithoutBump($route->id);
    $fresh = $route->fresh();

    expect($fresh->km_is_partial)->toBeFalse()->and($fresh->km_calc_status)->toBe('DONE');
});

test('refreshTotals usa la base ya cargada (hasConfirmedLocation) sin otra consulta a branches', function () {
    Queue::fake();
    $route = geoReviewRoute($this)->load('startBranch');

    DB::enableQueryLog();
    CollectionRouteEditor::refreshTotals($route, null, bumpVersion: false);
    $branchQueries = collect(DB::getQueryLog())->filter(fn (array $query) => str_contains($query['query'], 'from "branches"'));
    DB::disableQueryLog();

    expect($branchQueries)->toBeEmpty()
        ->and($route->fresh()->km_is_partial)->toBeTrue();
});

test('US4: Sugerir orden no llama al servicio de rutas; usa la distancia del optimizador y los km guardados', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]))->fresh();
    expect($route->km_is_partial)->toBeFalse();
    $fake = app(FakeRoutingService::class);
    $calls = count($fake->calls);

    $proposal = app(RouteOrderSuggester::class)->suggest($route, (int) $route->version);

    expect(count($fake->calls))->toBe($calls)
        ->and($proposal['km_current'])->toBe(round((float) $route->total_km, 2))
        ->and($proposal['duration_current_seconds'])->toBe($route->total_duration_seconds)
        ->and($proposal['km_proposed'])->toBeFloat()
        ->and($proposal['duration_proposed_seconds'])->toBeInt()
        ->and($proposal['km_difference'])->toBe(round($proposal['km_proposed'] - $proposal['km_current'], 2))
        ->and($proposal['km_comparison'])->toMatchArray(['available' => true]);
});

test('US4: con los km guardados incompletos se omite la comparación ("sin dato")', function () {
    Queue::fake();
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]))->fresh();
    expect($route->km_is_partial)->toBeTrue();

    $proposal = app(RouteOrderSuggester::class)->suggest($route, (int) $route->version);

    expect($proposal['km_current'])->toBeNull()
        ->and($proposal['km_difference'])->toBeNull()
        ->and($proposal['duration_current_seconds'])->toBeNull()
        ->and($proposal['km_proposed'])->toBeFloat()
        ->and($proposal['km_comparison']['available'])->toBeFalse()
        ->and($proposal['km_comparison']['message'])->toContain('Sin dato');
});

test('US4: Sugerir orden funciona con el servicio de rutas caído', function () {
    $route = $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([
        $this->s->pickupPayload($this->s->requestB),
        $this->s->pickupPayload($this->s->requestA),
        $this->s->unloadPayload($this->s->plant1),
    ]))->fresh();
    app(FakeRoutingService::class)->failWith('unavailable');

    $this->actingAs($this->s->gestorUser)->postJson("/api/admin/collection-routes/{$route->id}/suggest-order", ['expected_version' => $route->version])
        ->assertOk()->assertJsonPath('proposal.compared_stops_count', 3);
});

test('R4: si una sede se reconfirma mientras corre el job, el resultado viejo se descarta y se reencola un cálculo con la ubicación nueva', function () {
    Queue::fake();
    $route = geoReviewRoute($this);
    $branch = $this->s->branchA;
    $job = new CalculateRouteKmJob($route->id, (int) $route->version, null, $branch->id);
    // El job "está corriendo": su candado de unicidad sigue tomado.
    expect((new UniqueLock(app(Repository::class)))->acquire($job))->toBeTrue();

    $test = $this;
    $this->app->instance(RoutingService::class, new class($test, $branch) extends FakeRoutingService
    {
        private bool $moved = false;

        public function __construct(private $test, private Branch $branch) {}

        public function legs(array $points): RouteLegsResult
        {
            $result = parent::legs($points);

            if (! $this->moved) {
                $this->moved = true;
                $fresh = $this->branch->fresh();
                app(BranchGeolocationService::class)->confirm($fresh, $this->test->s->generatorAUser, 4.7600, -74.0700, (int) $fresh->location_version, true);
            }

            return $result;
        }
    });

    app()->call([$job, 'handle']);

    [$pickup, $unload] = RouteKmHelpers::stops($route);
    expect($pickup->leg_km)->toBeNull()->and($unload->leg_km)->toBeNull();

    $followUp = Queue::pushed(CalculateRouteKmJob::class)->last();
    expect($followUp)->not->toBeNull()
        ->and($followUp->routeId)->toBe($route->id)
        ->and($followUp->generation)->toBe(1)
        ->and($followUp->triggerBranchId)->toBe($branch->id)
        ->and($followUp->uniqueId())->not->toBe($job->uniqueId());

    app()->call([$followUp, 'handle']);

    [$pickup, $unload] = RouteKmHelpers::stops($route);
    expect((float) $pickup->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->base, $this->s->branchA))
        ->and((float) $unload->leg_km)->toBe(RouteKmHelpers::expectedKm($this->s->branchA, $this->s->plant1))
        ->and($route->fresh()->km_calc_status)->toBe('DONE');
});

test('R4: sin cambios mientras corre, el job no se reencola', function () {
    Queue::fake();
    $route = geoReviewRoute($this);

    $job = new CalculateRouteKmJob($route->id, (int) $route->version);
    app()->call([$job, 'handle']);

    Queue::assertNotPushed(CalculateRouteKmJob::class, fn (CalculateRouteKmJob $pushed) => $pushed->generation > 0);
    expect($route->fresh()->km_calc_status)->toBe('DONE');
});
