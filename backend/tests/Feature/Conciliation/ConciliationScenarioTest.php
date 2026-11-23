<?php

use App\Models\UnloadReception;
use App\Policies\ConciliationPolicy;
use Tests\Support\ConciliationScenario;

// Spec 019 (T007): el escenario arma lo que prometen los tests de
// conciliación.

test('spec 019 T007: recepción CLOSED PLATFORM entre A y B con un grupo fuera y otro dentro de tolerancia', function () {
    $c = ConciliationScenario::make($this);

    expect($c->reception->status)->toBe(UnloadReception::STATUS_CLOSED)
        ->and($c->reception->mode)->toBe(UnloadReception::MODE_PLATFORM)
        ->and($c->reception->tenant_organization_id)->toBe($c->carrier->id)
        ->and($c->reception->receiving_organization_id)->toBe($c->receiver->id)
        ->and($c->outOfToleranceGroup->requires_conciliation)->toBeTrue()
        ->and($c->withinToleranceGroup->requires_conciliation)->toBeFalse()
        ->and(ConciliationPolicy::modeFor($c->reception))->toBe('BILATERAL')
        ->and(ConciliationPolicy::modeFor($c->externalGroup()->reception))->toBe('SINGLE_PARTY')
        ->and(ConciliationPolicy::modeFor($c->sameOrganizationGroup()->reception))->toBe('SINGLE_PARTY')
        ->and($c->openReceptionGroup()->reception->status)->toBe(UnloadReception::STATUS_DECLARED)
        ->and($c->staff->isPlatformStaff())->toBeTrue()
        ->and($c->carrierDriver->hasPermission('conciliations.read'))->toBeFalse()
        ->and($c->receiverOperations->hasPermission('conciliations.manage'))->toBeTrue();
});

test('spec 019 T007: el flujo real de la spec 015 deja una recepción CLOSED con un grupo fuera de tolerancia', function () {
    ['reception' => $reception, 'group' => $group] = ConciliationScenario::fromUnloadFlow($this);

    expect($reception->status)->toBe(UnloadReception::STATUS_CLOSED)
        ->and($reception->mode)->toBe(UnloadReception::MODE_PLATFORM)
        ->and($reception->manifest_unload_id)->not->toBeNull()
        ->and($group->requires_conciliation)->toBeTrue()
        ->and((float) $group->received_weight_kg)->toBeGreaterThan((float) $group->declared_unload_kg)
        ->and($group->conciliatedWeightKg())->toBeNull();
});
