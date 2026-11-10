<?php

use App\Models\Branch;
use App\Models\GeneratorGestorRelationship;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (FR-006 "prevalece", P3, T047).

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->url = fn (Branch $branch) => "/api/admin/branches/{$branch->id}/location";
});

function geoConfirm($test, $user, Branch $branch, float $latitude, float $longitude)
{
    return $test->actingAs($user)->postJson("/api/admin/branches/{$branch->id}/location/confirm", [
        'expected_location_version' => $branch->fresh()->location_version,
        'latitude' => $latitude, 'longitude' => $longitude, 'acknowledge_warnings' => true,
    ]);
}

test('FR-006: con la confirmación de la dueña, la programadora recibe 409 al confirmar y al sugerir, y GET la bloquea', function () {
    $branch = $this->s->branchA;
    geoConfirm($this, $this->s->generatorAUser, $branch, 4.74, -74.08)->assertOk();

    geoConfirm($this, $this->s->gestorUser, $branch, 4.75, -74.09)
        ->assertStatus(409)->assertJsonPath('code', 'LOCATION_CONFIRMED_BY_OWNER');
    $this->actingAs($this->s->gestorUser)->postJson(($this->url)($branch).'/suggest', ['expected_location_version' => $branch->fresh()->location_version])
        ->assertStatus(409)->assertJsonPath('code', 'LOCATION_CONFIRMED_BY_OWNER');

    $this->actingAs($this->s->gestorUser)->getJson(($this->url)($branch))->assertOk()
        ->assertJsonPath('data.can_confirm', false)
        ->assertJsonPath('data.can_suggest', false)
        ->assertJsonPath('data.blocked_reason', 'LOCATION_CONFIRMED_BY_OWNER');

    expect($branch->fresh()->latitude)->toBe(4.74);
});

test('FR-006: la dueña sobrescribe lo que confirmó una programadora', function () {
    $branch = $this->s->branchA;
    geoConfirm($this, $this->s->gestorUser, $branch, 4.75, -74.09)->assertOk()->assertJsonPath('data.confirmed.by_owner', false);

    geoConfirm($this, $this->s->generatorAUser, $branch, 4.74, -74.08)->assertOk()->assertJsonPath('data.confirmed.by_owner', true);

    expect($branch->fresh()->location_confirmed_by_organization_id)->toBe($this->s->generatorA->id);
});

test('P3: dos programadoras se sobrescriben entre sí y queda la última; solo la dueña bloquea', function () {
    $s = $this->s;
    // La sede C también recibe una solicitud directa de G: G y S programan para ella.
    $s->approvedRequest($s->generatorC, $s->branchC, 'DIRECT', [['KG', 10]]);
    GeneratorGestorRelationship::query()->create(['generator_organization_id' => $s->generatorC->id, 'gestor_organization_id' => $s->gestor->id]);

    geoConfirm($this, $s->gestorUser, $s->branchC, 4.86, -74.03)->assertOk();
    geoConfirm($this, $s->subgestorUser, $s->branchC, 4.87, -74.04)->assertOk();
    expect($s->branchC->fresh()->location_confirmed_by_organization_id)->toBe($s->subgestor->id);

    geoConfirm($this, $s->gestorUser, $s->branchC, 4.865, -74.035)->assertOk();
    expect($s->branchC->fresh()->location_confirmed_by_organization_id)->toBe($s->gestor->id)
        ->and($s->branchC->fresh()->location_confirmed_by)->toBe($s->gestorUser->id);
});

test('FR-004: tras un cambio de dirección (PENDING) la programadora vuelve a poder confirmar', function () {
    $branch = $this->s->branchA;
    geoConfirm($this, $this->s->generatorAUser, $branch, 4.74, -74.08)->assertOk();
    $branch->forceFill(['location_status' => 'PENDING'])->save();

    geoConfirm($this, $this->s->gestorUser, $branch, 4.75, -74.09)->assertOk();
});

test('FR-006: la programadora no puede cambiar la dirección ni otro dato de la sede', function () {
    $this->actingAs($this->s->gestorUser)->putJson("/api/admin/branches/{$this->s->branchA->id}", ['address' => 'Otra dirección', 'name' => 'Otro'])
        ->assertForbidden();
});
