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
 * Spec 020 (data-model §0, research R2, D-WF-06): workflow de sistema
 * `WEIGHT_DISTRIBUTION` (`entity_type = WEIGHT_DISTRIBUTION`) sobre
 * `weight_distribution_statuses`. Copia de `ConciliationWorkflowSeeder`.
 *
 * Dos transiciones humanas con ADMINISTRADOR, LOGÍSTICA y OPERACIONES:
 * DRAFT -> CONFIRMED y, desde la anulación (data-model §6, research R13,
 * Clarification 21, FR-025), CONFIRMED -> ANNULLED
 * (`WeightDistributionService::annul()`, por `transition()` con revisión de
 * rol). La usa la confirmación del Subgestor
 * (`WeightDistributionWorkflowService::transition()`, que valida el rol) y la
 * distribución automática (`transitionAsSystem()`, sin revisión de rol: no
 * hay persona que confirme, R2). Guardar borradores no es una transición.
 *
 * Flujo único en todo el sistema (como CONCILIATION): `WorkflowController::
 * clone()` rechaza clonar WEIGHT_DISTRIBUTION y el servicio resuelve siempre
 * este workflow de sistema. Se corre al desplegar.
 */
class WeightDistributionWorkflowSeeder extends Seeder
{
    private const TRANSITION_ROLE_CODES = ['ADMINISTRADOR', 'LOGÍSTICA', 'OPERACIONES'];

    /** @var list<array{0: string, 1: string}> from => to */
    private const TRANSITIONS = [['DRAFT', 'CONFIRMED'], ['CONFIRMED', 'ANNULLED']];

    public function run(): void
    {
        $workflow = Workflow::query()->updateOrCreate(
            ['tenant_organization_id' => null, 'code' => 'WEIGHT_DISTRIBUTION'],
            [
                'name' => 'Distribución de pesos de descargue',
                'description' => 'Workflow base del ciclo de vida de weight_distributions (spec 020): Borrador -> Confirmada -> Anulada.',
                'entity_type' => 'WEIGHT_DISTRIBUTION',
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
            ['entity_table' => 'weight_distributions', 'status_column' => 'weight_distribution_status_id'],
            ['workflow_id' => $workflow->id, 'status_catalog_table' => 'weight_distribution_statuses'],
        );
    }
}
