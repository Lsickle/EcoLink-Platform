<?php

use App\Models\Organization;
use App\Models\WeightDistributionStatus;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;
use Database\Seeders\WeightDistributionStatusSeeder;

// Spec 020 (data-model §0 y §6, research R2 y R13, D-WF-06, T003, T055): tres
// estados bajo la organización plataforma: DRAFT "Borrador" (inicial),
// CONFIRMED "Confirmada" (deja de ser final, Clarification 21) y ANNULLED
// "Anulada" (final).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(WeightDistributionStatusSeeder::class);
});

test('spec 020 R2 FR-025: siembra DRAFT (inicial), CONFIRMED y ANNULLED (final) bajo la organización plataforma', function () {
    $platformId = Organization::query()->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)->value('id');

    $statuses = WeightDistributionStatus::query()->orderBy('sort_order')->get();

    expect($statuses->pluck('code')->all())->toBe(['DRAFT', 'CONFIRMED', 'ANNULLED'])
        ->and($statuses->pluck('name')->all())->toBe(['Borrador', 'Confirmada', 'Anulada'])
        ->and($statuses->pluck('tenant_organization_id')->unique()->all())->toBe([$platformId])
        ->and($statuses[0]->is_initial)->toBeTrue()
        ->and($statuses[0]->is_final)->toBeFalse()
        ->and($statuses[1]->is_initial)->toBeFalse()
        ->and($statuses[1]->is_final)->toBeFalse()
        ->and($statuses[2]->is_initial)->toBeFalse()
        ->and($statuses[2]->is_final)->toBeTrue()
        ->and($statuses->every(fn (WeightDistributionStatus $status) => $status->is_active))->toBeTrue()
        ->and(WeightDistributionStatus::idFor('CONFIRMED'))->toBe($statuses[1]->id);
});

test('spec 020 R2: el seeder es idempotente', function () {
    $this->seed(WeightDistributionStatusSeeder::class);

    expect(WeightDistributionStatus::query()->count())->toBe(3);
});
