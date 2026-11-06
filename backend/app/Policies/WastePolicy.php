<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Waste;
use App\Models\WasteEvaluationRequest;
use App\Models\WasteTreatmentApproval;

/**
 * Núcleo del Módulo Residuos (declaración + clasificación). Acceso DUAL,
 * mismo patrón exacto que `VehiclePolicy`/`BranchTreatmentPolicy`: platform
 * staff gestiona TODOS los residuos; un admin de tenant (o usuario con
 * `wastes.read`) solo los de su propia organización -- ver
 * `Waste::isAccessibleBy()`. SIN restricción de business_role (confirmado
 * por el usuario: "cualquier rol de negocio puede registrar residuos").
 *
 * Las transiciones de workflow (submit/reject) tienen
 * su PROPIO método de Policy, cada uno gateado por su permiso dedicado
 * (`wastes.submit`/`.reject`) -- NO
 * requieren además `wastes.update`, a diferencia de `activate()`/
 * `deactivate()` (que sí siguen el patrón doble-permiso ya establecido en
 * `VehiclePolicy`/`BranchTreatmentPolicy` vía el método `update()`).
 *
 * Cadena Generador -> Subgestor -> Gestor (confirmado por stakeholders
 * reales, 2026-08-09): `view()` se extiende con
 * `Waste::isForwardableBySubgestor()` -- un Subgestor con relación activa
 * puede VER el residuo de su Generador cliente para decidir si reenviarlo,
 * pero `update()`/`submit()` NO se
 * tocan (siguen exigiendo `isAccessibleBy()` a secas) -- el Subgestor nunca
 * edita/clasifica/rechaza el residuo de un Generador ajeno. Ver
 * `requestEvaluation()` abajo para la ability de reenvío en sí.
 *
 * Corrección del modelo de negocio confirmada por el usuario, 2026-08-12: un
 * Gestor con relación `generator_gestor_relationships` ACTIVA gana la MISMA
 * excepción de `view()` que ya tenía el Subgestor (`Waste::
 * isForwardableByGestor()`) -- la declaración de un residuo debe ser visible
 * de inmediato para cualquier Gestor/Subgestor vinculado, sin que nadie
 * tenga que "solicitar evaluación" primero. Igual que con el Subgestor,
 * `update()`/`submit()`/etc. NO se tocan -- el Gestor puede ver y ofrecer su
 * propio tratamiento (`requestEvaluation()`), nunca editar el residuo ajeno.
 * Excepción (decisión 2026-11-05, WF-WST-014): el Gestor vinculado SÍ puede
 * pedir corrección (`reject()`, DEC|REV -> BR); el dueño ya no.
 *
 * Residuos PREAPPROVED (/code-review de la spec 004, 2026-11-04): toda
 * habilidad de ESCRITURA (`update` -- y con ella activate/deactivate, los
 * tres sync de clasificación, la sugerencia y el origen preaprobado --,
 * `submit`, `reject`, `requestEvaluation`)
 * deniega sobre un residuo de referencia del Gestor: ese residuo solo se
 * modifica por `PreapprovedWasteController`, bajo `PreapprovedWastePolicy`
 * (que no pasa por esta clase, igual que `FileController::authorizeEntity()`).
 * Cerrarlo aquí cubre cualquier controlador que autorice contra el residuo.
 * `view` no cambia.
 */
class WastePolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('wastes.read');
    }

    public function view(User $actor, Waste $waste): bool
    {
        return $actor->hasPermission('wastes.read')
            && ($waste->isAccessibleBy($actor) || $waste->isForwardableBySubgestor($actor) || $waste->isForwardableByGestor($actor));
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('wastes.create');
    }

    /**
     * Blindaje posterior a la aprobacion (Fase 3, 2026-08-15). Un residuo
     * APROBADO o SUSPENDIDO ya arrastra solicitudes, programaciones y
     * certificados: editarlo dejaria esos documentos describiendo algo
     * distinto de lo que se movio. El camino previsto es crear un residuo
     * NUEVO; las correcciones puntuales pasan por soporte y las ejecuta
     * EcoLink.
     *
     * ALCANCE: esta puerta la comparten `update()`, `activate()`,
     * `deactivate()`, los tres `sync*()` de clasificacion y
     * `usePreapprovedMatch()` -- todos usan `Gate::authorize('update')`. El
     * dueno de un residuo aprobado, por tanto, tampoco puede activarlo ni
     * inactivarlo. Confirmado por el usuario como deliberado (2026-08-18):
     * sobre un residuo aprobado, todo pasa por soporte.
     *
     * CORRECCION de la justificacion original (2026-08-18): al escribir esto
     * se argumento que inactivar era "retirar de circulacion por otro nombre"
     * y que por eso debia quedar reservado a EcoLink. Eso es FALSO y conviene
     * no repetirlo: `waste.is_active` no gobierna nada del ciclo --
     * `ServiceRequestController::resolveAndValidateItems()` valida propiedad,
     * eje tecnico, vigencia de la evaluacion y `status === APR`, pero NO mira
     * `is_active`; `WasteController::index()` tampoco filtra por el. Un
     * residuo inactivo sigue siendo solicitable. Quien protege "solo EcoLink
     * retira de circulacion" es `SUS`, no este booleano.
     *
     * (Que `is_active` no gobierne nada es un hueco preexistente, senalado al
     * usuario y pendiente de decision aparte.)
     */
    public function update(User $actor, Waste $waste): bool
    {
        if ($waste->isPreapprovedReference()) {
            return false;
        }

        if (! $actor->hasPermission('wastes.update') || ! $waste->isAccessibleBy($actor)) {
            return false;
        }

        if (in_array($waste->status, [Waste::STATUS_APPROVED, Waste::STATUS_SUSPENDED], true)) {
            return $actor->isPlatformStaff();
        }

        return true;
    }

    public function submit(User $actor, Waste $waste): bool
    {
        return ! $waste->isPreapprovedReference() && $actor->hasPermission('wastes.submit') && $waste->isAccessibleBy($actor);
    }

    /**
     * WF-WST-014, pedir corrección (DEC|REV -> BR). Decisiones del 2026-11-05:
     * la pide quien evalúa, no quien declara; el dueño del residuo ya NO
     * puede, aunque tenga `wastes.reject`. Coherente con la decisión del
     * 2026-08-14 (el estado lo gobierna la evaluación del Gestor).
     *
     * Según el estado (ajuste del mismo día):
     *   - REV: solo un Gestor con una evaluación ACTIVA de este residuo
     *     (`waste_treatment_approvals.organization_id` = su organización,
     *     `is_active` = true), para que nadie interrumpa la evaluación de otro
     *     Gestor. Spec 006: o el destinatario de una solicitud de evaluación
     *     PENDIENTE de este residuo.
     *   - DEC (y cualquier otro estado, que el controlador rechaza con 422):
     *     cualquier Gestor con relación activa con el Generador
     *     (`Waste::isForwardableByGestor()`).
     *   - El personal de EcoLink siempre.
     *
     * `startReview()`/`classify()` se retiraron el 2026-11-05 junto con sus
     * endpoints manuales.
     */
    public function reject(User $actor, Waste $waste): bool
    {
        if ($waste->isPreapprovedReference() || ! $actor->hasPermission('wastes.reject')) {
            return false;
        }

        if ($actor->isPlatformStaff()) {
            return true;
        }

        if ($waste->status === Waste::STATUS_IN_REVIEW) {
            if ($actor->tenant_organization_id === null) {
                return false;
            }

            // Spec 006 (edge case "Pedir corrección con una solicitud
            // pendiente"): también el destinatario de una solicitud de
            // evaluación PENDIENTE de este residuo, como con cualquier
            // evaluación activa. En un reenvío S -> G la pide G (su hija está
            // PENDING; la raíz de S queda FORWARDED).
            return $waste->treatmentApprovals()
                ->where('organization_id', $actor->tenant_organization_id)
                ->where('is_active', true)
                ->exists()
                || WasteEvaluationRequest::query()
                    ->where('waste_id', $waste->id)
                    ->where('recipient_organization_id', $actor->tenant_organization_id)
                    ->where('status', WasteEvaluationRequest::STATUS_PENDING)
                    ->exists();
        }

        return $waste->isForwardableByGestor($actor);
    }

    /**
     * Spec 006 (FR-001/FR-002, research R3): el dueño del residuo (o EcoLink)
     * PIDE la evaluación a una contraparte, sin escoger tratamiento
     * (`WasteEvaluationRequestController`). Conserva el requisito original del
     * lado dueño: `wastes.update` + `treatment_approvals.create`.
     *
     * Antes esta ability cubría también al Subgestor que reenviaba eligiendo
     * el tratamiento y al Gestor que ofrecía el suyo, todo por
     * `storeForWaste()`. El reenvío del Subgestor pasó a la solicitud
     * (FR-010) y "Ofrecer mi tratamiento" quedó en `offerTreatment()`.
     */
    public function requestEvaluation(User $actor, Waste $waste): bool
    {
        return ! $waste->isPreapprovedReference()
            && $actor->hasPermission('treatment_approvals.create')
            && $actor->hasPermission('wastes.update')
            && $waste->isAccessibleBy($actor);
    }

    /**
     * Spec 006 (research R8): los ARCHIVOS del residuo para el destinatario de
     * una solicitud de evaluación activa o asignada. Un Gestor que recibe un
     * reenvío puede no tener relación con el Generador, así que `view()` no le
     * deja ver el residuo; el detalle de la solicitud ya le muestra la lista de
     * archivos. Es una ability aparte a propósito: NO abre `view()` (ni el
     * resto del residuo), solo la lectura de sus archivos
     * (`FileController::authorizeEntity()`).
     */
    public function viewFilesAsEvaluationRecipient(User $actor, Waste $waste): bool
    {
        return ! $waste->isPreapprovedReference()
            && $actor->tenant_organization_id !== null
            && $actor->hasPermission('treatment_approvals.read')
            && WasteEvaluationRequest::query()
                ->where('waste_id', $waste->id)
                ->where('recipient_organization_id', $actor->tenant_organization_id)
                ->where(fn ($query) => $query
                    ->whereIn('status', WasteEvaluationRequest::ACTIVE_STATUSES)
                    // Spec 006, T029b M4: con la solicitud ASSIGNED, solo
                    // mientras la evaluación enlazada siga en curso: activa,
                    // sin rechazo técnico y sin cancelación comercial.
                    ->orWhere(fn ($query) => $query
                        ->where('status', WasteEvaluationRequest::STATUS_ASSIGNED)
                        ->whereHas('treatmentApproval', fn ($query) => $query
                            ->where('is_active', true)
                            ->where('technical_status_id', '!=', WasteTreatmentApproval::respelStatusIdForCode('TECH_REJECTED'))
                            ->where('commercial_status_id', '!=', WasteTreatmentApproval::respelStatusIdForCode('COM_CANCELLED')))))
                ->exists();
    }

    /**
     * Spec 006 (FR-002, FR-020): registrar la evaluación de un Gestor externo
     * (asignación delegada) escoge un tratamiento, así que nunca lo hace el
     * Generador dueño del residuo. Solo el personal de EcoLink o un Subgestor
     * con relación activa con el Generador, con
     * `treatment_approvals.assign_delegated`. Alimenta
     * `can_register_delegated_evaluation` en `WasteController::show()`.
     */
    public function registerDelegatedEvaluation(User $actor, Waste $waste): bool
    {
        if ($waste->isPreapprovedReference() || ! $actor->hasPermission('treatment_approvals.assign_delegated')) {
            return false;
        }

        return $actor->isPlatformStaff()
            || (! $waste->isAccessibleBy($actor) && $waste->isForwardableBySubgestor($actor));
    }

    /**
     * "Ofrecer mi tratamiento" (corrección del modelo de negocio, 2026-08-12;
     * sin cambios por la spec 006, FR-017): un Gestor con relación activa con
     * el Generador ofrece un tratamiento de SU PROPIA organización. Es el
     * único modo que queda en `WasteTreatmentApprovalController::storeForWaste()`
     * (research R3); el dueño y el Subgestor reciben 403 ahí.
     */
    public function offerTreatment(User $actor, Waste $waste): bool
    {
        return ! $waste->isPreapprovedReference()
            && $actor->hasPermission('treatment_approvals.create')
            && ! $waste->isAccessibleBy($actor)
            && $waste->isForwardableByGestor($actor);
    }
}
