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
 * Spec 025 (data-model §1, research R3, Clarifications 4 y 5; FR-008):
 * workflow de sistema `TREATMENT_EXECUTION` (`entity_type` nuevo:
 * `TREATMENT` ya es la aprobación RESPEL) sobre
 * `treatment_execution_statuses`. Copia de `WeightDistributionWorkflowSeeder`.
 *
 * Transiciones humanas con ADMINISTRADOR, OPERACIONES y TECNICO_AMBIENTAL:
 * PENDING -> IN_PROGRESS (fijar la fecha de inicio), IN_PROGRESS ->
 * FINALIZED y PENDING|IN_PROGRESS -> CANCELLED (con motivo, RN-199). Sin
 * filas de rol de negocio: el motor las sumaría como alternativa (cualquier
 * usuario de un gestor pasaría); que sea el gestor dueño lo exige
 * `WasteTreatmentExecutionPolicy`.
 *
 * Flujo único (como las specs 019–021): `WorkflowController::clone()` lo
 * rechaza y el servicio resuelve siempre este workflow. Se corre al
 * desplegar.
 */
class TreatmentExecutionWorkflowSeeder extends Seeder
{
    private const TRANSITION_ROLE_CODES = ['ADMINISTRADOR', 'OPERACIONES', 'TECNICO_AMBIENTAL'];

    /** @var list<array{0: string, 1: string}> from => to */
    private const TRANSITIONS = [
        ['PENDING', 'IN_PROGRESS'],
        ['IN_PROGRESS', 'FINALIZED'],
        ['PENDING', 'CANCELLED'],
        ['IN_PROGRESS', 'CANCELLED'],
    ];

    public function run(): void
    {
        $workflow = Workflow::query()->updateOrCreate(
            ['tenant_organization_id' => null, 'code' => 'TREATMENT_EXECUTION'],
            [
                'name' => 'Registro de tratamientos',
                'description' => 'Workflow base del ciclo de vida de waste_treatment_executions (spec 025): Pendiente -> En proceso -> Finalizado, o Anulado.',
                'entity_type' => 'TREATMENT_EXECUTION',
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

        $roleIds = Role::query()->whereIn('code', self::TRANSITION_ROLE_CODES)->pluck('id');

        foreach (self::TRANSITIONS as [$from, $to]) {
            $transition = WorkflowTransition::query()->updateOrCreate(
                ['workflow_version_id' => $version->id, 'from_status_code' => $from, 'to_status_code' => $to],
                ['is_automatic' => false, 'requires_approval' => false],
            );

            foreach ($roleIds as $roleId) {
                WorkflowTransitionRole::query()->firstOrCreate([
                    'workflow_transition_id' => $transition->id,
                    'role_id' => $roleId,
                    'business_role_id' => null,
                ]);
            }
        }

        WorkflowEntityBinding::query()->updateOrCreate(
            ['entity_table' => 'waste_treatment_executions', 'status_column' => 'treatment_execution_status_id'],
            ['workflow_id' => $workflow->id, 'status_catalog_table' => 'treatment_execution_statuses'],
        );
    }
}
