<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\TreatmentExecutionStatus;
use Illuminate\Database\Seeder;

/**
 * Spec 025 (data-model §1, research R3, Clarification 4): catálogo BASE
 * `treatment_execution_statuses` con cuatro estados: PENDING "Pendiente"
 * (inicial), IN_PROGRESS "En proceso", FINALIZED "Finalizado" (final,
 * inmutable) y CANCELLED "Anulado" (final, con motivo). Reemplaza los siete
 * estados de D-TRT-04 (validación y certificación las cubre el certificado).
 *
 * `tenant_organization_id` = organización PLATAFORMA, igual que
 * `WeightDistributionStatusSeeder`. Se corre al desplegar.
 */
class TreatmentExecutionStatusSeeder extends Seeder
{
    /**
     * code => [name, sort_order, is_initial, is_final]
     */
    private const STATUSES = [
        TreatmentExecutionStatus::PENDING => ['Pendiente', 1, true, false],
        TreatmentExecutionStatus::IN_PROGRESS => ['En proceso', 2, false, false],
        TreatmentExecutionStatus::FINALIZED => ['Finalizado', 3, false, true],
        TreatmentExecutionStatus::CANCELLED => ['Anulado', 4, false, true],
    ];

    public function run(): void
    {
        $platformOrganization = Organization::query()
            ->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)
            ->firstOrFail();

        foreach (self::STATUSES as $code => [$name, $sortOrder, $isInitial, $isFinal]) {
            TreatmentExecutionStatus::query()->updateOrCreate(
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
