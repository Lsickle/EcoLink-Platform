<?php

namespace Database\Seeders;

use App\Models\ConciliationStatus;
use App\Models\Organization;
use Illuminate\Database\Seeder;

/**
 * Spec 019 (data-model §0, research R2, D-WF-06; decisión del usuario del
 * 2026-11-22): catálogo BASE `conciliation_statuses` con solo dos estados.
 * Las contrapropuestas no cambian el estado, cambian el turno
 * (`conciliations.awaiting_organization_id`). Los demás estados que lista
 * Notion (En revisión, Contrapropuesta, En negociación, Rechazada, Cerrada)
 * no se cargan.
 *
 * `tenant_organization_id` = organización PLATAFORMA, igual que
 * `UnloadRequestStatusSeeder`/`ManifestStatusSeeder`. Se corre al desplegar.
 */
class ConciliationStatusSeeder extends Seeder
{
    /**
     * code => [name, sort_order, is_initial, is_final]
     */
    private const STATUSES = [
        ConciliationStatus::OPEN => ['Abierta', 1, true, false],
        ConciliationStatus::AGREED => ['Acordada', 2, false, true],
    ];

    public function run(): void
    {
        $platformOrganization = Organization::query()
            ->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)
            ->firstOrFail();

        foreach (self::STATUSES as $code => [$name, $sortOrder, $isInitial, $isFinal]) {
            ConciliationStatus::query()->updateOrCreate(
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
