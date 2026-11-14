<?php

use App\Models\Branch;
use App\Models\Organization;
use App\Models\SubgestorGestorRelationship;
use Tests\Support\CollectionRouteScenario;

// Spec 012 (edge case "Planta de descargue", FR-015): plantas donde puede
// descargar la organización que programa. Mismo criterio que la validación
// de `CollectionRouteEditor` al guardar (`unloadScope()`).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
});

function crubList($test, $actor, array $serviceRequestIds = [], array $extra = [])
{
    $query = http_build_query(['service_request_ids' => $serviceRequestIds, ...$extra]);

    return $test->actingAs($actor)->getJson('/api/admin/collection-routes/unload-branches'.($query === '' ? '' : '?'.$query));
}

function crubIds($response): array
{
    return collect($response->assertOk()->json('data'))->pluck('id')->all();
}

test('directo (Gestor): solo sus plantas activas, con la forma mínima', function () {
    $inactive = Branch::factory()->create(['organization_id' => $this->s->gestor->id, 'is_active' => false]);

    $response = crubList($this, $this->s->gestorUser, [$this->s->requestA->id]);

    expect(crubIds($response))->toEqualCanonicalizing([$this->s->plant1->id, $this->s->plant2->id, $this->s->base->id])
        ->not->toContain($inactive->id);

    $plant = collect($response->json('data'))->firstWhere('id', $this->s->plant1->id);
    expect(array_keys($plant))->toEqualCanonicalizing(['id', 'name', 'address', 'municipality', 'organization', 'is_own'])
        ->and($plant['organization'])->toBe(['id' => $this->s->gestor->id, 'legal_name' => $this->s->gestor->legal_name])
        ->and($plant['is_own'])->toBeTrue();
});

test('cadena con vínculo vigente: todas las sedes propias del Subgestor y, del Gestor, solo la del tratamiento evaluado (MEDIO 3)', function () {
    $response = crubList($this, $this->s->subgestorUser, [$this->s->requestC->id]);

    expect(crubIds($response))->toEqualCanonicalizing([
        $this->s->subgestorPlant->id, $this->s->subgestorBase->id,
        $this->s->plant1->id,
    ]);

    $byId = collect($response->json('data'))->keyBy('id');
    expect($byId[$this->s->plant1->id]['is_own'])->toBeFalse()
        ->and($byId[$this->s->plant1->id]['organization'])->toBe(['id' => $this->s->gestor->id, 'legal_name' => $this->s->gestor->legal_name])
        ->and($byId[$this->s->subgestorPlant->id]['is_own'])->toBeTrue();
});

test('cadena con vínculo inactivo: no aparecen las plantas del Gestor, y guardar con una de ellas -> 422', function () {
    SubgestorGestorRelationship::query()
        ->where('subgestor_organization_id', $this->s->subgestor->id)
        ->where('gestor_organization_id', $this->s->gestor->id)
        ->update(['is_active' => false]);

    expect(crubIds(crubList($this, $this->s->subgestorUser, [$this->s->requestC->id])))
        ->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);

    $this->actingAs($this->s->subgestorUser)->postJson('/api/admin/collection-routes', $this->s->subgestorRoutePayload([
        $this->s->pickupPayload($this->s->requestC),
        $this->s->unloadPayload($this->s->plant1),
    ]))->assertUnprocessable()->assertJsonValidationErrors('stops.1.unload_branch_id');
});

test('cadena con vínculo borrado: no aparecen las plantas del Gestor', function () {
    SubgestorGestorRelationship::query()
        ->where('subgestor_organization_id', $this->s->subgestor->id)
        ->where('gestor_organization_id', $this->s->gestor->id)
        ->delete();

    expect(crubIds(crubList($this, $this->s->subgestorUser, [$this->s->requestC->id])))
        ->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);
});

test('delegado: solo las plantas del Subgestor, aunque tenga vínculo vigente con el Gestor', function () {
    expect(crubIds(crubList($this, $this->s->subgestorUser, [$this->s->requestCDelegated->id])))
        ->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);
});

test('sin solicitudes indicadas: solo las plantas propias', function () {
    expect(crubIds(crubList($this, $this->s->subgestorUser)))
        ->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);
});

test('otra organización sin vínculo que pasa una solicitud ajena: no ve nada ajeno', function () {
    $other = CollectionRouteScenario::organization('SUBGESTOR');
    $otherPlant = Branch::factory()->create(['organization_id' => $other->id]);
    $otherUser = actorWithSeededRoles(['LOGÍSTICA'], $other->id);

    expect(crubIds(crubList($this, $otherUser, [$this->s->requestC->id, $this->s->requestA->id])))->toBe([$otherPlant->id]);
});

test('Generador: 403', function () {
    crubList($this, $this->s->generatorCUser, [$this->s->requestC->id])->assertForbidden();
});

test('usuario sin organización: 403', function () {
    $orphan = actorWithSeededRoles(['LOGÍSTICA']);

    crubList($this, $orphan)->assertForbidden();
});

test('organization_id prohibido para quien no es EcoLink', function () {
    crubList($this, $this->s->gestorUser, [], ['organization_id' => Organization::factory()->create()->id])
        ->assertUnprocessable()->assertJsonValidationErrors('organization_id');
});

/** Spec 015 (aclaración 16): el Subgestor también trata residuos (rol GESTOR activo). */
function crubMakeSubgestorGestor($test): void
{
    \App\Models\OrganizationBusinessRole::query()->create([
        'organization_id' => $test->s->subgestor->id,
        'business_role_id' => \App\Models\BusinessRole::query()->where('code', 'GESTOR')->value('id'),
        'assigned_at' => now(), 'is_active' => true, 'operates_in_platform' => true,
    ]);
}

test('aclaración 16: no ofrece la planta de otro gestor para las recolecciones dadas (cadena con Subgestor que trata residuos)', function () {
    crubMakeSubgestorGestor($this);

    expect(crubIds(crubList($this, $this->s->subgestorUser, [$this->s->requestC->id])))
        ->toEqualCanonicalizing([$this->s->plant1->id]);
});

test('aclaración 16: una planta se ofrece si sirve al menos a una de las recolecciones (la delegada con planta del Subgestor)', function () {
    crubMakeSubgestorGestor($this);

    expect(crubIds(crubList($this, $this->s->subgestorUser, [$this->s->requestC->id, $this->s->requestCDelegated->id])))
        ->toContain($this->s->subgestorPlant->id, $this->s->subgestorBase->id, $this->s->plant1->id);
});

test('aclaración 16: sin recolecciones no hay contexto y se listan las sedes propias (el 422 queda al guardar)', function () {
    crubMakeSubgestorGestor($this);

    expect(crubIds(crubList($this, $this->s->subgestorUser)))
        ->toEqualCanonicalizing([$this->s->subgestorPlant->id, $this->s->subgestorBase->id]);
});
