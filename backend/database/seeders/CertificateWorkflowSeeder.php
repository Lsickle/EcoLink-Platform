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
 * Spec 021 (data-model §0, research R6, D-WF-06): workflow de sistema
 * `CERTIFICATE` (`entity_type = CERTIFICATE`) sobre `certificate_statuses`.
 * Copia de `WeightDistributionWorkflowSeeder`.
 *
 * Dos transiciones humanas:
 *   - DRAFT -> ISSUED (firmar y emitir): sin roles desde la spec 029
 *     (Clarification 11): cada casilla la firma quien tiene su permiso; la
 *     última firma hace la transición.
 *   - ISSUED -> REVOKED: ADMINISTRADOR (Clarification 18, FR-020, D-CER-04).
 *
 * El ADMINISTRADOR de EcoLink pasa la misma transición (el motor deja pasar
 * al staff); `CertificatePolicy` decide el alcance: el Administrador del
 * gestor emisor revoca lo suyo y el de EcoLink cualquiera. Sin la columna
 * `requires_platform_tenant` del DDL documentado (R6).
 *
 * Flujo único (como WEIGHT_DISTRIBUTION): `WorkflowController::clone()`
 * rechaza clonar CERTIFICATE y el servicio resuelve siempre este workflow
 * de sistema. Guardar el borrador y la entrega no son transiciones. Se
 * corre al desplegar.
 */
class CertificateWorkflowSeeder extends Seeder
{
    /** @var array<int, array{0: string, 1: string, 2: list<string>}> from, to, roles */
    private const TRANSITIONS = [
        // Spec 029 (Clarification 11): sin roles; quién firma cada casilla lo decide su permiso.
        ['DRAFT', 'ISSUED', []],
        ['ISSUED', 'REVOKED', ['ADMINISTRADOR']],
    ];

    public function run(): void
    {
        $workflow = Workflow::query()->updateOrCreate(
            ['tenant_organization_id' => null, 'code' => 'CERTIFICATE'],
            [
                'name' => 'Certificados de tratamiento y disposición',
                'description' => 'Workflow base del ciclo de vida de certificates (spec 021): Borrador -> Emitido -> Revocado.',
                'entity_type' => 'CERTIFICATE',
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

        foreach (self::TRANSITIONS as [$from, $to, $roleCodes]) {
            $transition = WorkflowTransition::query()->updateOrCreate(
                ['workflow_version_id' => $version->id, 'from_status_code' => $from, 'to_status_code' => $to],
                ['is_automatic' => false, 'requires_approval' => false],
            );

            // Spec 029 (Clarification 11): DRAFT -> ISSUED queda sin roles aunque se hayan agregado antes.
            if ($from === 'DRAFT' && $to === 'ISSUED') {
                WorkflowTransitionRole::query()->where('workflow_transition_id', $transition->id)->delete();
            }

            foreach (Role::query()->whereIn('code', $roleCodes)->pluck('id') as $roleId) {
                WorkflowTransitionRole::query()->firstOrCreate([
                    'workflow_transition_id' => $transition->id,
                    'role_id' => $roleId,
                    'business_role_id' => null,
                ]);
            }
        }

        WorkflowEntityBinding::query()->updateOrCreate(
            ['entity_table' => 'certificates', 'status_column' => 'certificate_status_id'],
            ['workflow_id' => $workflow->id, 'status_catalog_table' => 'certificate_statuses'],
        );
    }
}
