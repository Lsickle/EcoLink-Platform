<?php

use App\Models\PlantReceptionSchedule;
use App\Models\UnloadRequest;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Panel de la cita de recepción (2026-11-07, Tier 1): el panel necesita saber
// de qué LADO viene la contrapropuesta sin exponer al usuario de la otra
// organización. Se guarda el rol de quien contrapropuso, con los mismos
// valores que `proposed_by_role` (`PlantReceptionSchedule::ROLE_*`).
// Aditiva; las filas con contrapropuesta se completan desde el usuario.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plant_reception_schedules', function (Blueprint $table) {
            $table->string('counter_proposed_by_role', 30)->nullable()->after('counter_proposed_by');
        });

        $this->backfill();
    }

    public function down(): void
    {
        Schema::table('plant_reception_schedules', function (Blueprint $table) {
            $table->dropColumn('counter_proposed_by_role');
        });
    }

    /**
     * Mismo criterio que `PlantReceptionScheduleService::resolveActorRole()`:
     * la receptora es RECEPTION_COORDINATOR; el Subgestor destinatario de una
     * solicitud de dos pasos, INTERMEDIARY; el resto, según la modalidad.
     */
    public function backfill(): void
    {
        DB::table('plant_reception_schedules as s')
            ->join('unload_requests as u', 'u.id', '=', 's.unload_request_id')
            ->join('branches as b', 'b.id', '=', 'u.receiving_branch_id')
            ->join('users as usr', 'usr.id', '=', 's.counter_proposed_by')
            ->whereNotNull('s.counter_proposed_by')
            ->whereNull('s.counter_proposed_by_role')
            ->select([
                's.id', 'usr.tenant_organization_id as actor_tenant', 'b.organization_id as receiving_organization_id',
                'u.target_organization_id', 'u.carrier_organization_id', 'u.service_modality',
            ])
            ->orderBy('s.id')
            ->each(function (object $row) {
                $role = match (true) {
                    $row->actor_tenant !== null && (int) $row->actor_tenant === (int) $row->receiving_organization_id => PlantReceptionSchedule::ROLE_RECEPTION_COORDINATOR,
                    $row->target_organization_id !== null
                        && (int) $row->target_organization_id !== (int) $row->receiving_organization_id
                        && (int) $row->target_organization_id === (int) $row->actor_tenant
                        && (int) $row->carrier_organization_id !== (int) $row->actor_tenant => PlantReceptionSchedule::ROLE_INTERMEDIARY,
                    $row->service_modality === UnloadRequest::MODALITY_SELF_TRANSPORT => PlantReceptionSchedule::ROLE_GENERATOR,
                    default => PlantReceptionSchedule::ROLE_LOGISTICS_COORDINATOR,
                };

                DB::table('plant_reception_schedules')->where('id', $row->id)->update(['counter_proposed_by_role' => $role]);
            });
    }
};
