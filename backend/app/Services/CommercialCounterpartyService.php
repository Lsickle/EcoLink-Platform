<?php

namespace App\Services;

use App\Models\GeneratorGestorRelationship;
use App\Models\GeneratorSubgestorRelationship;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteTreatmentApproval;
use Illuminate\Support\Collection;

/**
 * Quién es la CONTRAPARTE COMERCIAL de un Generador, y a quién le pertenece una
 * evaluación de tratamiento ya registrada.
 *
 * Nace con las Solicitudes de Servicio (2026-08-18), donde una solicitud pasa a
 * tener UN SOLO destinatario y hay que decidir quién es. Hasta ahora la
 * pregunta "¿qué Gestores/Subgestores están vinculados a esta organización?"
 * vivía duplicada inline en más de una docena de sitios
 * (`Waste::isForwardableBySubgestor()`/`ByGestor()`,
 * `WasteController::applyOrganizationVisibility()`,
 * `User::hasActiveGeneratorRelationshipWith()`, `BranchTreatmentController`,
 * `WasteTreatmentApprovalController`…). Este servicio NO los refactoriza -- eso
 * sería un cambio transversal de riesgo innecesario aquí -- pero es el punto
 * único al que deberían converger.
 */
class CommercialCounterpartyService
{
    /**
     * Las organizaciones con vínculo comercial ACTIVO hacia este Generador, de
     * cualquiera de las dos tablas de relación, cada una con el papel por el
     * que aparece.
     *
     * Una misma organización puede figurar en las dos (Gestor con el que
     * además se tiene relación como Subgestor); se devuelve una sola vez,
     * conservando el papel de Gestor, que es el más específico.
     *
     * @return Collection<int, array{organization: Organization, role: 'GESTOR'|'SUBGESTOR'}>
     */
    public function counterpartiesFor(Organization $generator): Collection
    {
        $gestorIds = GeneratorGestorRelationship::query()
            ->where('generator_organization_id', $generator->id)
            ->where('is_active', true)
            ->pluck('gestor_organization_id');

        $subgestorIds = GeneratorSubgestorRelationship::query()
            ->where('generator_organization_id', $generator->id)
            ->where('is_active', true)
            ->pluck('subgestor_organization_id');

        $organizations = Organization::query()
            ->whereIn('id', $gestorIds->merge($subgestorIds)->unique())
            ->get()
            ->keyBy('id');

        return $organizations->map(fn (Organization $organization) => [
            'organization' => $organization,
            'role' => $gestorIds->contains($organization->id) ? 'GESTOR' : 'SUBGESTOR',
        ])->values();
    }

    /**
     * A quién le pertenece comercialmente una evaluación ya registrada.
     *
     * REGLA: si hubo intermediario, GANA EL INTERMEDIARIO. Un residuo evaluado
     * a través de un Subgestor solo se le puede solicitar a ese Subgestor,
     * aunque el Generador tuviera además relación directa con el Gestor que lo
     * evaluó -- la relación comercial de ESE residuo pasó por el Subgestor.
     *
     * | Caso                                   | Columnas de la evaluación         | Contraparte  | Gestor detrás     |
     * |----------------------------------------|-----------------------------------|--------------|-------------------|
     * | Directo a Gestor                       | ambas intermediarias en `null`    | organization | el mismo          |
     * | Subgestor con Gestor DE REFERENCIA     | `delegated_by_organization_id`    | el Subgestor | organization      |
     * | Subgestor que REENVIÓ a Gestor operativo | `forwarded_by_organization_id`  | el Subgestor | organization      |
     *
     * Las dos vías con intermediario se tratan igual por simetría: el usuario
     * describió el caso DELEGADO, y el reenviado comparte exactamente la misma
     * lógica comercial (el Generador nunca tuvo trato con el Gestor final).
     * `delegated_by` tiene prioridad sobre `forwarded_by` por si alguna fila
     * llegara a traer ambas.
     *
     * @return array{counterparty_organization_id: int, gestor_organization_id: int}
     */
    public function resolveForApproval(WasteTreatmentApproval $approval): array
    {
        $intermediaryId = $approval->delegated_by_organization_id ?? $approval->forwarded_by_organization_id;

        return [
            'counterparty_organization_id' => (int) ($intermediaryId ?? $approval->organization_id),
            'gestor_organization_id' => (int) $approval->organization_id,
        ];
    }

    /**
     * Gestores que evalúan ESTE residuo a través de un intermediario, cada
     * uno con la contraparte que el Generador debe ver en su lugar (spec 006,
     * FR-013): evaluaciones con `delegated_by`/`forwarded_by`, y Gestores
     * destinatarios de una solicitud reenviada (hija). Dos consultas, sin N+1.
     *
     * @return array<int, Organization> id del Gestor real => contraparte visible
     */
    public function hiddenEvaluatorsFor(Waste $waste): array
    {
        $map = [];

        WasteTreatmentApproval::query()
            ->where('waste_id', $waste->id)
            ->where(fn ($query) => $query->whereNotNull('delegated_by_organization_id')->orWhereNotNull('forwarded_by_organization_id'))
            ->get(['organization_id', 'delegated_by_organization_id', 'forwarded_by_organization_id'])
            ->each(function (WasteTreatmentApproval $approval) use (&$map) {
                $map[$approval->organization_id] = $approval->delegated_by_organization_id ?? $approval->forwarded_by_organization_id;
            });

        WasteEvaluationRequest::query()
            ->where('waste_id', $waste->id)
            ->whereNotNull('parent_request_id')
            ->with('parent:id,recipient_organization_id')
            ->get(['id', 'recipient_organization_id', 'parent_request_id'])
            ->each(function (WasteEvaluationRequest $child) use (&$map) {
                $map[$child->recipient_organization_id] ??= $child->parent?->recipient_organization_id;
            });

        // Revisión de código (2026-11-06): un Gestor que también evalúa ESTE
        // residuo por la vía directa (solicitud raíz o evaluación sin
        // intermediario) ya es conocido por el Generador; no se le oculta en
        // este residuo. Las filas reenviadas siguen enmascaradas una por una
        // (`maskApprovalForGenerator()`, por su `forwarded_by`).
        if ($map !== []) {
            $directGestorIds = WasteTreatmentApproval::query()
                ->where('waste_id', $waste->id)
                ->whereIn('organization_id', array_keys($map))
                ->whereNull('delegated_by_organization_id')
                ->whereNull('forwarded_by_organization_id')
                ->pluck('organization_id')
                ->merge(WasteEvaluationRequest::query()
                    ->where('waste_id', $waste->id)
                    ->whereNull('parent_request_id')
                    ->whereIn('recipient_organization_id', array_keys($map))
                    ->pluck('recipient_organization_id'))
                ->unique()
                ->all();

            foreach ($directGestorIds as $directGestorId) {
                unset($map[$directGestorId]);
            }
        }

        $map = array_filter($map);
        $organizations = Organization::query()->whereIn('id', array_unique(array_values($map)))->get(['id', 'legal_name'])->keyBy('id');

        return collect($map)
            ->map(fn (int $intermediaryId) => $organizations->get($intermediaryId))
            ->filter()
            ->all();
    }

    /**
     * Quién pide algo "en nombre de la evaluación" ante el Generador (correo de
     * corrección, WF-WST-014): "EcoLink" para el personal de la plataforma; la
     * contraparte si el actor es un Gestor que evalúa a través de un
     * intermediario (FR-013); si no, la razón social de su organización.
     */
    public function visibleActorNameFor(Waste $waste, User $actor): string
    {
        if ($actor->isPlatformStaff()) {
            return 'EcoLink';
        }

        $hidden = $this->hiddenEvaluatorsFor($waste);

        if (isset($hidden[$actor->tenant_organization_id])) {
            return $hidden[$actor->tenant_organization_id]->legal_name;
        }

        return Organization::query()->find($actor->tenant_organization_id)?->legal_name ?? 'El Gestor';
    }

    /**
     * Proyección de una evaluación para el Generador cuando hubo intermediario
     * (spec 006, FR-013; T029b A2, decisión del usuario 2026-11-05: se oculta
     * todo lo que identifique al Gestor de un residuo concreto). La
     * organización pasa a ser el intermediario y del tratamiento solo queda
     * `treatment {id, name}`: ni el tratamiento de sede (sede, licencia,
     * nombre operativo, código interno, observaciones), ni ids del Gestor, ni
     * los usuarios que aprobaron. Solo cambia la respuesta, no la base.
     */
    public function maskApprovalForGenerator(WasteTreatmentApproval $approval): void
    {
        if ($approval->delegated_by_organization_id === null && $approval->forwarded_by_organization_id === null) {
            return;
        }

        $approval->loadMissing([
            'delegatedByOrganization:id,legal_name',
            'forwardedByOrganization:id,legal_name',
            'branchTreatment.treatment:id,name',
        ]);
        $intermediary = $approval->delegatedByOrganization ?? $approval->forwardedByOrganization;
        $treatment = $approval->branchTreatment?->treatment;

        $approval->setRelation('organization', $intermediary ? (new Organization)->forceFill([
            'id' => $intermediary->id,
            'legal_name' => $intermediary->legal_name,
        ]) : null);
        $approval->makeHidden([
            'organization_id', 'tenant_organization_id', 'branch_treatment_id',
            'technical_approved_by', 'commercial_approved_by',
            'branchTreatment', 'technicalApprovedBy', 'commercialApprovedBy',
        ]);
        $approval->setAttribute('treatment', $treatment ? ['id' => $treatment->id, 'name' => $treatment->name] : null);
    }
}
