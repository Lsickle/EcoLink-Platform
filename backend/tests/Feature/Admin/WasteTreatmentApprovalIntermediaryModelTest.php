<?php

use App\Models\Organization;
use App\Models\Waste;
use App\Models\WasteTreatmentApproval;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\RespelStatusSeeder;

// Spec 008 (T004, research R1/R3): atributos virtuales y helpers del modelo
// para la aprobación técnica y el registro comercial del Subgestor.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(RespelStatusSeeder::class);
});

test('spec 008 FR-008: una evaluación reenviada nace con técnica intermediaria PENDING y comercial intermediaria DRAFT', function () {
    $subgestor = Organization::factory()->create();
    $approval = WasteTreatmentApproval::factory()->create(['forwarded_by_organization_id' => $subgestor->id]);

    expect($approval->fresh()->intermediary_technical_status)->toBe('PENDING')
        ->and($approval->fresh()->intermediary_commercial_status)->toBe('DRAFT')
        ->and($approval->hasIntermediary())->toBeTrue()
        ->and($approval->intermediaryOrganizationId())->toBe($subgestor->id);
});

test('spec 008 FR-008: una evaluación directa no tiene estados intermediarios', function () {
    $approval = WasteTreatmentApproval::factory()->create()->fresh();

    expect($approval->intermediary_technical_status)->toBeNull()
        ->and($approval->intermediary_commercial_status)->toBeNull()
        ->and($approval->hasIntermediary())->toBeFalse()
        ->and($approval->intermediaryOrganizationId())->toBeNull();
});

test('spec 008: intermediaryOrganizationId prefiere delegated_by sobre forwarded_by', function () {
    $delegator = Organization::factory()->create();
    $forwarder = Organization::factory()->create();
    $approval = WasteTreatmentApproval::factory()->create([
        'delegated_by_organization_id' => $delegator->id,
        'forwarded_by_organization_id' => $forwarder->id,
    ]);

    expect($approval->intermediaryOrganizationId())->toBe($delegator->id);
});

test('spec 008 R3: isTechnicallyComplete exige la técnica del Gestor y, si hay intermediario, la suya', function () {
    $direct = WasteTreatmentApproval::factory()->create(['technical_status' => 'APPROVED']);
    expect($direct->isTechnicallyComplete())->toBeTrue();

    $direct->forceFill(['is_active' => false])->save();
    expect($direct->isTechnicallyComplete())->toBeFalse();

    $chain = WasteTreatmentApproval::factory()->create([
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);
    expect($chain->fresh()->isTechnicallyComplete())->toBeFalse();

    $chain->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();
    expect($chain->fresh()->isTechnicallyComplete())->toBeTrue();
});

test('spec 008 FR-004: isTechnicallyRejected es cierto si cualquiera de las dos técnicas se rechazó', function () {
    $chain = WasteTreatmentApproval::factory()->create([
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);
    expect($chain->fresh()->isTechnicallyRejected())->toBeFalse();

    $chain->forceFill(['intermediary_technical_status' => 'REJECTED'])->save();
    expect($chain->fresh()->isTechnicallyRejected())->toBeTrue();

    $direct = WasteTreatmentApproval::factory()->create(['technical_status' => 'REJECTED']);
    expect($direct->isTechnicallyRejected())->toBeTrue();
});

test('spec 008 R3 (T007): hasViableTreatment y los dos scopes exigen la técnica del Subgestor en una cadena', function () {
    $waste = Waste::factory()->create();
    $chain = WasteTreatmentApproval::factory()->create([
        'waste_id' => $waste->id,
        'technical_status' => 'APPROVED',
        'forwarded_by_organization_id' => Organization::factory()->create()->id,
    ]);

    expect($waste->fresh()->hasViableTreatment())->toBeFalse()
        ->and(Waste::query()->withViableTreatment()->whereKey($waste->id)->exists())->toBeFalse()
        ->and(Waste::query()->withoutViableTreatment()->whereKey($waste->id)->exists())->toBeTrue();

    $chain->forceFill(['intermediary_technical_status' => 'APPROVED'])->save();

    expect($waste->fresh()->hasViableTreatment())->toBeTrue()
        ->and(Waste::query()->withViableTreatment()->whereKey($waste->id)->exists())->toBeTrue()
        ->and(Waste::query()->withoutViableTreatment()->whereKey($waste->id)->exists())->toBeFalse();
});
