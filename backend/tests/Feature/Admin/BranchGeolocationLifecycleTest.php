<?php

use App\Jobs\SuggestBranchLocationJob;
use App\Models\Branch;
use App\Models\BranchType;
use App\Models\Municipality;
use App\Services\BranchGeolocationService;
use App\Services\Geo\Contracts\Geocoder;
use App\Services\Geo\Data\GeocodeCandidate;
use App\Services\Geo\Data\GeocodeQuery;
use App\Services\Geo\Exceptions\GeoException;
use App\Services\Geo\Exceptions\GeoServiceUnavailable;
use App\Services\Geo\FakeGeocoder;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (FR-001, FR-004, US1-4, contracts "POST/PUT /branches", T052).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create(['name' => 'Bogotá D.C.']);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id);
});

function geoBranchPayload(Municipality $municipality, array $overrides = []): array
{
    return array_replace([
        'branch_type_id' => BranchType::factory()->create()->id,
        'name' => 'Sede Norte',
        'country_id' => $municipality->department->country_id,
        'department_id' => $municipality->department_id,
        'municipality_id' => $municipality->id,
        'address' => 'Cl 80 # 70-15',
    ], $overrides);
}

test('POST /branches con location nace CONFIRMED con el creador; aplica las advertencias de confirm', function () {
    $this->actingAs($this->admin)->postJson('/api/admin/branches', geoBranchPayload($this->municipality, ['location' => ['latitude' => -12.04, 'longitude' => -77.04]]))
        ->assertStatus(422)->assertJsonPath('location.warnings.0.code', 'OUTSIDE_COLOMBIA');

    $id = $this->actingAs($this->admin)->postJson('/api/admin/branches', geoBranchPayload($this->municipality, ['location' => ['latitude' => 4.70, 'longitude' => -74.08, 'acknowledge_warnings' => true]]))
        ->assertCreated()->assertJsonPath('branch.location.status', 'CONFIRMED')->json('branch.id');

    $branch = Branch::query()->find($id);
    expect($branch->location_status)->toBe('CONFIRMED')
        ->and($branch->location_confirmed_by)->toBe($this->admin->id)
        ->and($branch->location_confirmed_by_organization_id)->toBe($this->s->generatorA->id);
});

test('POST /branches sin location nace NONE y despacha la sugerencia después del commit en la cola geo-geocode (B1)', function () {
    Queue::fake();

    $id = $this->actingAs($this->admin)->postJson('/api/admin/branches', geoBranchPayload($this->municipality))->assertCreated()->json('branch.id');

    expect(Branch::query()->find($id)->location_status)->toBe('NONE');
    Queue::assertPushedOn('geo-geocode', SuggestBranchLocationJob::class, fn (SuggestBranchLocationJob $job) => $job->branchId === $id);
});

test('SuggestBranchLocationJob deja la sede por confirmar con su sugerencia (cola sync)', function () {
    $id = $this->actingAs($this->admin)->postJson('/api/admin/branches', geoBranchPayload($this->municipality))->assertCreated()->json('branch.id');

    $branch = Branch::query()->find($id);
    expect($branch->location_status)->toBe('PENDING')
        ->and($branch->suggested_latitude)->not->toBeNull()
        ->and($branch->location_suggestion_status)->toBe('FOUND');
});

test('FR-004/US1-4: cambiar la dirección de una CONFIRMED la vuelve PENDING, conserva el punto anterior y re-sugiere', function (string $field) {
    Queue::fake();
    $branch = $this->s->branchA;
    $branch->forceFill(['municipality_id' => $this->municipality->id, 'department_id' => $this->municipality->department_id, 'address' => 'Cl 80 # 70-15', 'country_id' => $this->municipality->department->country_id])->save();
    $this->s->confirmLocation($branch, 4.69, -74.08);
    $branch->forceFill(['suggested_latitude' => 4.6, 'suggested_longitude' => -74.1])->save();
    $version = $branch->fresh()->location_version;

    $other = Municipality::factory()->create(['department_id' => $this->municipality->department_id]);
    $change = match ($field) {
        'address' => ['address' => 'Cl 100 # 15-20'],
        'municipality_id' => ['municipality_id' => $other->id],
    };

    $this->actingAs($this->admin)->putJson("/api/admin/branches/{$branch->id}", $change)
        ->assertOk()->assertJsonPath('location_reset', true)->assertJsonPath('branch.location.status', 'PENDING');

    $fresh = $branch->fresh();
    expect($fresh->location_status)->toBe('PENDING')
        ->and($fresh->latitude)->toBe(4.69)
        ->and($fresh->suggested_latitude)->toBeNull()
        ->and($fresh->location_version)->toBe($version + 1);

    Queue::assertPushedOn('geo-geocode', SuggestBranchLocationJob::class);
})->with(['address', 'municipality_id']);

test('FR-004: otro cambio no toca la ubicación; latitude/longitude en PUT /branches se ignoran', function () {
    $branch = $this->s->confirmLocation($this->s->branchA, 4.69, -74.08);

    $this->actingAs($this->admin)->putJson("/api/admin/branches/{$branch->id}", ['name' => 'Sede A renombrada', 'latitude' => 1, 'longitude' => 2])
        ->assertOk()->assertJsonPath('location_reset', false)->assertJsonPath('branch.location.latitude', 4.69);

    expect($branch->fresh()->latitude)->toBe(4.69)->and($branch->fresh()->location_status)->toBe('CONFIRMED');
});

test('GET /branches y /branches/{id} suman location estándar, sin columnas crudas de ubicación', function () {
    $this->s->confirmLocation($this->s->branchA, 4.69, -74.08);

    $show = $this->actingAs($this->admin)->getJson("/api/admin/branches/{$this->s->branchA->id}")->assertOk()->json('branch');
    expect($show['location'])->toBe(['status' => 'CONFIRMED', 'latitude' => 4.69, 'longitude' => -74.08])
        ->and($show)->not->toHaveKey('suggested_latitude')
        ->and($show)->not->toHaveKey('location_confirmed_by');

    $index = $this->actingAs($this->admin)->getJson('/api/admin/branches')->assertOk()->json('data');
    expect(collect($index)->firstWhere('id', $this->s->branchA->id)['location']['status'])->toBe('CONFIRMED');
});

test('el job no despierta al buscador si la sede no tiene dirección o municipio', function () {
    $fake = app(FakeGeocoder::class);
    $branch = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'municipality_id' => null]);

    (new SuggestBranchLocationJob($branch->id))->handle(app(BranchGeolocationService::class));

    expect($fake->queries)->toBe([])->and($branch->fresh()->location_status)->toBe('NONE');
});

/**
 * B2 (revisión de seguridad 2026-11-10): la consulta al buscador ocurre fuera
 * del candado; si mientras tanto alguien confirmó la sede o cambió su
 * dirección, la sugerencia vieja no se escribe.
 */
function geoGeocoderThatMeanwhile(Closure $meanwhile): Geocoder
{
    return new class($meanwhile) implements Geocoder
    {
        public function __construct(private readonly Closure $meanwhile) {}

        public function search(GeocodeQuery $query): array
        {
            ($this->meanwhile)();

            return [new GeocodeCandidate(4.61, -74.11, 'Resultado viejo')];
        }

        public function providerKey(): string
        {
            return 'fake';
        }

        public function attribution(): string
        {
            return 'prueba';
        }
    };
}

test('B2: si la sede se confirmó mientras se consultaba el buscador, la sugerencia en segundo plano no se escribe', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80 # 70-15', 'municipality_id' => $this->municipality->id]);
    $version = $branch->location_version;
    $this->app->instance(Geocoder::class, geoGeocoderThatMeanwhile(fn () => $this->s->confirmLocation(Branch::query()->find($branch->id), 4.70, -74.08)));

    expect(app(BranchGeolocationService::class)->suggestInBackground($branch))->toBeNull();

    $fresh = $branch->fresh();
    expect($fresh->location_status)->toBe('CONFIRMED')
        ->and($fresh->suggested_latitude)->toBeNull()
        ->and($fresh->location_suggestion_status)->toBeNull()
        ->and($fresh->location_version)->toBe($version + 1);
});

test('B2: si la dirección cambió mientras se consultaba el buscador, la sugerencia vieja no se escribe', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80 # 70-15', 'municipality_id' => $this->municipality->id]);
    $this->app->instance(Geocoder::class, geoGeocoderThatMeanwhile(fn () => Branch::query()->whereKey($branch->id)->update(['address' => 'Cra 7 # 12-30'])));

    expect(app(BranchGeolocationService::class)->suggestInBackground($branch))->toBeNull();

    $fresh = $branch->fresh();
    expect($fresh->suggested_latitude)->toBeNull()
        ->and($fresh->location_status)->toBe('NONE');
});

test('B2: el FAILED por una caída del buscador tampoco pisa una sede que se confirmó mientras tanto', function () {
    $branch = Branch::factory()->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80 # 70-15', 'municipality_id' => $this->municipality->id]);
    $this->app->instance(Geocoder::class, new class($this->s, $branch->id) implements Geocoder
    {
        public function __construct(private readonly CollectionRouteScenario $s, private readonly int $branchId) {}

        public function search(GeocodeQuery $query): array
        {
            $this->s->confirmLocation(Branch::query()->find($this->branchId), 4.70, -74.08);

            throw GeoServiceUnavailable::for(GeoException::SERVICE_GEOCODER);
        }

        public function providerKey(): string
        {
            return 'fake';
        }

        public function attribution(): string
        {
            return 'prueba';
        }
    });

    expect(fn () => app(BranchGeolocationService::class)->suggestInBackground($branch))->toThrow(GeoServiceUnavailable::class);
    expect($branch->fresh()->location_suggestion_status)->toBeNull();
});
