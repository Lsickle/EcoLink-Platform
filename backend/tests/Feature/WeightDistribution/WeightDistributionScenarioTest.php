<?php

use App\Models\UnloadReception;
use Tests\Support\WeightDistributionScenario;

// Spec 020 (T007): el escenario arma los casos que usa Readiness (R3, R4).

beforeEach(function () {
    $this->s = WeightDistributionScenario::make($this);
});

test('spec 020 R3: la transportadora S tiene el rol de negocio SUBGESTOR activo; el transportador T no', function () {
    $plain = $this->s->plainCarrierReception();

    expect($this->s->subgestor->activeBusinessRoleCodes())->toContain('SUBGESTOR')
        ->and($this->s->reception->tenant_organization_id)->toBe($this->s->subgestor->id)
        ->and($plain->tenantOrganization->activeBusinessRoleCodes())->not->toContain('SUBGESTOR');
});

test('spec 020 T007: la recepción principal está CLOSED en PLATFORM con dos grupos dentro de tolerancia y cinco líneas', function () {
    $reception = $this->s->reception->fresh();

    expect($reception->status)->toBe(UnloadReception::STATUS_CLOSED)
        ->and($reception->mode)->toBe(UnloadReception::MODE_PLATFORM)
        ->and($reception->groups()->where('requires_conciliation', false)->count())->toBe(2)
        ->and($this->s->groupA->fresh()->loaded_weight_kg)->toBe('100.000')
        ->and($this->s->groupB->fresh()->loaded_weight_kg)->toBe('30.000')
        ->and($this->s->groupB->fresh()->missing_weight_count)->toBe(1)
        ->and($this->s->items['B3']->loaded_weight_kg)->toBeNull()
        ->and($this->s->items)->toHaveCount(5);
});

test('spec 020 T007: variantes de modo y de estado', function () {
    $out = $this->s->outOfToleranceReception();
    $external = $this->s->externalReception();
    $self = $this->s->selfTransportReception();
    $pickup = $this->s->gestorPickupReception();
    $open = $this->s->openReception();

    expect($out['outOfTolerance']->requires_conciliation)->toBeTrue()
        ->and($out['within']->requires_conciliation)->toBeFalse()
        ->and($this->s->conciliation($out['outOfTolerance'], agreed: '95.000')->isAgreed())->toBeTrue()
        ->and($external->mode)->toBe(UnloadReception::MODE_EXTERNAL)
        ->and($self->groups()->first()->items()->count())->toBe(1)
        ->and($pickup->tenant_organization_id)->toBe($pickup->receiving_organization_id)
        ->and($open->status)->toBe(UnloadReception::STATUS_DECLARED);
});
