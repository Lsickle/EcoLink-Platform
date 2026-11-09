<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\UnloadRequestStatus;
use Illuminate\Database\Seeder;

/**
 * Catálogo BASE "unload_request_statuses" (Fase 4 "Cita de Recepción en
 * Planta", D-PRG-02) -- grafo grueso confirmado por esta tarea: Draft ->
 * Submitted -> Approved/Rejected, más `INTERMEDIARY_APPROVED` de la spec 009
 * (aprobación en dos pasos, R3) (5 filas, sin agregado por ítems, mismo
 * espíritu que `ServiceRequestWorkflowSeeder` pero mucho más simple -- ver
 * `UnloadRequestWorkflowSeeder`).
 *
 * `tenant_organization_id` = organización PLATAFORMA -- mismo patrón EXACTO
 * que `ManifestStatusSeeder`/`TransportStatusSeeder`: catálogo BASE de
 * vocabulario compartido.
 */
class UnloadRequestStatusSeeder extends Seeder
{
    /**
     * code => [name, sort_order, is_initial, is_final]
     */
    private const STATUSES = [
        'DRAFT' => ['Borrador', 1, true, false],
        'SUBMITTED' => ['Enviada', 2, false, false],
        // Spec 009 (R3, FR-021): primer paso aprobado por el Subgestor,
        // pendiente de que el Gestor dueño de la sede receptora confirme.
        'INTERMEDIARY_APPROVED' => ['Pendiente del Gestor', 3, false, false],
        'APPROVED' => ['Aprobada', 4, false, true],
        'REJECTED' => ['Rechazada', 5, false, true],
        // Spec 012 (research R5, D5): planta que sale de un recorrido o
        // recorrido cancelado.
        'CANCELLED' => ['Cancelada', 6, false, true],
    ];

    public function run(): void
    {
        $platformOrganization = Organization::query()
            ->where('tax_id', PlatformOrganizationSeeder::PLATFORM_TAX_ID)
            ->firstOrFail();

        foreach (self::STATUSES as $code => $definition) {
            [$name, $sortOrder, $isInitial, $isFinal] = $definition;

            UnloadRequestStatus::query()->updateOrCreate(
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
