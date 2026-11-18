<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\TransportRoute;
use App\Models\UnloadReception;
use App\Models\UnloadReceptionGroup;
use App\Models\UnloadRequest;
use App\Models\UnloadRequestStatus;
use Illuminate\Support\Facades\DB;
use Tests\Support\CollectionRouteScenario;

// Revisión de código spec 015 (hallazgos 4 y 5, contracts §2 y §4): los
// listados `GET /unload-receptions` (planta y transportador) y
// `GET /unload-receptions/pending-unload` filtran el acceso EN LA CONSULTA
// (receptora + Solicitud de Descargue accesible; transportador + recorridos
// visibles), así que `total`/`last_page` cuentan solo lo visible y no revelan
// registros ajenos; y no hacen N+1 (número de consultas constante).

beforeEach(function () {
    CollectionRouteScenario::seedCatalogs($this);
    $this->carrier = CollectionRouteScenario::organization('GESTOR');
    $this->plantOrganization = CollectionRouteScenario::organization('GESTOR');
    $this->plant = Branch::factory()->create(['organization_id' => $this->plantOrganization->id]);
    $this->logistics = actorWithSeededRoles(['LOGÍSTICA'], $this->carrier->id);
    $this->plantUser = actorWithSeededRoles(['OPERACIONES'], $this->plantOrganization->id);
});

function urlStatusId(string $code): int
{
    return (int) UnloadRequestStatus::query()->where('code', $code)->value('id');
}

/** Recepción DECLARED en la planta, de un recorrido (trip, En ruta) de `$routeOrganization`. */
function urlReception($test, ?Organization $routeOrganization = null, string $urStatus = 'APPROVED', array $overrides = []): UnloadReception
{
    $route = TransportRoute::factory()->trip('EJEC')->create(['organization_id' => ($routeOrganization ?? $test->carrier)->id]);
    $unloadRequest = UnloadRequest::factory()->create([
        'tenant_organization_id' => $route->organization_id,
        'carrier_organization_id' => $route->organization_id,
        'receiving_branch_id' => $test->plant->id,
        'transport_route_id' => $route->id,
        'unload_request_status_id' => urlStatusId($urStatus),
    ]);

    $reception = UnloadReception::factory()->create([
        'transport_route_id' => $route->id,
        'receiving_branch_id' => $test->plant->id,
        'unload_request_id' => $unloadRequest->id,
        'status' => UnloadReception::STATUS_DECLARED,
        'declared_at' => now(),
        ...$overrides,
    ]);
    UnloadReceptionGroup::factory()->create(['unload_reception_id' => $reception->id, 'gestor_organization_id' => $test->plantOrganization->id]);

    return $reception;
}

function urlQueries(callable $callback): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

test('hallazgo 4: lista de la planta -- total y last_page cuentan solo las de una Solicitud de Descargue accesible', function () {
    $visible = collect(range(1, 3))->map(fn () => urlReception($this));
    // UR en Borrador de otro transportador: la receptora no la ve (`UnloadRequest::isAccessibleBy`).
    $other = CollectionRouteScenario::organization('TRANSPORTER');
    urlReception($this, $other, 'DRAFT');
    urlReception($this, $other, 'DRAFT');

    $first = $this->actingAs($this->plantUser)->getJson('/api/admin/unload-receptions?side=plant&per_page=2')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.last_page', 2);
    $second = $this->actingAs($this->plantUser)->getJson('/api/admin/unload-receptions?side=plant&per_page=2&page=2')->assertOk()
        ->assertJsonCount(1, 'data');

    expect(collect([...$first->json('data'), ...$second->json('data')])->pluck('id')->all())->toEqualCanonicalizing($visible->pluck('id')->all());
});

test('hallazgo 4: lista del transportador -- total y last_page cuentan solo las de sus recorridos visibles', function () {
    $visible = collect(range(1, 3))->map(fn () => urlReception($this));
    // Fila con el tenant del transportador pero de un recorrido de otra organización: no se ve.
    $other = CollectionRouteScenario::organization('TRANSPORTER');
    foreach (range(1, 2) as $ignored) {
        urlReception($this, $other)->forceFill(['tenant_organization_id' => $this->carrier->id])->save();
    }

    $first = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&per_page=2')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.last_page', 2);
    $second = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&per_page=2&page=2')->assertOk()
        ->assertJsonCount(1, 'data');

    expect(collect([...$first->json('data'), ...$second->json('data')])->pluck('id')->all())->toEqualCanonicalizing($visible->pluck('id')->all());
});

test('hallazgo 4: pendientes de descargue -- total y last_page cuentan solo los de recorridos visibles', function () {
    $visible = collect(range(1, 3))->map(fn () => urlReception($this)->groups()->sole());
    $other = CollectionRouteScenario::organization('TRANSPORTER');
    $hidden = collect(range(1, 2))->map(function () use ($other) {
        $reception = urlReception($this, $other);
        $reception->forceFill(['tenant_organization_id' => $this->carrier->id])->save();

        return $reception->groups()->sole();
    });
    UnloadReceptionGroup::query()->whereKey([...$visible->pluck('id'), ...$hidden->pluck('id')])->update(['pending_unload' => true]);

    $first = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions/pending-unload?per_page=2')->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 3)
        ->assertJsonPath('meta.last_page', 2);
    $second = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions/pending-unload?per_page=2&page=2')->assertOk()
        ->assertJsonCount(1, 'data');

    expect(collect([...$first->json('data'), ...$second->json('data')])->pluck('group_id')->all())->toEqualCanonicalizing($visible->pluck('id')->all());
});

test('hallazgo 5: los tres listados hacen el mismo número de consultas con 1 fila que con 4 (sin N+1)', function () {
    $first = urlReception($this);
    $first->groups()->update(['pending_unload' => true]);

    $endpoints = [
        [$this->plantUser, '/api/admin/unload-receptions?side=plant'],
        [$this->logistics, '/api/admin/unload-receptions?side=carrier'],
        [$this->logistics, '/api/admin/unload-receptions/pending-unload'],
    ];
    // Primera llamada para calentar lo que se resuelve una vez por proceso.
    foreach ($endpoints as [$actor, $uri]) {
        $this->actingAs($actor)->getJson($uri)->assertOk()->assertJsonCount(1, 'data');
    }
    $withOne = collect($endpoints)->map(fn ($endpoint) => urlQueries(fn () => $this->actingAs($endpoint[0])->getJson($endpoint[1])->assertOk()))->all();

    foreach (range(1, 3) as $ignored) {
        urlReception($this)->groups()->update(['pending_unload' => true]);
    }
    $withFour = collect($endpoints)->map(fn ($endpoint) => urlQueries(fn () => $this->actingAs($endpoint[0])->getJson($endpoint[1])->assertOk()->assertJsonCount(4, 'data')))->all();

    expect($withFour)->toBe($withOne);
});

// Spec 017 (T012, contracts/api.md, aclaraciones 3 y 8): `since=30d` en la
// lista del transportador limita la conciliación a los descargues de los
// últimos 30 días; sin el parámetro, la lista no cambia.

test('spec 017 T012 aclaración 8: since solo acepta 30d; otro valor -> 422', function () {
    foreach (['7d', '30', 'all'] as $value) {
        $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=1&since='.$value)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('since');
    }
});

test('spec 017 T012 aclaración 3: since=30d deja solo los descargues fuera de tolerancia pesados en los últimos 30 días; sin el parámetro, todos', function () {
    $recent = urlReception($this, overrides: ['requires_conciliation' => true, 'weighed_at' => now()->subDays(29)]);
    $today = urlReception($this, overrides: ['requires_conciliation' => true, 'weighed_at' => now()]);
    urlReception($this, overrides: ['requires_conciliation' => true, 'weighed_at' => now()->subDays(31)]);
    urlReception($this, overrides: ['requires_conciliation' => false, 'weighed_at' => now()]);

    $windowed = $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=1&since=30d')->assertOk()
        ->assertJsonPath('meta.total', 2);
    expect(collect($windowed->json('data'))->pluck('id')->all())->toEqualCanonicalizing([$recent->id, $today->id]);

    $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&requires_conciliation=1')->assertOk()
        ->assertJsonPath('meta.total', 3);
    $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier')->assertOk()
        ->assertJsonPath('meta.total', 4);
});

test('spec 017 T036a: since solo vale del lado del transportador; en el lado planta da 422', function () {
    $this->actingAs($this->plantUser)->getJson('/api/admin/unload-receptions?side=plant&since=30d')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('since');
    // Por defecto la planta (con `unload_receptions.weigh`) cae en el lado planta: también 422.
    $this->actingAs($this->plantUser)->getJson('/api/admin/unload-receptions?since=30d')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('since');
    $this->actingAs($this->logistics)->getJson('/api/admin/unload-receptions?side=carrier&since=30d')->assertOk();
});
