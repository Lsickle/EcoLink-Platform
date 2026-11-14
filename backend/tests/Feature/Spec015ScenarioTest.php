<?php

use App\Models\Organization;
use App\Models\OrganizationBusinessRole;
use App\Models\UnloadReception;
use Tests\Support\UnloadReceptionScenario;

// Spec 015 (T007): la preparación del escenario de recepción. Los ayudantes
// que llaman a los endpoints (contracts/api.md) se ejercitan en T009 en
// adelante, cuando existan.

function s15Tolerance(Organization $organization): ?string
{
    return OrganizationBusinessRole::query()->where('organization_id', $organization->id)->sole()->unload_tolerance_percent;
}

beforeEach(function () {
    $this->r = UnloadReceptionScenario::make($this);
});

test('T007: la planta P1 es de un Gestor que opera en EcoLink, con usuario OPERACIONES que pesa (FR-005)', function () {
    $gestor = $this->r->m->s->gestor;
    $plantUser = $this->r->plantUser();

    expect($gestor->isOperationalGestor())->toBeTrue()
        ->and($this->r->m->unload->unload_branch_id)->toBe($this->r->m->s->plant1->id)
        ->and($plantUser->tenant_organization_id)->toBe($gestor->id)
        ->and($plantUser->hasPermission('unload_receptions.weigh'))->toBeTrue()
        ->and($plantUser->person_id)->not->toBeNull()
        ->and($this->r->plantUser($gestor)->is($plantUser))->toBeTrue();
});

test('T007: gestor de referencia con planta, tratamiento y tolerancia (R4, R5)', function () {
    ['organization' => $reference, 'plant' => $plant, 'treatment' => $treatment] = $this->r->referenceGestor('3.00');

    expect($reference->isReferenceGestor())->toBeTrue()
        ->and($reference->isOperationalGestor())->toBeFalse()
        ->and($plant->organization_id)->toBe($reference->id)
        ->and($treatment->branch_id)->toBe($plant->id)
        ->and(s15Tolerance($reference))->toBe('3.00');

    $this->r->markAsReference($this->r->m->s->gestor);
    expect($this->r->m->s->gestor->fresh()->isReferenceGestor())->toBeTrue();

    $this->r->setTolerance($this->r->m->s->gestor, '2.00');
    expect(s15Tolerance($this->r->m->s->gestor))->toBe('2.00');
});

test('T007: la tripulación por defecto es la cuenta del conductor del recorrido', function () {
    expect($this->r->crewUser($this->r->m->route)->is($this->r->m->s->driverUser))->toBeTrue();
});

test('T007: receptionFor() encuentra la recepción de la parada', function () {
    $reception = UnloadReception::factory()->create();

    expect($this->r->receptionFor($reception->stop)->is($reception))->toBeTrue();
});
