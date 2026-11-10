<?php

use App\Jobs\CalculateRouteKmJob;
use App\Models\Organization;
use App\Models\User;
use App\Services\Geo\FakeRoutingService;
use App\Services\Geo\GeoDailyQuota;
use App\Services\RouteKmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Tests\Support\CollectionRouteScenario;
use Tests\Support\RouteKmHelpers;

// Spec 012b, M2 (revisión de seguridad 2026-11-10): un tope DIARIO por
// organización a "Calcular km", "Sugerir orden" y al buscador de direcciones,
// para que un solo usuario (o una sola organización) no agote la cuota
// gratuita compartida de toda la plataforma. Al superarlo, la misma
// degradación de FR-022: 503 "no disponible, intente mañana".

// Revisión 2026-11-10: "Calcular km" y "Sugerir orden" ya no cobran el tope
// diario en el limitador de ruta (cobraba también los 422/503); lo cobra el
// controlador con `GeoDailyQuota::consumeForRequest()`. El buscador sigue en
// el limitador `geocoding-suggest`.
test('M2: el tope diario es por organización y responde 503 con el código de cuota del servicio', function (string $limiter, string $configKey, string $code) {
    config(["services.geo.daily_limits.{$configKey}" => 2]);

    if ($limiter === 'geocoding-suggest') {
        Route::middleware(['auth:sanctum', "throttle:{$limiter}"])->get("/api/test-daily-{$limiter}", fn () => response()->json(['ok' => true]));
    } else {
        Route::middleware(['auth:sanctum'])->get("/api/test-daily-{$limiter}", function (Request $request) use ($configKey) {
            GeoDailyQuota::consumeForRequest($configKey, $request);

            return response()->json(['ok' => true]);
        });
    }

    $organization = Organization::factory()->create();
    $first = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $second = User::factory()->create(['tenant_organization_id' => $organization->id]);
    $outsider = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);

    $this->actingAs($first)->getJson("/api/test-daily-{$limiter}")->assertOk();
    $this->actingAs($second)->getJson("/api/test-daily-{$limiter}")->assertOk();

    $response = $this->actingAs($second)->getJson("/api/test-daily-{$limiter}")->assertStatus(503)->assertJsonPath('code', $code);
    expect($response->json('message'))->toContain('intente mañana')
        ->and($response->json('retry_after'))->toBeInt()->toBeGreaterThan(0)
        ->and($response->headers->get('Retry-After'))->not->toBeNull();

    $this->actingAs($first)->getJson("/api/test-daily-{$limiter}")->assertStatus(503);
    $this->actingAs($outsider)->getJson("/api/test-daily-{$limiter}")->assertOk();
})->with([
    'Calcular km' => ['route-km', 'km', 'ROUTING_QUOTA_EXCEEDED'],
    'Sugerir orden' => ['route-optimization', 'suggest_order', 'ROUTING_QUOTA_EXCEEDED'],
    'buscador' => ['geocoding-suggest', 'geocoding', 'GEOCODER_QUOTA_EXCEEDED'],
]);

test('M2: el tope por minuto por usuario sigue dando 429 antes del diario', function () {
    config(['services.geo.daily_limits.km' => 1000]);
    Route::middleware(['auth:sanctum', 'throttle:route-km'])->get('/api/test-daily-minute', fn () => response()->json(['ok' => true]));
    $user = User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]);

    foreach (range(1, 12) as $attempt) {
        $this->actingAs($user)->getJson('/api/test-daily-minute')->assertOk();
    }

    $this->actingAs($user)->getJson('/api/test-daily-minute')->assertStatus(429);
});

test('M2: los valores por defecto del tope diario', function () {
    expect(config('services.geo.daily_limits'))->toBe([
        'km' => 150,
        'km_jobs' => 400,
        'suggest_order' => 40,
        'geocoding' => 300,
    ]);
});

test('M2: el cálculo de km en cola (guardados y recálculos) también respeta el tope diario de la organización', function () {
    Queue::fake();
    $s = CollectionRouteScenario::make($this)->withConfirmedLocations();
    $route = $s->createRoute($this, $s->gestorUser, $s->routePayload([
        $s->pickupPayload($s->requestA),
        $s->unloadPayload($s->plant1),
    ]))->fresh();
    config(['services.geo.daily_limits.km_jobs' => 1]);
    $run = function () use ($route) {
        $job = new CalculateRouteKmJob($route->id, $route->fresh()->version);
        $job->forceFinalAttempt = true;
        app()->call([$job, 'handle']);
    };

    $run();
    expect($route->fresh()->km_calc_status)->toBe('DONE');
    $kept = (float) RouteKmHelpers::stops($route)[0]->leg_km;
    $calls = count(app(FakeRoutingService::class)->calls);

    $s->confirmLocation($s->plant1, 4.7100, -74.2200);
    app(RouteKmService::class)->recalculateWithoutBump($route->id);
    $run();

    $fresh = $route->fresh();
    expect($fresh->km_calc_status)->toBe('QUOTA_EXCEEDED')
        ->and($fresh->km_calc_message)->toContain('intente mañana')
        ->and(count(app(FakeRoutingService::class)->calls))->toBe($calls)
        ->and((float) RouteKmHelpers::stops($route)[0]->leg_km)->toBe($kept);
});

test('B1: el buscador tiene además un tope por minuto por organización (429), sumando a todos sus usuarios', function () {
    config(['services.geo.geocoding_per_minute_per_org' => 3, 'services.geo.daily_limits.geocoding' => 1000]);
    Route::middleware(['auth:sanctum', 'throttle:geocoding-suggest'])->get('/api/test-geocoding-org', fn () => response()->json(['ok' => true]));
    $organization = Organization::factory()->create();
    $users = User::factory()->count(4)->create(['tenant_organization_id' => $organization->id]);

    foreach ($users->take(3) as $user) {
        $this->actingAs($user)->getJson('/api/test-geocoding-org')->assertOk();
    }

    $this->actingAs($users[3])->getJson('/api/test-geocoding-org')->assertStatus(429);
    $this->actingAs(User::factory()->create(['tenant_organization_id' => Organization::factory()->create()->id]))->getJson('/api/test-geocoding-org')->assertOk();
});
