<?php

use App\Models\Branch;
use App\Models\ServiceStatus;
use App\Policies\BranchGeolocationPolicy;
use Tests\Support\CollectionRouteScenario;

// Spec 012b (FR-006 opción B, research R6.2, T044): quién ve y quién confirma
// la ubicación de una sede.

beforeEach(function () {
    $this->s = CollectionRouteScenario::make($this);
    $this->policy = app(BranchGeolocationPolicy::class);
});

test('FR-006: manageAsOwner = branches.update de la misma organización, o staff', function () {
    $s = $this->s;

    expect($this->policy->manageAsOwner($s->generatorAUser, $s->branchA))->toBeTrue()
        ->and($this->policy->manageAsOwner($s->generatorAUser, $s->branchB))->toBeFalse()
        ->and($this->policy->manageAsOwner($s->gestorUser, $s->base))->toBeFalse()
        ->and($this->policy->manageAsOwner($s->staffUser(), $s->branchA))->toBeTrue();
});

test('FR-006 B: el Gestor del flujo directo programa y puede confirmar; LOGÍSTICA sin branches.update', function () {
    expect($this->s->gestorUser->hasPermission('branches.update'))->toBeFalse()
        ->and($this->policy->manageAsScheduler($this->s->gestorUser, $this->s->branchA))->toBeTrue()
        ->and($this->policy->manageAsScheduler($this->s->gestorUser, $this->s->branchB))->toBeTrue();
});

test('FR-006 B: el Subgestor en la cadena y en la delegada sí; el Gestor de la cadena y el de referencia de la delegada no', function () {
    expect($this->policy->manageAsScheduler($this->s->subgestorUser, $this->s->branchC))->toBeTrue()
        ->and($this->policy->manageAsScheduler($this->s->gestorUser, $this->s->branchC))->toBeFalse();

    // Solo la delegada en la sede: sigue siendo el Subgestor quien programa.
    $this->s->requestC->forceFill(['service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'CANCELLED')->value('id') ?? $this->s->requestC->service_status_id])->save();
    expect($this->policy->manageAsScheduler($this->s->subgestorUser, $this->s->branchC))->toBeTrue()
        ->and($this->policy->manageAsScheduler($this->s->gestorUser, $this->s->branchC))->toBeFalse();
});

test('FR-006 B: sin transport_schedules.update, sin solicitud programable o con la sede de un no Generador, no', function () {
    $s = $this->s;
    $outsider = actorWithSeededRoles(['LOGÍSTICA'], $s->subgestor->id);
    $readOnly = actorWithSeededRoles([], $s->gestor->id);
    $foreignBranch = Branch::factory()->create(['organization_id' => $s->generatorA->id]);

    $nonGeneratorBranch = $s->subgestorBase;
    $s->approvedRequest($s->subgestor, $nonGeneratorBranch, 'DIRECT', [['KG', 10]]);

    expect($this->policy->manageAsScheduler($outsider, $s->branchA))->toBeFalse()
        ->and($this->policy->manageAsScheduler($s->gestorUser, $foreignBranch))->toBeFalse()
        ->and($this->policy->manageAsScheduler($s->gestorUser, $nonGeneratorBranch))->toBeFalse()
        ->and($this->policy->manageAsScheduler($readOnly, $s->branchA))->toBeFalse();
});

test('FR-006 B: una recolección activa en un recorrido no finalizado también habilita', function () {
    $s = $this->s;
    $s->createRoute($this, $s->gestorUser, $s->routePayload([$s->pickupPayload($s->requestA), $s->unloadPayload($s->plant1)]));

    // La solicitud ya no tiene residuos por programar, pero sigue APROBADA y
    // su recolección está en un recorrido Borrador de G.
    $s->requestA->forceFill(['service_status_id' => ServiceStatus::query()->whereNull('organization_id')->where('code', 'SCHEDULED')->value('id') ?? $s->requestA->service_status_id])->save();

    expect($this->policy->manageAsScheduler($s->gestorUser, $s->branchA))->toBeTrue();
});

test('FR-006: view = dueña con branches.read o programadora autorizada; el resto no', function () {
    $s = $this->s;

    expect($this->policy->view($s->generatorAUser, $s->branchA))->toBeTrue()
        ->and($this->policy->view($s->gestorUser, $s->branchA))->toBeTrue()
        ->and($this->policy->view($s->gestorUser, $s->branchC))->toBeFalse()
        ->and($this->policy->view($s->generatorBUser, $s->branchA))->toBeFalse()
        ->and($this->policy->view($s->subgestorUser, $s->branchA))->toBeFalse();
});
