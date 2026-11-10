<?php

use App\Jobs\SuggestBranchLocationsJob;
use App\Models\Branch;
use App\Models\BranchGeolocationBatch;
use App\Models\Municipality;
use App\Services\BranchGeolocationService;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (US6, FR-005, P10, contracts "Lote de sugerencias", T107).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->municipality = Municipality::factory()->create();
    $this->branches = Branch::factory()->count(3)->create(['organization_id' => $this->s->generatorA->id, 'address' => 'Cl 80', 'municipality_id' => $this->municipality->id]);
    $this->admin = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorA->id);
    $this->url = '/api/admin/branches/location-suggestions/batches';
});

test('P10: el ADMINISTRADOR lanza para su organización (202); un organization_id ajeno es 422', function () {
    Queue::fake();

    $data = $this->actingAs($this->admin)->postJson($this->url, ['organization_id' => null])->assertStatus(202)->json('data');

    expect($data)->toMatchArray(['status' => 'QUEUED', 'organization_id' => $this->s->generatorA->id, 'total' => 3, 'processed' => 0])
        ->and($data['estimated_seconds_left'])->toBe(3.3);
    Queue::assertPushedOn('geo-geocode', SuggestBranchLocationsJob::class);

    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorB->id))->postJson($this->url, ['organization_id' => $this->s->generatorA->id])
        ->assertStatus(422)->assertJsonValidationErrors('organization_id');
});

test('P10: staff lanza para todas (organization_id null) o para una; LOGÍSTICA y la programadora sin branches.update, 403', function () {
    Queue::fake();
    $staff = $this->s->staffUser();

    $this->actingAs($staff)->postJson($this->url, ['organization_id' => $this->s->generatorA->id])->assertStatus(202)->assertJsonPath('data.organization_id', $this->s->generatorA->id);
    $this->actingAs($staff)->postJson($this->url, [])->assertStatus(202)->assertJsonPath('data.organization_id', null);

    $this->actingAs($this->s->gestorUser)->postJson($this->url, [])->assertForbidden();
});

test('409 con un lote activo del mismo alcance; 422 sin sedes; include_not_found', function () {
    Queue::fake();
    $active = $this->actingAs($this->admin)->postJson($this->url, [])->assertStatus(202)->json('data');

    $this->actingAs($this->admin)->postJson($this->url, [])->assertStatus(409)->assertJsonPath('data.id', $active['id']);

    BranchGeolocationBatch::query()->whereKey($active['id'])->update(['status' => 'DONE']);
    Branch::query()->whereIn('id', $this->branches->pluck('id'))->update(['location_suggestion_status' => 'NOT_FOUND']);

    $this->actingAs($this->admin)->postJson($this->url, [])->assertStatus(422);
    $this->actingAs($this->admin)->postJson($this->url, ['include_not_found' => true])->assertStatus(202)->assertJsonPath('data.total', 3);
});

test('GET con progreso y mismo permiso que el que lo lanzó; cancel detiene el siguiente bloque', function () {
    Queue::fake();
    $batch = $this->actingAs($this->admin)->postJson($this->url, [])->json('data');

    $this->actingAs($this->admin)->getJson("{$this->url}/{$batch['id']}")->assertOk()
        ->assertJsonStructure(['data' => ['id', 'status', 'organization_id', 'total', 'processed', 'found', 'not_found', 'failed', 'cache_hits', 'estimated_seconds_left', 'message', 'started_at', 'finished_at']]);
    $this->actingAs(actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorB->id))->getJson("{$this->url}/{$batch['id']}")->assertNotFound();
    $this->actingAs($this->s->staffUser())->getJson("{$this->url}/{$batch['id']}")->assertOk();

    $this->actingAs($this->admin)->postJson("{$this->url}/{$batch['id']}/cancel")->assertOk()->assertJsonPath('data.status', 'CANCELLED');

    (new SuggestBranchLocationsJob($batch['id']))->handle(app(BranchGeolocationService::class));
    expect(Branch::query()->whereIn('id', $this->branches->pluck('id'))->where('location_status', 'PENDING')->count())->toBe(0);
});

test('US6-1: con la cola sync el lote procesa todas las sedes y las deja por confirmar', function () {
    $this->actingAs($this->admin)->postJson($this->url, [])->assertStatus(202);

    $batch = BranchGeolocationBatch::query()->sole();
    expect($batch->status)->toBe('DONE')
        ->and($batch->processed)->toBe(3)
        ->and($batch->found)->toBe(3)
        ->and(Branch::query()->whereIn('id', $this->branches->pluck('id'))->pluck('location_status')->unique()->all())->toBe(['PENDING']);
});

test('hallazgo web 2026-11-10: GET batches/active devuelve el lote activo del alcance del actor (o null) con el mismo progreso', function () {
    Queue::fake();
    $active = "{$this->url}/active";

    $this->actingAs($this->admin)->getJson($active)->assertOk()->assertExactJson(['data' => null]);

    $started = $this->actingAs($this->admin)->postJson($this->url, [])->assertStatus(202)->json('data');
    $data = $this->actingAs($this->admin)->getJson($active)->assertOk()->json('data');
    expect($data)->toBe($started);

    // Otra organización no ve el lote ajeno.
    $other = actorWithSeededRoles(['ADMINISTRADOR'], $this->s->generatorB->id);
    $this->actingAs($other)->getJson($active)->assertOk()->assertExactJson(['data' => null]);

    // Staff: por organización, o el global con organization_id ausente.
    $staff = $this->s->staffUser();
    $this->actingAs($staff)->getJson("{$active}?organization_id={$this->s->generatorA->id}")->assertOk()->assertJsonPath('data.id', $started['id']);
    $this->actingAs($staff)->getJson($active)->assertOk()->assertExactJson(['data' => null]);

    // Un ADMINISTRADOR no consulta otra organización; sin branches.update, 403.
    $this->actingAs($other)->getJson("{$active}?organization_id={$this->s->generatorA->id}")->assertStatus(422);
    $this->actingAs($this->s->gestorUser)->getJson($active)->assertForbidden();

    // Al terminar, ya no está activo.
    BranchGeolocationBatch::query()->whereKey($started['id'])->update(['status' => 'DONE']);
    $this->actingAs($this->admin)->getJson($active)->assertOk()->assertExactJson(['data' => null]);
});
