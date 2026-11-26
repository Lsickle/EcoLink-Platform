<?php

use App\Models\CertificateStatus;
use App\Models\Organization;
use Database\Seeders\CertificateStatusSeeder;
use Database\Seeders\OrganizationStatusSeeder;
use Database\Seeders\PlatformOrganizationSeeder;

// Spec 021 (T004; data-model §0, research R6, D-WF-06, Clarification 7):
// tres estados bajo la organización plataforma: DRAFT "Borrador" (inicial),
// ISSUED "Emitido" y REVOKED "Revocado" (final).

beforeEach(function () {
    $this->seed(OrganizationStatusSeeder::class);
    $this->seed(PlatformOrganizationSeeder::class);
    $this->seed(CertificateStatusSeeder::class);
});

test('spec 021 R6 Clarification 7: siembra DRAFT (inicial), ISSUED y REVOKED (final) bajo la organización plataforma', function () {
    $platformId = Organization::query()->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)->value('id');

    $statuses = CertificateStatus::query()->orderBy('sort_order')->get();

    expect($statuses->pluck('code')->all())->toBe(['DRAFT', 'ISSUED', 'REVOKED'])
        ->and($statuses->pluck('name')->all())->toBe(['Borrador', 'Emitido', 'Revocado'])
        ->and($statuses->pluck('tenant_organization_id')->unique()->all())->toBe([$platformId])
        ->and($statuses->pluck('is_initial')->all())->toBe([true, false, false])
        ->and($statuses->pluck('is_final')->all())->toBe([false, false, true])
        ->and($statuses->every(fn (CertificateStatus $status) => $status->is_active))->toBeTrue()
        ->and(CertificateStatus::idFor(CertificateStatus::ISSUED))->toBe($statuses[1]->id);
});

test('spec 021 R6: el seeder es idempotente', function () {
    $this->seed(CertificateStatusSeeder::class);

    expect(CertificateStatus::query()->count())->toBe(3);
});

test('spec 021 R6: idFor falla con un código no sembrado', function () {
    expect(fn () => CertificateStatus::idFor('PUBLISHED'))->toThrow(LogicException::class);
});
