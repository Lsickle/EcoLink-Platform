<?php

use App\Models\ManifestLoad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ManifestLoadScenario;

// Spec 013 (US5-2, FR-018, FR-019, SC-005, T059): el listado se filtra por acceso.

beforeEach(function () {
    Notification::fake();
    Storage::fake('manifests');
    $this->m = ManifestLoadScenario::make($this);
    $this->a = $this->m->collect($this->m->pickupA);
    $this->b = $this->m->collect($this->m->pickupB);
});

function indexIds($test, $actor, string $query = ''): array
{
    return collect($test->actingAs($actor)->getJson('/api/admin/manifest-loads'.$query)->assertOk()->json('data'))->pluck('id')->sort()->values()->all();
}

test('SC-005: A ve solo los suyos; B (mismo recorrido) no ve los de A; la planta y el personal de EcoLink los ven', function () {
    expect(indexIds($this, $this->m->s->generatorAUser))->toBe([$this->a->id])
        ->and(indexIds($this, $this->m->s->generatorBUser))->toBe([$this->b->id])
        ->and(indexIds($this, $this->m->s->gestorUser))->toBe(collect([$this->a->id, $this->b->id])->sort()->values()->all())
        ->and(indexIds($this, $this->m->s->staffUser()))->toBe(collect([$this->a->id, $this->b->id])->sort()->values()->all());
});

test('FR-019: el Gestor de la cadena ve los de la cadena y no los de la delegada; EcoLink filtra por organization_id', function () {
    $this->m->withChainFlow();
    $chain = $this->m->collect($this->m->pickupC);

    expect(indexIds($this, $this->m->s->gestorUser))->toContain($chain->id)
        ->and(indexIds($this, $this->m->s->staffUser(), '?organization_id='.$this->m->s->subgestor->id))->toBe([$chain->id]);
});

test('FR-019: en la delegada el Gestor de referencia no lo lista', function () {
    $this->m->withDelegatedFlow();
    $delegated = $this->m->collect($this->m->pickupC);

    expect(indexIds($this, $this->m->s->gestorUser))->not->toContain($delegated->id)
        ->and(indexIds($this, $this->m->s->generatorCUser))->toBe([$delegated->id]);
});

test('filtros status y retention; ninguna fila trae planta; per_page como máximo 50', function () {
    $signed = $this->m->signBoth($this->a);

    expect(indexIds($this, $this->m->s->gestorUser, '?status=SIGNED'))->toBe([$signed->id])
        ->and(indexIds($this, $this->m->s->gestorUser, '?retention=expired'))->toBe([]);

    // El trigger protege retention_until de un firmado (RN-MAN-019): se viaja al futuro.
    $this->travelTo(now()->addYears(ManifestLoad::RETENTION_YEARS + 1));
    expect(indexIds($this, $this->m->s->gestorUser, '?retention=expired'))->toBe([$signed->id])
        ->and(indexIds($this, $this->m->s->gestorUser, '?retention=active'))->toBe([$this->b->id]);

    $response = $this->actingAs($this->m->s->gestorUser)->getJson('/api/admin/manifest-loads?per_page=500')->assertOk();
    expect($response->json('per_page'))->toBe(50)
        ->and(json_encode($response->json('data')))->not->toContain('Planta Mosquera')->not->toContain('destination');
});

test('sin N+1: el número de consultas no crece con las filas', function () {
    $count = function () {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($this->m->s->gestorUser)->getJson('/api/admin/manifest-loads?per_page=50')->assertOk();

        return count(DB::getQueryLog());
    };

    $few = $count();
    foreach (range(1, 6) as $i) {
        ManifestLoad::factory()->create(['tenant_organization_id' => $this->m->s->gestor->id, 'carrier_organization_id' => $this->m->s->gestor->id]);
    }

    expect($count())->toBe($few);
});
