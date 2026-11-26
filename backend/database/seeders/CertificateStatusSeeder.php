<?php

namespace Database\Seeders;

use App\Models\CertificateStatus;
use App\Models\Organization;
use Illuminate\Database\Seeder;

/**
 * Spec 021 (data-model §0, research R6, D-WF-06, Clarification 7): catálogo
 * BASE `certificate_statuses` con tres estados: DRAFT "Borrador" (inicial),
 * ISSUED "Emitido" y REVOKED "Revocado" (final). "Vencido" no es estado (se
 * calcula con `expires_at`) ni lo es la entrega por el Subgestor
 * (`certificates.delivery_status`).
 *
 * `tenant_organization_id` = organización PLATAFORMA, igual que
 * `WeightDistributionStatusSeeder`. Se corre al desplegar.
 */
class CertificateStatusSeeder extends Seeder
{
    /**
     * code => [name, sort_order, is_initial, is_final]
     */
    private const STATUSES = [
        CertificateStatus::DRAFT => ['Borrador', 1, true, false],
        CertificateStatus::ISSUED => ['Emitido', 2, false, false],
        CertificateStatus::REVOKED => ['Revocado', 3, false, true],
    ];

    public function run(): void
    {
        $platformOrganization = Organization::query()
            ->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)
            ->firstOrFail();

        foreach (self::STATUSES as $code => [$name, $sortOrder, $isInitial, $isFinal]) {
            CertificateStatus::query()->updateOrCreate(
                ['tenant_organization_id' => $platformOrganization->id, 'code' => $code],
                [
                    'name' => $name,
                    'sort_order' => $sortOrder,
                    'is_initial' => $isInitial,
                    'is_final' => $isFinal,
                    'is_active' => true,
                ],
            );
        }
    }
}
