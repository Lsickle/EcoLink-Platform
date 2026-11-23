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
 * Spec 019 (data-model §0 y §4, research R2, D-WF-06): workflow de sistema
 * `CONCILIATION` (`entity_type = CONCILIATION`) sobre `conciliation_statuses`.
 *
 * Una sola transición, OPEN -> AGREED, humana, con ADMINISTRADOR, LOGÍSTICA y
 * OPERACIONES (Clarification 8). La usan los dos modos (R2): la bilateral al
 * aceptar la última propuesta, y la de una sola parte en la misma transacción
 * en que se inserta. Las contrapropuestas no son transiciones del motor. No
 * hay cancelación ni vencimiento (FR-009).
 *
 * El motor valida el rol (`ConciliationWorkflowService`); la parte, el turno,
 * la organización activa y el "no staff" los valida `ConciliationPolicy`, que
 * además exige uno de estos roles para abrir, contraproponer o registrar una
 * sola parte (`ConciliationWorkflowService::actorMayAgree()`).
 *
 * Flujo único en todo el sistema (H1, decisión del usuario 2026-11-22): no es
 * personalizable por organización. `WorkflowController::clone()` rechaza
 * clonar CONCILIATION y `ConciliationWorkflowService` resuelve siempre este
 * workflow de sistema, ignorando cualquier clon ligado a una organización.
 * Se corre al desplegar, como `TransportScheduleWorkflowSeeder`.
 */
class ConciliationWorkflowSeeder extends Seeder
{
    private const TRANSITION_ROLE_CODES = ['ADMINISTRADOR', 'LOGÍSTICA', 'OPERACIONES'];

    public function run(): void
    {
        $workflow = Workflow::query()->updateOrCreate(
            ['tenant_organization_id' => null, 'code' => 'CONCILIATION'],
            [
                'name' => 'Conciliación de pesos de descargue',
                'description' => 'Workflow base del ciclo de vida de conciliations (spec 019): Abierta -> Acordada.',
                'entity_type' => 'CONCILIATION',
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

        $transition = WorkflowTransition::query()->updateOrCreate(
            ['workflow_version_id' => $version->id, 'from_status_code' => 'OPEN', 'to_status_code' => 'AGREED'],
            ['is_automatic' => false, 'requires_approval' => false],
        );

        foreach (Role::query()->whereIn('code', self::TRANSITION_ROLE_CODES)->pluck('id') as $roleId) {
            WorkflowTransitionRole::query()->firstOrCreate([
                'workflow_transition_id' => $transition->id,
                'role_id' => $roleId,
                'business_role_id' => null,
            ]);
        }

        WorkflowEntityBinding::query()->updateOrCreate(
            ['entity_table' => 'conciliations', 'status_column' => 'conciliation_status_id'],
            ['workflow_id' => $workflow->id, 'status_catalog_table' => 'conciliation_statuses'],
        );
    }
}
