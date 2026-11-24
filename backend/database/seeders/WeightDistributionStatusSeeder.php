<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\WeightDistributionStatus;
use Illuminate\Database\Seeder;

/**
 * Spec 020 (data-model §0 y §6, research R2 y R13, D-WF-06; decisiones del
 * usuario del 2026-11-23 y 2026-11-24): catálogo BASE
 * `weight_distribution_statuses` con tres estados. Desde la anulación
 * (Clarification 21, FR-025) CONFIRMED deja de ser final: el final es
 * ANNULLED "Anulada". `updateOrCreate` corrige `is_final` de CONFIRMED en
 * bases ya sembradas.
 * "Por distribuir" y "En borrador" no son estados: son DRAFT con
 * `draft_saved_at` NULL o fijado (`WeightDistribution::inboxTab()`).
 *
 * `tenant_organization_id` = organización PLATAFORMA, igual que
 * `ConciliationStatusSeeder`. Se corre al desplegar.
 */
class WeightDistributionStatusSeeder extends Seeder
{
    /**
     * code => [name, sort_order, is_initial, is_final]
     */
    private const STATUSES = [
        WeightDistributionStatus::DRAFT => ['Borrador', 1, true, false],
        WeightDistributionStatus::CONFIRMED => ['Confirmada', 2, false, false],
        WeightDistributionStatus::ANNULLED => ['Anulada', 3, false, true],
    ];

    public function run(): void
    {
        $platformOrganization = Organization::query()
            ->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)
            ->firstOrFail();

        foreach (self::STATUSES as $code => [$name, $sortOrder, $isInitial, $isFinal]) {
            WeightDistributionStatus::query()->updateOrCreate(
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
