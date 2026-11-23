<?php

use App\Models\ConciliationStatus;
use App\Models\Organization;
use Database\Seeders\ConciliationStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;

// Spec 019 (data-model §0, research R2, D-WF-06, T003): solo dos estados,
// OPEN "Abierta" (inicial) y AGREED "Acordada" (final), bajo la organización
// plataforma.

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(ConciliationStatusSeeder::class);
});

test('spec 019 R2: siembra OPEN (inicial) y AGREED (final) bajo la organización plataforma', function () {
    $platformId = Organization::query()->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)->value('id');

    $statuses = ConciliationStatus::query()->orderBy('sort_order')->get();

    expect($statuses->pluck('code')->all())->toBe(['OPEN', 'AGREED'])
        ->and($statuses->pluck('name')->all())->toBe(['Abierta', 'Acordada'])
        ->and($statuses->pluck('tenant_organization_id')->unique()->all())->toBe([$platformId])
        ->and($statuses[0]->is_initial)->toBeTrue()
        ->and($statuses[0]->is_final)->toBeFalse()
        ->and($statuses[1]->is_initial)->toBeFalse()
        ->and($statuses[1]->is_final)->toBeTrue()
        ->and($statuses->every(fn (ConciliationStatus $status) => $status->is_active))->toBeTrue();
});

test('spec 019 R2: el seeder es idempotente', function () {
    $this->seed(ConciliationStatusSeeder::class);

    expect(ConciliationStatus::query()->count())->toBe(2);
});
