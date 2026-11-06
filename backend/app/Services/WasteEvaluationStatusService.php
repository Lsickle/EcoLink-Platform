<?php

namespace App\Services;

use App\Http\Controllers\Concerns\LogsSecurityEvents;
use App\Models\Organization;
use App\Models\User;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteTreatmentApproval;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Reglas compartidas entre la evaluación del Gestor
 * (`WasteTreatmentApprovalController`) y la herencia del tratamiento
 * preaprobado (`PreapprovedTreatmentInheritanceService`). Centralizadas aquí
 * por el /code-review de la spec 004 (2026-11-04): antes la herencia
 * reimplementaba el cambio de estado del residuo y el chequeo de duplicado.
 */
class WasteEvaluationStatusService
{
    use LogsSecurityEvents;

    /**
     * Spec 008 (R2): desde dónde puede llegar un residuo a Aprobado. DEC se
     * admite porque la evaluación delegada (decisión 4) y la herencia de un
     * preaprobado al declarar (edge case de la spec) aprueban un residuo
     * Declarado sin pasar por En Revisión. Nunca desde Borrador ni Suspendido.
     */
    private const STATUSES_THAT_CAN_BE_APPROVED = [Waste::STATUS_DECLARED, Waste::STATUS_IN_REVIEW, Waste::STATUS_CLASSIFIED];

    /**
     * Spec 008 (R2, FR-001..FR-006): regla única del estado del residuo tras
     * cualquier cambio TÉCNICO, del Gestor o del Subgestor. Lo comercial no
     * la llama (FR-010).
     *
     * - alguna técnica rechazada -> Declarado si el residuo queda ocioso;
     * - técnicamente completa -> Aprobado;
     * - técnica del Gestor aprobada y la del Subgestor pendiente -> Clasificado.
     *
     * No actúa sobre Borrador, Suspendido ni Aprobado.
     */
    public function syncAfterTechnicalChange(Request $request, User $actor, WasteTreatmentApproval $treatmentApproval): void
    {
        $waste = $treatmentApproval->waste;

        if ($waste === null || ! in_array($waste->status, self::STATUSES_THAT_CAN_BE_APPROVED, true)) {
            return;
        }

        $metadata = ['waste_treatment_approval_id' => $treatmentApproval->id, 'organization_id' => $treatmentApproval->organization_id];

        if ($treatmentApproval->isTechnicallyRejected()) {
            $rejectedByIntermediary = $treatmentApproval->intermediary_technical_status === 'REJECTED';
            $notes = $rejectedByIntermediary
                ? $treatmentApproval->intermediary_technical_notes
                : $treatmentApproval->technical_notes;

            // Decisión 2026-11-06 (M4): `rejected_by` permite a la pestaña
            // Actividad ocultar al Generador el motivo del Gestor de una
            // cadena sin reescribir el log (`WasteController::activity()`).
            $this->returnToDeclaredIfIdle(
                $request, $actor, $waste,
                'Residuo devuelto a Declarado tras un rechazo tecnico: '.$notes,
                [...$metadata, 'rejected_by' => $rejectedByIntermediary ? 'INTERMEDIARY' : 'GESTOR'],
            );

            return;
        }

        if ($treatmentApproval->isTechnicallyComplete()) {
            $this->transitionWaste(
                $request, $actor, $waste, Waste::STATUS_APPROVED,
                'WASTE_APPROVED', 'Residuo aprobado: tiene todas sus aprobaciones tecnicas y ya puede usarse en Solicitudes de Servicio.',
                $metadata,
            );

            return;
        }

        if ($treatmentApproval->technical_status === 'APPROVED') {
            $this->transitionWaste(
                $request, $actor, $waste, Waste::STATUS_CLASSIFIED,
                'WASTE_CLASSIFIED', 'Residuo clasificado: falta la aprobación técnica del Subgestor.',
                $metadata,
            );
        }
    }

    /**
     * El estado del residuo lo gobierna la EVALUACIÓN, no su dueño (modelo
     * confirmado por el usuario, 2026-08-14). Estas transiciones son
     * AUTOMÁTICAS: no hay un botón aparte que se pueda olvidar, ni forma de
     * que el residuo quede diciendo "Declarado" mientras ya tiene tratamiento.
     *
     * NUNCA toca un residuo APROBADO o SUSPENDIDO: una vez aprobado, solo
     * EcoLink puede moverlo (`WasteController::suspend()/reactivate()`). Eso
     * protege la trazabilidad de las solicitudes, programaciones y
     * certificados que ya cuelgan de él. Spec 008 (R2): a APR solo se entra
     * desde un estado del flujo de evaluación (`transitionWaste()`).
     */
    public function syncWasteStatus(Request $request, User $actor, WasteTreatmentApproval $treatmentApproval, string $toStatus, string $eventType, string $description): void
    {
        $waste = $treatmentApproval->waste;

        if ($waste === null) {
            return;
        }

        $this->transitionWaste(
            $request, $actor, $waste, $toStatus, $eventType, $description,
            ['waste_treatment_approval_id' => $treatmentApproval->id, 'organization_id' => $treatmentApproval->organization_id],
        );
    }

    /**
     * Misma regla que `syncWasteStatus()`, a nivel del residuo: la usan las
     * solicitudes de evaluación (spec 006), que todavía no tienen una
     * evaluación con la que identificarse. Devuelve si hubo cambio.
     *
     * @param  array<string, mixed>  $metadata  se suma a `waste_id`
     */
    public function transitionWaste(Request $request, User $actor, Waste $waste, string $toStatus, string $eventType, string $description, array $metadata = []): bool
    {
        $frozen = [Waste::STATUS_APPROVED, Waste::STATUS_SUSPENDED];

        if (in_array($waste->status, $frozen, true)) {
            return false;
        }

        // Spec 008 (R2): APR solo desde el flujo de evaluación. Antes se
        // podía entrar desde Suspendido (la excepción del approve-final, ya
        // retirado) y desde Borrador.
        if ($toStatus === Waste::STATUS_APPROVED && ! in_array($waste->status, self::STATUSES_THAT_CAN_BE_APPROVED, true)) {
            return false;
        }

        if ($waste->status === $toStatus) {
            return false;
        }

        $waste->forceFill(['status' => $toStatus, 'updated_by' => $actor->id])->save();

        // El evento lleva `waste_id` en la metadata, que es por donde filtra
        // la pestaña Actividad (`WasteController::activity()`).
        $this->logSecurityEvent(
            $request, $eventType, 'SUCCESS', $description, $actor,
            ['waste_id' => $waste->id, ...$metadata],
        );

        return true;
    }

    /**
     * "Trabajo de evaluación activo" del residuo (spec 006, research R4):
     * solicitudes PENDING o FORWARDED, más evaluaciones `is_active` cuyo eje
     * técnico no fue rechazado. Una sola consulta por tabla.
     */
    public function hasActiveEvaluationWork(Waste $waste): bool
    {
        $hasActiveRequest = WasteEvaluationRequest::query()
            ->where('waste_id', $waste->id)
            ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
            ->exists();

        if ($hasActiveRequest) {
            return true;
        }

        $rejectedId = WasteTreatmentApproval::respelStatusIdForCode('TECH_REJECTED');

        // Spec 008 (R3): una evaluación con CUALQUIER técnica rechazada (la
        // del Gestor o la del Subgestor) deja de ser trabajo activo; una
        // cadena con la técnica del Subgestor pendiente sí lo es.
        return WasteTreatmentApproval::query()
            ->where('waste_id', $waste->id)
            ->where('is_active', true)
            ->when($rejectedId !== null, fn ($query) => $query
                ->where('technical_status_id', '!=', $rejectedId)
                ->where(fn ($query) => $query->whereNull('intermediary_technical_status_id')
                    ->orWhere('intermediary_technical_status_id', '!=', $rejectedId)))
            ->exists();
    }

    /**
     * Quién está evaluando el residuo todavía (spec 006, FR-018), sobre el
     * mismo "trabajo activo" de `hasActiveEvaluationWork()`:
     *   - solicitud raíz PENDING  -> el destinatario, etapa PENDING;
     *   - raíz FORWARDED (S -> G) -> S, etapa FORWARDED;
     *   - evaluación activa con el eje técnico todavía PENDIENTE -> etapa
     *     IN_EVALUATION. Las aprobadas ya no están "evaluando" y las
     *     rechazadas tampoco cuentan;
     *   - spec 008: cadena con la técnica del Gestor aprobada y la del
     *     Subgestor pendiente -> el Subgestor, etapa INTERMEDIARY_TECHNICAL.
     * Una entrada por organización visible, con la etapa más avanzada.
     *
     * Con `$revealChain` (personal de EcoLink) las cadenas S -> G llevan
     * `forwarded_to` con el Gestor real; sin él (el Generador) se muestra solo
     * la contraparte, que es lo que el Generador ve en todo lo demás (FR-013).
     *
     * @return list<array{organization: array{id: int, legal_name: string}, role: string, stage: string, since: string|null, forwarded_to?: array{id: int, legal_name: string}}>
     */
    public function evaluatingOrganizations(Waste $waste, bool $revealChain): array
    {
        $entries = [];
        $rank = ['PENDING' => 0, 'FORWARDED' => 1, 'IN_EVALUATION' => 2, 'INTERMEDIARY_TECHNICAL' => 3];

        $add = function (?Organization $organization, string $role, string $stage, $since, ?Organization $forwardedTo) use (&$entries, $rank, $revealChain) {
            if ($organization === null) {
                return;
            }

            $current = $entries[$organization->id] ?? null;

            if ($current !== null && $rank[$current['stage']] >= $rank[$stage]) {
                return;
            }

            $entry = [
                'organization' => ['id' => $organization->id, 'legal_name' => $organization->legal_name],
                'role' => $role,
                'stage' => $stage,
                'since' => $since?->toJSON(),
            ];

            if ($revealChain && $forwardedTo !== null) {
                $entry['forwarded_to'] = ['id' => $forwardedTo->id, 'legal_name' => $forwardedTo->legal_name];
            }

            $entries[$organization->id] = $entry;
        };

        $roots = WasteEvaluationRequest::query()
            ->where('waste_id', $waste->id)
            ->whereNull('parent_request_id')
            ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
            ->with([
                'recipient:id,legal_name',
                'children' => fn ($query) => $query->where('status', WasteEvaluationRequest::STATUS_PENDING)->with('recipient:id,legal_name'),
            ])
            ->get();

        foreach ($roots as $root) {
            if ($root->status === WasteEvaluationRequest::STATUS_PENDING) {
                $add($root->recipient, $root->recipient_role, 'PENDING', $root->created_at, null);

                continue;
            }

            $child = $root->children->sortByDesc('created_at')->first();
            $add($root->recipient, $root->recipient_role, 'FORWARDED', $child?->created_at ?? $root->updated_at, $child?->recipient);
        }

        $pendingId = WasteTreatmentApproval::respelStatusIdForCode('TECH_PENDING');

        WasteTreatmentApproval::query()
            ->where('waste_id', $waste->id)
            ->where('is_active', true)
            ->where('technical_status_id', $pendingId)
            ->with(['organization:id,legal_name', 'forwardedByOrganization:id,legal_name', 'delegatedByOrganization:id,legal_name'])
            ->get()
            ->each(function (WasteTreatmentApproval $approval) use ($add) {
                $intermediary = $approval->delegatedByOrganization ?? $approval->forwardedByOrganization;

                if ($intermediary !== null) {
                    $add($intermediary, WasteEvaluationRequest::ROLE_SUBGESTOR, 'IN_EVALUATION', $approval->created_at, $approval->organization);
                } else {
                    $add($approval->organization, WasteEvaluationRequest::ROLE_GESTOR, 'IN_EVALUATION', $approval->created_at, null);
                }
            });

        // Spec 008 (T018, hallazgo C1): con la técnica del Gestor aprobada y
        // la del Subgestor pendiente, el Subgestor sigue evaluando: etapa
        // INTERMEDIARY_TECHNICAL ("pendiente de su aprobación técnica").
        WasteTreatmentApproval::query()
            ->where('waste_id', $waste->id)
            ->where('is_active', true)
            ->where('technical_status_id', WasteTreatmentApproval::respelStatusIdForCode('TECH_APPROVED'))
            ->where('intermediary_technical_status_id', $pendingId)
            ->with(['organization:id,legal_name', 'forwardedByOrganization:id,legal_name', 'delegatedByOrganization:id,legal_name'])
            ->get()
            ->each(fn (WasteTreatmentApproval $approval) => $add(
                $approval->delegatedByOrganization ?? $approval->forwardedByOrganization,
                WasteEvaluationRequest::ROLE_SUBGESTOR, 'INTERMEDIARY_TECHNICAL',
                $approval->technical_approved_at ?? $approval->updated_at, $approval->organization,
            ));

        return array_values($entries);
    }

    /**
     * Regreso a Declarado tras declinar una solicitud o rechazar técnicamente
     * una evaluación (spec 006, R4 y FR-014; confirmado por el usuario el
     * 2026-11-05): SOLO si no queda trabajo de evaluación activo NI un
     * tratamiento viable. Antes el rechazo técnico devolvía a Declarado aunque
     * otra evaluación siguiera pendiente, y un Gestor tumbaba el trabajo de
     * otro.
     *
     * Solo actúa desde En Revisión o Clasificado. No toca Aprobado ni
     * Suspendido (regla de `transitionWaste()`), ni un Borrador: ese estado lo
     * fijó una corrección pedida (WF-WST-014) y volver a Declarado sin pasar
     * por la declaración se saltaría sus validaciones. Devuelve si hubo cambio.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function returnToDeclaredIfIdle(Request $request, User $actor, Waste $waste, string $description, array $metadata = []): bool
    {
        // T029b M5: relee el residuo bloqueado. Dentro de la transacción del
        // llamador (que ya lo bloqueó primero) no espera; fuera de una, el
        // bloqueo dura lo que la sentencia.
        $waste = Waste::query()->lockForUpdate()->find($waste->id) ?? $waste;

        if (! in_array($waste->status, [Waste::STATUS_IN_REVIEW, Waste::STATUS_CLASSIFIED], true)) {
            return false;
        }

        if ($waste->hasViableTreatment() || $this->hasActiveEvaluationWork($waste)) {
            return false;
        }

        return $this->transitionWaste($request, $actor, $waste, Waste::STATUS_DECLARED, 'WASTE_RETURNED_TO_DECLARED', $description, $metadata);
    }

    /** Ya hay una evaluación ACTIVA del mismo residuo y tratamiento de sede (FR-012 de la spec 004). */
    public function hasActiveApprovalFor(int $wasteId, int $branchTreatmentId): bool
    {
        return WasteTreatmentApproval::query()
            ->where('waste_id', $wasteId)
            ->where('branch_treatment_id', $branchTreatmentId)
            ->where('is_active', true)
            ->exists();
    }

    /**
     * "Duplicada" = otra evaluación ACTIVA del mismo par, no "nunca el mismo
     * par en la historia": una cancelada debe poder solicitarse de nuevo. Ver
     * el razonamiento completo (UNIQUE parcial diferido) en
     * `WasteTreatmentApprovalController::assertNoActiveDuplicateRequest()`.
     */
    public function assertNoActiveDuplicateRequest(int $wasteId, int $branchTreatmentId): void
    {
        if ($this->hasActiveApprovalFor($wasteId, $branchTreatmentId)) {
            throw ValidationException::withMessages([
                'branch_treatment_id' => ['Ya existe una solicitud de evaluación activa para este residuo y este tratamiento de sede.'],
            ]);
        }
    }
}
