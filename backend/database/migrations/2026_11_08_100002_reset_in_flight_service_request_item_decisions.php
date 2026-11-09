<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Spec 011 (FR-028, research R10): la decisión por residuo desaparece. Las
// solicitudes en curso (SUBMITTED o UNDER_REVIEW) quedan pendientes del paso
// que les corresponde según su destinatario: el estado pasa a UNDER_REVIEW
// (pendiente del primer paso; quién decide lo calcula el modelo) y sus ítems
// vuelven a PENDING. Sin esto quedarían ítems ACEPTADOS sueltos en solicitudes
// pendientes, que Programación de Recolección podría agendar (FR-027).
//
// Las Aprobadas, Rechazadas, Canceladas y en Borrador no cambian. Los códigos
// se escriben como literales: la migración debe hacer lo mismo aunque el
// código cambie después.
return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            $statusIds = fn (array $codes) => DB::table('service_statuses')->whereIn('code', $codes)->pluck('id')->all();

            $inFlightStatusIds = $statusIds(['SUBMITTED', 'UNDER_REVIEW']);
            $underReviewId = DB::table('service_statuses')->whereNull('organization_id')->where('code', 'UNDER_REVIEW')->value('id');
            $pendingItemStatusId = DB::table('service_item_statuses')->where('code', 'PENDING')->value('id');

            if ($inFlightStatusIds === [] || $underReviewId === null || $pendingItemStatusId === null) {
                return;
            }

            $requestIds = DB::table('waste_service_requests')
                ->whereIn('service_status_id', $inFlightStatusIds)
                ->pluck('id')
                ->all();

            if ($requestIds === []) {
                return;
            }

            DB::table('waste_service_request_items')
                ->whereIn('service_request_id', $requestIds)
                ->update(['item_status_id' => $pendingItemStatusId]);

            // SUBMITTED -> UNDER_REVIEW del MISMO catálogo (T035, hallazgo 3):
            // el global va al global; uno propio de una organización, al
            // UNDER_REVIEW de esa organización si lo tiene y, si no, al global
            // (mismo criterio D-S02/D-R05 que
            // `ServiceRequestApprovalService::resolveServiceStatusId()`). Las
            // que ya están en UNDER_REVIEW (de cualquier catálogo) no cambian.
            $submittedStatuses = DB::table('service_statuses')->where('code', 'SUBMITTED')->get(['id', 'organization_id']);

            foreach ($submittedStatuses as $submitted) {
                $targetId = $submitted->organization_id === null
                    ? $underReviewId
                    : (DB::table('service_statuses')->where('organization_id', $submitted->organization_id)->where('code', 'UNDER_REVIEW')->value('id') ?? $underReviewId);

                DB::table('waste_service_requests')
                    ->whereIn('id', $requestIds)
                    ->where('service_status_id', $submitted->id)
                    ->update(['service_status_id' => $targetId]);
            }
        });
    }

    /**
     * Sin vuelta atrás: las decisiones por ítem que se restablecieron no se
     * pueden recuperar (data-model.md).
     */
    public function down(): void {}
};
