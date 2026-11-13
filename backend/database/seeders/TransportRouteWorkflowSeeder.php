<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\Workflow;
use App\Models\WorkflowEntityBinding;
use App\Models\WorkflowTransition;
use App\Models\WorkflowTransitionRole;
use App\Models\WorkflowVersion;
use Illuminate\Database\Seeder;

/**
 * Spec 012 (data-model.md "Estados y transiciones", FR-019): workflow BASE
 * del recorrido de recolección (`transport_routes.route_kind = 'TRIP'`),
 * sobre el catálogo compartido `transport_statuses`:
 *
 *   BOR --confirm--> CONF --start--> EJEC --finish--> FIN
 *   BOR --cancel--> CANC,  CONF --cancel--> CANC
 *
 * Roles ADMINISTRADOR y LOGÍSTICA en todas las aristas (FR-013). Spec 014
 * (research R7): CONDUCTOR_AUXILIAR además en CONF->EJEC y EJEC->FIN. Comparte
 * `entity_type = SCHEDULING` con `TRANSPORT_SCHEDULE` (no hay un tipo de
 * entidad propio en `Workflow::ENTITY_TYPES`, D-WF-08): los llamadores lo
 * desambiguan por `workflow_entity_bindings.entity_table`, igual que
 * `MANIFEST_LOAD`/`MANIFEST_UNLOAD` (ver `Workflow::resolveFor()`).
 */
class TransportRouteWorkflowSeeder extends Seeder
{
    private const TRANSITIONS = [
        ['BOR', 'CONF'],
        ['CONF', 'EJEC'],
        ['EJEC', 'FIN'],
        ['BOR', 'CANC'],
        ['CONF', 'CANC'],
    ];

    /**
     * Spec 014 (research R7): aristas de EJECUCIÓN, que también autorizan al
     * rol `CONDUCTOR_AUXILIAR` (salida del inicio -> En ruta; salida del
     * último punto -> Finalizado). Nunca las de planificación.
     */
    private const EXECUTION_TRANSITIONS = [
        ['CONF', 'EJEC'],
        ['EJEC', 'FIN'],
    ];

    public function run(): void
    {
        $roleIds = Role::query()->whereIn('code', ['ADMINISTRADOR', 'LOGÍSTICA'])->pluck('id');
        $conductorAuxiliarId = Role::query()->where('code', 'CONDUCTOR_AUXILIAR')->firstOrFail()->id;

        $workflow = Workflow::query()->updateOrCreate(
            ['tenant_organization_id' => null, 'code' => 'TRANSPORT_ROUTE'],
            [
                'name' => 'Recorrido de recolección',
                'description' => 'Workflow base del recorrido de recolección del planificador (spec 012).',
                'entity_type' => Workflow::ENTITY_TYPES[10], // SCHEDULING
                'is_system' => true,
                'is_active' => true,
            ],
        );

        $version = WorkflowVersion::query()->firstOrCreate(
            ['workflow_id' => $workflow->id, 'version_number' => 1],
            ['status' => 'PUBLISHED', 'published_at' => now()],
        );

        if ($version->status !== 'PUBLISHED') {
            $version->forceFill(['status' => 'PUBLISHED', 'published_at' => $version->published_at ?? now()])->save();
        }

        if ($workflow->current_version_id !== $version->id) {
            $workflow->forceFill(['current_version_id' => $version->id])->save();
        }

        foreach (self::TRANSITIONS as [$from, $to]) {
            $transition = WorkflowTransition::query()->updateOrCreate(
                ['workflow_version_id' => $version->id, 'from_status_code' => $from, 'to_status_code' => $to],
                ['is_automatic' => false, 'requires_approval' => false],
            );

            $transitionRoleIds = in_array([$from, $to], self::EXECUTION_TRANSITIONS, true)
                ? $roleIds->concat([$conductorAuxiliarId])
                : $roleIds;

            foreach ($transitionRoleIds as $roleId) {
                WorkflowTransitionRole::query()->firstOrCreate([
                    'workflow_transition_id' => $transition->id,
                    'role_id' => $roleId,
                    'business_role_id' => null,
                ]);
            }
        }

        WorkflowEntityBinding::query()->updateOrCreate(
            ['entity_table' => 'transport_routes', 'status_column' => 'transport_status_id'],
            ['workflow_id' => $workflow->id, 'status_catalog_table' => 'transport_statuses'],
        );
    }
}
