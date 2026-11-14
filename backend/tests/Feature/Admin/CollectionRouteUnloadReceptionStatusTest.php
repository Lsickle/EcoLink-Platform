<?php

use App\Models\UnloadReception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (contracts §1): el detalle del recorrido expone, por parada UNLOAD,
// el estado de su recepción (`reception`), sin crearla y sin N+1.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->r = UnloadReceptionScenario::make($this);
    $this->m = $this->r->m;
    $this->s = $this->m->s;
});

function crursStop(array $json, int $stopId): array
{
    return collect($json['collection_route']['stops'])->firstWhere('id', $stopId);
}

test('spec 015: la parada UNLOAD trae reception null sin crearla, y {id, status, mode, requires_conciliation} una vez abierta', function () {
    $uri = "/api/admin/collection-routes/{$this->m->route->id}";

    $before = $this->actingAs($this->s->gestorUser)->getJson($uri)->assertOk()->json();
    expect(crursStop($before, $this->m->unload->id))->toHaveKey('reception')
        ->and(crursStop($before, $this->m->unload->id)['reception'])->toBeNull()
        ->and(crursStop($before, $this->m->pickupA->id))->not->toHaveKey('reception')
        ->and(UnloadReception::query()->count())->toBe(0);

    $this->r->loadAll();
    $this->r->openReception($this->m->unload)->assertOk();
    $reception = UnloadReception::query()->sole();
    $reception->forceFill(['requires_conciliation' => true])->saveQuietly();

    $after = $this->actingAs($this->s->gestorUser)->getJson($uri)->assertOk()->json();
    expect(crursStop($after, $this->m->unload->id)['reception'])->toBe([
        'id' => $reception->id,
        'status' => UnloadReception::STATUS_OPEN,
        'mode' => UnloadReception::MODE_PLATFORM,
        'requires_conciliation' => true,
    ]);
});

test('spec 015: la recepción de las paradas se carga en una sola consulta (sin N+1)', function () {
    $this->r->loadAll();
    $this->r->openReception($this->m->unload)->assertOk();

    DB::enableQueryLog();
    $this->actingAs($this->s->gestorUser)->getJson("/api/admin/collection-routes/{$this->m->route->id}")->assertOk();
    $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'from "unload_receptions"'));
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1);
});
