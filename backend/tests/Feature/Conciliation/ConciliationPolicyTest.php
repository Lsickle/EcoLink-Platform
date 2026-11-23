<?php

use App\Models\Conciliation;
use App\Models\ConciliationProposal;
use App\Models\User;
use App\Policies\ConciliationPolicy;
use App\Policies\ConciliationProposalPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\Support\ConciliationScenario;

// Spec 019 (research R3 y R4, T009): quién ve y quién actúa en una
// conciliación. La policy valida la parte, el turno, la organización activa y
// que no sea staff; el motor valida el rol (ConciliationWorkflowService).

beforeEach(function () {
    $this->c = ConciliationScenario::make($this);
    $this->bilateral = $this->c->conciliation($this->c->outOfToleranceGroup);
});

/** @return array<string, User> */
function c19Actors(ConciliationScenario $c): array
{
    return [
        'carrierAdmin' => $c->carrierAdmin, 'carrierLogistics' => $c->carrierLogistics,
        'carrierOperations' => $c->carrierOperations, 'carrierDriver' => $c->carrierDriver,
        'receiverAdmin' => $c->receiverAdmin, 'receiverLogistics' => $c->receiverLogistics,
        'receiverOperations' => $c->receiverOperations, 'receiverDriver' => $c->receiverDriver,
        'strangerLogistics' => $c->strangerLogistics, 'staff' => $c->staff,
    ];
}

test('spec 019 R4: la policy y la de propuestas están registradas', function () {
    expect(Gate::getPolicyFor(Conciliation::class))->toBeInstanceOf(ConciliationPolicy::class)
        ->and(Gate::getPolicyFor(ConciliationProposal::class))->toBeInstanceOf(ConciliationProposalPolicy::class);
});

test('spec 019 R4: view — las dos partes con conciliations.read y el staff; la tercera organización y los roles sin permiso no', function () {
    $expected = [
        'carrierAdmin' => true, 'carrierLogistics' => true, 'carrierOperations' => true, 'carrierDriver' => false,
        'receiverAdmin' => true, 'receiverLogistics' => true, 'receiverOperations' => true, 'receiverDriver' => false,
        'strangerLogistics' => false, 'staff' => true,
    ];

    foreach (c19Actors($this->c) as $name => $actor) {
        expect(Gate::forUser($actor)->allows('view', $this->bilateral))->toBe($expected[$name], $name);
    }
});

test('spec 019 R4: act en bilateral — solo la organización a la que le toca, con conciliations.manage', function () {
    // Abierta por la transportadora: el turno es de la receptora.
    $expected = [
        'carrierAdmin' => false, 'carrierLogistics' => false, 'carrierOperations' => false, 'carrierDriver' => false,
        'receiverAdmin' => true, 'receiverLogistics' => true, 'receiverOperations' => true, 'receiverDriver' => false,
        'strangerLogistics' => false, 'staff' => false,
    ];

    foreach (c19Actors($this->c) as $name => $actor) {
        expect(Gate::forUser($actor)->allows('act', $this->bilateral))->toBe($expected[$name], $name);
    }

    // Contrapropuesta: el turno pasa a la transportadora.
    $this->bilateral->forceFill(['awaiting_organization_id' => $this->c->carrier->id])->save();

    expect(Gate::forUser($this->c->carrierLogistics)->allows('act', $this->bilateral))->toBeTrue()
        ->and(Gate::forUser($this->c->receiverLogistics)->allows('act', $this->bilateral))->toBeFalse();
});

test('spec 019 R4: una bilateral acordada ya no tiene a quién le toque actuar', function () {
    $agreed = $this->c->conciliation($this->c->withinToleranceGroup, agreed: '95.000');

    foreach (c19Actors($this->c) as $name => $actor) {
        expect(Gate::forUser($actor)->allows('act', $agreed))->toBeFalse($name);
    }
});

test('spec 019 R4: el staff ve pero no actúa, aunque tenga los permisos por su rol', function () {
    expect($this->c->staff->hasPermission('conciliations.manage'))->toBeTrue()
        ->and(Gate::forUser($this->c->staff)->allows('view', $this->bilateral))->toBeTrue()
        ->and(Gate::forUser($this->c->staff)->allows('act', $this->bilateral))->toBeFalse()
        ->and(Gate::forUser($this->c->staff)->allows('open', [Conciliation::class, $this->c->withinToleranceGroup]))->toBeFalse()
        ->and(Gate::forUser($this->c->staff)->allows('registerSingleParty', [Conciliation::class, $this->c->externalGroup()]))->toBeFalse();
});

test('spec 019 R4: una organización inactiva no actúa, no abre ni registra (pero sigue viendo)', function () {
    $this->c->receiver->forceFill(['is_active' => false])->save();
    $receiver = $this->c->receiverLogistics->fresh();

    expect(Gate::forUser($receiver)->allows('view', $this->bilateral))->toBeTrue()
        ->and(Gate::forUser($receiver)->allows('act', $this->bilateral))->toBeFalse()
        ->and(Gate::forUser($receiver)->allows('open', [Conciliation::class, $this->c->openReceptionGroup()]))->toBeFalse();

    $this->c->carrier->forceFill(['is_active' => false])->save();
    $carrier = $this->c->carrierLogistics->fresh();

    expect(Gate::forUser($carrier)->allows('registerSingleParty', [Conciliation::class, $this->c->sameOrganizationGroup()]))->toBeFalse();
});

test('spec 019 R3/R4: en una sola parte solo actúa la transportadora', function () {
    $single = Conciliation::factory()->create([
        'unload_reception_group_id' => $this->c->externalGroup()->id,
        'mode' => Conciliation::MODE_SINGLE_PARTY,
        'opened_by_user_id' => $this->c->carrierLogistics->id,
        'opened_by_organization_id' => $this->c->carrier->id,
    ]);
    $single->forceFill(['awaiting_organization_id' => $this->c->carrier->id])->save();

    expect(Gate::forUser($this->c->carrierLogistics)->allows('act', $single))->toBeTrue()
        ->and(Gate::forUser($this->c->carrierDriver)->allows('act', $single))->toBeFalse()
        ->and(Gate::forUser($this->c->strangerLogistics)->allows('act', $single))->toBeFalse()
        ->and(Gate::forUser($this->c->staff)->allows('act', $single))->toBeFalse();
});

test('spec 019 R3/R4: open — cualquiera de las dos partes con conciliations.manage, solo en un grupo bilateral', function () {
    $group = $this->c->openReceptionGroup();
    $expected = [
        'carrierAdmin' => true, 'carrierLogistics' => true, 'carrierOperations' => true, 'carrierDriver' => false,
        'receiverAdmin' => true, 'receiverLogistics' => true, 'receiverOperations' => true, 'receiverDriver' => false,
        'strangerLogistics' => false, 'staff' => false,
    ];

    foreach (c19Actors($this->c) as $name => $actor) {
        expect(Gate::forUser($actor)->allows('open', [Conciliation::class, $group]))->toBe($expected[$name], $name);
    }

    // Grupos de una sola parte: se registran, no se abren.
    expect(Gate::forUser($this->c->carrierLogistics)->allows('open', [Conciliation::class, $this->c->externalGroup()]))->toBeFalse()
        ->and(Gate::forUser($this->c->carrierLogistics)->allows('open', [Conciliation::class, $this->c->sameOrganizationGroup()]))->toBeFalse();
});

test('spec 019 R3/R4: registerSingleParty — solo la transportadora, en un grupo EXTERNAL o de la misma organización', function () {
    foreach ([$this->c->externalGroup(), $this->c->sameOrganizationGroup()] as $group) {
        expect(Gate::forUser($this->c->carrierLogistics)->allows('registerSingleParty', [Conciliation::class, $group]))->toBeTrue()
            ->and(Gate::forUser($this->c->carrierAdmin)->allows('registerSingleParty', [Conciliation::class, $group]))->toBeTrue()
            ->and(Gate::forUser($this->c->carrierDriver)->allows('registerSingleParty', [Conciliation::class, $group]))->toBeFalse()
            ->and(Gate::forUser($this->c->strangerLogistics)->allows('registerSingleParty', [Conciliation::class, $group]))->toBeFalse();
    }

    // La receptora de un grupo EXTERNAL (gestor de referencia) no registra; un grupo bilateral tampoco se registra.
    $external = $this->c->externalGroup();
    $referenceUser = actorWithSeededRoles(['LOGÍSTICA'], $external->reception->receiving_organization_id);

    expect(Gate::forUser($referenceUser)->allows('registerSingleParty', [Conciliation::class, $external]))->toBeFalse()
        ->and(Gate::forUser($this->c->carrierLogistics)->allows('registerSingleParty', [Conciliation::class, $this->c->outOfToleranceGroup]))->toBeFalse()
        ->and(Gate::forUser($this->c->receiverLogistics)->allows('registerSingleParty', [Conciliation::class, $this->c->outOfToleranceGroup]))->toBeFalse();
});

test('spec 019 R7: ConciliationProposalPolicy::view delega en la conciliación; las evidencias no se editan ni borran', function () {
    $proposal = ConciliationProposal::factory()->create(['conciliation_id' => $this->bilateral->id]);

    foreach (c19Actors($this->c) as $name => $actor) {
        expect(Gate::forUser($actor)->allows('view', $proposal))->toBe(Gate::forUser($actor)->allows('view', $this->bilateral), $name)
            ->and(Gate::forUser($actor)->allows('update', $proposal))->toBeFalse($name)
            ->and(Gate::forUser($actor)->allows('delete', $proposal))->toBeFalse($name);
    }
});

test('spec 019 R4 FR-019: respond — cualquiera de las dos partes con conciliations.manage, SIN mirar el turno (el turno lo revisa el servicio bajo bloqueo)', function () {
    $expected = [
        'carrierAdmin' => true, 'carrierLogistics' => true, 'carrierOperations' => true, 'carrierDriver' => false,
        'receiverAdmin' => true, 'receiverLogistics' => true, 'receiverOperations' => true, 'receiverDriver' => false,
        'strangerLogistics' => false, 'staff' => false,
    ];

    foreach (c19Actors($this->c) as $name => $actor) {
        expect(Gate::forUser($actor)->allows('respond', $this->bilateral))->toBe($expected[$name], $name);
    }

    // Una sola parte: no hay a quién responder.
    $single = $this->c->conciliation($this->c->externalGroup(), agreed: '90.000', singleParty: true);
    expect(Gate::forUser($this->c->carrierLogistics)->allows('respond', $single))->toBeFalse();

    // Organización inactiva.
    $this->c->receiver->forceFill(['is_active' => false])->save();
    expect(Gate::forUser($this->c->receiverLogistics->fresh())->allows('respond', $this->bilateral))->toBeFalse();
});

test('spec 019 R4 H6 (hallazgo 4): ConciliationProposalPolicy decide el 404 (no parte) y el 403 (parte sin permiso)', function () {
    $proposal = ConciliationProposal::factory()->create(['conciliation_id' => $this->bilateral->id]);
    $policy = new ConciliationProposalPolicy;

    foreach (['view', 'update', 'delete'] as $ability) {
        $stranger = $policy->{$ability}($this->c->strangerLogistics, $proposal);
        $partyWithoutRead = $policy->{$ability}($this->c->carrierDriver, $proposal);

        expect($stranger->denied())->toBeTrue($ability)
            ->and($stranger->status())->toBe(404, $ability)
            ->and($partyWithoutRead->denied())->toBeTrue($ability)
            ->and($partyWithoutRead->status())->toBeNull($ability);
    }

    expect($policy->view($this->c->carrierLogistics, $proposal)->allowed())->toBeTrue()
        ->and($policy->delete($this->c->carrierLogistics, $proposal)->status())->toBeNull();
});
