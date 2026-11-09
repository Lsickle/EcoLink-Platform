<?php

use App\Models\Locality;
use App\Models\Municipality;
use App\Models\WasteServiceRequest;
use Tests\Support\CollectionRouteScenario;

// Spec 012 US2 (FR-008, FR-009, R9, T036): solicitudes pendientes de programar.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

function cpiPending($test, $actor, string $query = '')
{
    return $test->actingAs($actor)->getJson('/api/admin/collection-routes/pending-items'.$query)->assertOk();
}

test('FR-008: solo APROBADAS que le toca programar a la organización, con residuos aceptados sin programar', function () {
    scrForceStatus($this->s->approvedRequest($this->s->generatorA, $this->s->branchA, WasteServiceRequest::FLOW_DIRECT, [['KG', 5]]), 'UNDER_REVIEW');

    $gestorIds = collect(cpiPending($this, $this->s->gestorUser)->json('data'))->pluck('id')->all();
    expect($gestorIds)->toEqualCanonicalizing([$this->s->requestA->id, $this->s->requestB->id]);

    $subgestor = cpiPending($this, $this->s->subgestorUser);
    expect(collect($subgestor->json('data'))->pluck('id')->all())->toEqualCanonicalizing([$this->s->requestC->id, $this->s->requestCDelegated->id]);

    $this->s->createRoute($this, $this->s->gestorUser, $this->s->routePayload([$this->s->pickupPayload($this->s->requestA)]));

    expect(collect(cpiPending($this, $this->s->gestorUser)->json('data'))->pluck('id')->all())->toBe([$this->s->requestB->id]);
});

test('FR-011: los pendientes traen kg y m3 ya convertidos; gestor_organization_id solo en la cadena', function () {
    $subgestor = collect(cpiPending($this, $this->s->subgestorUser)->json('data'))->keyBy('id');

    expect($subgestor[$this->s->requestC->id]['flow_type'])->toBe('CHAIN')
        ->and($subgestor[$this->s->requestC->id]['gestor_organization_id'])->toBe($this->s->gestor->id)
        ->and($subgestor[$this->s->requestC->id]['items'][0]['estimated_weight_kg'])->toEqual(500)
        ->and($subgestor[$this->s->requestC->id]['items'][0]['estimated_volume_m3'])->toBeNull()
        ->and($subgestor[$this->s->requestCDelegated->id]['flow_type'])->toBe('DELEGATED')
        ->and($subgestor[$this->s->requestCDelegated->id]['gestor_organization_id'])->toBeNull()
        ->and($subgestor[$this->s->requestCDelegated->id]['items'][0]['estimated_volume_m3'])->toEqual(0.4);

    $gestor = collect(cpiPending($this, $this->s->gestorUser)->json('data'))->keyBy('id');
    expect($gestor[$this->s->requestA->id]['gestor_organization_id'])->toBeNull()
        ->and($gestor[$this->s->requestA->id]['scheduling_status'])->toBe('UNSCHEDULED');
});

test('FR-009: filtros por municipio, localidad y búsqueda por código o Generador', function () {
    $municipality = Municipality::factory()->create();
    $locality = Locality::factory()->create(['municipality_id' => $municipality->id]);
    $this->s->branchA->forceFill(['municipality_id' => $municipality->id, 'locality_id' => $locality->id])->save();

    expect(collect(cpiPending($this, $this->s->gestorUser, "?municipality_id={$municipality->id}")->json('data'))->pluck('id')->all())->toBe([$this->s->requestA->id])
        ->and(collect(cpiPending($this, $this->s->gestorUser, "?locality_id={$locality->id}")->json('data'))->pluck('id')->all())->toBe([$this->s->requestA->id])
        ->and(collect(cpiPending($this, $this->s->gestorUser, '?search='.urlencode($this->s->requestB->request_code))->json('data'))->pluck('id')->all())->toBe([$this->s->requestB->id])
        ->and(collect(cpiPending($this, $this->s->gestorUser, '?search='.urlencode($this->s->generatorA->legal_name))->json('data'))->pluck('id')->all())->toBe([$this->s->requestA->id]);
});

test('paginación con tope de 50 por página', function () {
    $page = cpiPending($this, $this->s->gestorUser, '?per_page=1');
    expect($page->json('data'))->toHaveCount(1)
        ->and($page->json('meta.total'))->toBe(2)
        ->and($page->json('meta.last_page'))->toBe(2);

    $this->actingAs($this->s->gestorUser)->getJson('/api/admin/collection-routes/pending-items?per_page=51')->assertUnprocessable();
});
