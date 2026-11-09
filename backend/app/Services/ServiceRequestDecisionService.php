<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\ServiceItemStatus;
use App\Models\SubgestorGestorRelationship;
use App\Models\User;
use App\Models\WasteServiceRequest;
use App\Notifications\ServiceRequestDecidedNotification;
use App\Notifications\ServiceRequestIntermediaryApprovedNotification;
use App\Policies\ServiceRequestPolicy;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Spec 011 (US1, US2, research R1/R2/R6/R7): decisión de la Solicitud de
 * Cargue COMPLETA, en reemplazo de la decisión por ítem (FR-001).
 *
 *   - Directo (destinatario = Gestor): un paso; aprobar deja `APPROVED`.
 *   - Cadena (destinatario = Subgestor, Gestor distinto): el Subgestor aprueba
 *     `UNDER_REVIEW -> INTERMEDIARY_APPROVED` y el Gestor da la aprobación
 *     final `INTERMEDIARY_APPROVED -> APPROVED` (FR-004).
 *   - Rechazar, en cualquier paso, deja `REJECTED` con motivo (FR-002/FR-006).
 *
 * Todo sobre la fila bloqueada (`lockForUpdate`, mismo patrón que
 * `UnloadRequestWorkflowService`, spec 009): el paso se recalcula ahí y, si el
 * cliente vio otro estado (`expected_status`), 409 sin escribir (FR-010).
 *
 * El motor de Workflow sigue validando el rol de negocio de cada transición
 * (`ServiceRequestApprovalService::transitionHeader()`); quién decide el paso
 * actual lo decide `WasteServiceRequest::pendingDeciderOrganizationId()`.
 *
 * Los correos se envían después del commit: no se avisa de algo que se
 * revirtió (R7).
 */
class ServiceRequestDecisionService
{
    /**
     * @return array{service_request: WasteServiceRequest, from: string, to: string, decider_organization_id: int|null}
     */
    public static function approve(WasteServiceRequest $serviceRequest, User $actor, ?string $expectedStatus = null): array
    {
        $result = DB::transaction(function () use ($serviceRequest, $actor, $expectedStatus) {
            [$locked, $fromCode, $deciderOrganizationId] = self::lockForDecision($serviceRequest, $actor, $expectedStatus);

            // FR-019: no se aprueba ningún paso con un vínculo inactivo.
            self::assertLinksActive($locked);

            $isFirstStepOfChain = $locked->requiresIntermediaryApproval() && $fromCode !== 'INTERMEDIARY_APPROVED';
            $toCode = $isFirstStepOfChain ? 'INTERMEDIARY_APPROVED' : 'APPROVED';

            ServiceRequestApprovalService::transitionHeader($locked, $actor, $toCode);

            $locked->forceFill($isFirstStepOfChain
                ? ['intermediary_decided_by' => $actor->id, 'intermediary_decided_at' => now(), 'updated_by' => $actor->id]
                : ['decided_by' => $actor->id, 'decided_at' => now(), 'updated_by' => $actor->id])->save();

            // FR-005 (R1): con la aprobación final todos los ítems quedan
            // aceptados -- Programación de Recolección solo agenda ítems ACCEPTED.
            if ($toCode === 'APPROVED') {
                $locked->items()->update(['item_status_id' => self::itemStatusId('ACCEPTED')]);
            }

            return ['service_request' => $locked->fresh(), 'from' => $fromCode, 'to' => $toCode, 'decider_organization_id' => $deciderOrganizationId];
        });

        $result['to'] === 'INTERMEDIARY_APPROVED'
            ? self::notifyIntermediaryApproval($result['service_request'])
            : self::notifyFinalDecision($result['service_request'], $result['from'], approved: true);

        return $result;
    }

    /**
     * Rechazar siempre se permite aunque un vínculo se haya inactivado
     * (FR-019). Los ítems quedan `PENDING`; el motivo va en la cabecera (R1).
     *
     * @return array{service_request: WasteServiceRequest, from: string, to: string, decider_organization_id: int|null}
     */
    public static function reject(WasteServiceRequest $serviceRequest, User $actor, string $reason, ?string $expectedStatus = null): array
    {
        $result = DB::transaction(function () use ($serviceRequest, $actor, $reason, $expectedStatus) {
            [$locked, $fromCode, $deciderOrganizationId] = self::lockForDecision($serviceRequest, $actor, $expectedStatus);

            ServiceRequestApprovalService::transitionHeader($locked, $actor, 'REJECTED');

            $locked->forceFill([
                'decided_by' => $actor->id,
                'decided_at' => now(),
                'rejection_reason' => $reason,
                'updated_by' => $actor->id,
            ])->save();

            return ['service_request' => $locked->fresh(), 'from' => $fromCode, 'to' => 'REJECTED', 'decider_organization_id' => $deciderOrganizationId];
        });

        self::notifyFinalDecision($result['service_request'], $result['from'], approved: false);

        return $result;
    }

    /**
     * Bloquea la fila y re-evalúa sobre ella, en este orden:
     *   1. 403 si el actor no participa de la decisión de esta solicitud;
     *   2. 409 si el cliente vio otro estado (FR-010) -- antes del paso, para
     *      que el segundo usuario del Subgestor reciba el aviso y no un 403;
     *   3. 403 si el paso actual es de otra organización (FR-007);
     *   4. 422 si no hay paso pendiente (Borrador, Aprobada, Rechazada,
     *      Cancelada).
     *
     * @return array{0: WasteServiceRequest, 1: string, 2: int|null}
     */
    private static function lockForDecision(WasteServiceRequest $serviceRequest, User $actor, ?string $expectedStatus): array
    {
        $locked = WasteServiceRequest::query()->whereKey($serviceRequest->id)->lockForUpdate()->firstOrFail();
        $locked->load('serviceStatus');
        $policy = new ServiceRequestPolicy;

        abort_unless($policy->participatesInDecision($actor, $locked), 403, 'No tiene permiso para decidir esta solicitud.');

        $fromCode = (string) $locked->serviceStatus?->code;

        if ($expectedStatus !== null && $expectedStatus !== $fromCode) {
            throw new HttpResponseException(response()->json([
                'message' => 'La solicitud cambió mientras la revisaba (otra persona ya la decidió). Recárguela para ver la versión actual.',
                // Solo la cabecera y el paso: el detalle completo, con la
                // máscara de cada lado, se pide de nuevo con `show()`.
                'service_request' => collect($locked
                    ->append(['pending_decider_organization_id', 'requires_intermediary_approval', 'rejected_step'])
                    ->toArray())
                    ->only(['id', 'request_code', 'service_status', 'pending_decider_organization_id', 'requires_intermediary_approval', 'rejected_step'])
                    ->all(),
            ], 409));
        }

        // T035 (hallazgo 7): el paso se calcula UNA vez sobre la fila
        // bloqueada (antes `ServiceRequestPolicy::decide()` repetía la
        // participación y el paso).
        $deciderOrganizationId = $locked->pendingDeciderOrganizationId();

        abort_if(
            ! $actor->isPlatformStaff() && $deciderOrganizationId !== null && $deciderOrganizationId !== $actor->tenant_organization_id,
            403,
            'Este paso de la solicitud lo decide otra organización.',
        );

        // T035 (hallazgo 1): una fila vieja sin destinatario cuyos ítems
        // evaluaron varios Gestores no tiene decisor único; solo el personal
        // de EcoLink la puede resolver (si no, quedaría trabada para siempre).
        $isUnownedLegacyStep = $actor->isPlatformStaff()
            && $locked->counterparty_organization_id === null
            && in_array($fromCode, ['SUBMITTED', 'UNDER_REVIEW'], true);

        if ($deciderOrganizationId === null && ! $isUnownedLegacyStep) {
            throw ValidationException::withMessages([
                'service_status' => ['Esta solicitud no tiene ningún paso de aprobación pendiente.'],
            ]);
        }

        return [$locked, $fromCode, $deciderOrganizationId];
    }

    /**
     * Spec 011 (FR-019, research R5): el vínculo Generador <-> destinatario y,
     * en la cadena, Subgestor <-> Gestor siguen activos. Las filas viejas sin
     * destinatario no se revisan (no tienen con quién).
     */
    private static function assertLinksActive(WasteServiceRequest $serviceRequest): void
    {
        $errors = self::linkErrors($serviceRequest);

        if ($errors !== []) {
            throw ValidationException::withMessages(['relationship' => $errors]);
        }
    }

    /**
     * @return list<string>
     */
    private static function linkErrors(WasteServiceRequest $serviceRequest): array
    {
        if ($serviceRequest->counterparty_organization_id === null) {
            return [];
        }

        $errors = [];

        if (! self::generatorLinkIsActive($serviceRequest)) {
            $errors[] = 'El vínculo comercial entre el Generador y el destinatario ya no está activo: la solicitud no se puede aprobar.';
        }

        if ($serviceRequest->requiresIntermediaryApproval() && ! self::chainLinkIsActive($serviceRequest)) {
            $errors[] = 'El vínculo entre el Subgestor y el Gestor que trata los residuos ya no está activo: la solicitud no se puede aprobar.';
        }

        return $errors;
    }

    /**
     * El destinatario sigue entre los vínculos activos del Generador. Público:
     * también lo revisa `ServiceRequestController::submit()` (FR-016).
     */
    public static function generatorLinkIsActive(WasteServiceRequest $serviceRequest): bool
    {
        $generator = Organization::query()->find($serviceRequest->organization_id);

        return $generator !== null && (new CommercialCounterpartyService)->counterpartiesFor($generator)
            ->contains(fn (array $entry) => (int) $entry['organization']->id === (int) $serviceRequest->counterparty_organization_id);
    }

    /**
     * En la cadena, el Subgestor sigue vinculado al Gestor que trata. Mismo
     * criterio que la solicitud de descargue (spec 009): ambos usan
     * `SubgestorGestorRelationship::isActiveBetween()`.
     */
    public static function chainLinkIsActive(WasteServiceRequest $serviceRequest): bool
    {
        return SubgestorGestorRelationship::isActiveBetween($serviceRequest->counterparty_organization_id, $serviceRequest->gestor_organization_id);
    }

    /**
     * Spec 011 (FR-021): el Subgestor aprobó el primer paso. Avisa SOLO al
     * Gestor, que recién ahora ve la solicitud. Decisión del usuario
     * (2026-11-09): el Generador no recibe correo en este paso; para él la
     * solicitud sigue "En revisión" hasta la decisión final.
     */
    private static function notifyIntermediaryApproval(WasteServiceRequest $serviceRequest): void
    {
        OrganizationNotifier::notify(
            (int) $serviceRequest->gestor_organization_id,
            'service_requests.evaluate',
            new ServiceRequestIntermediaryApprovedNotification(
                $serviceRequest,
                $serviceRequest->counterpartyOrganization?->legal_name ?? 'El Subgestor',
            ),
        );
    }

    /**
     * Spec 011 (FR-022): la solicitud quedó Aprobada o Rechazada.
     *   - al Generador, siempre. Por la máscara de la spec 006 (FR-013) se le
     *     nombra a su contraparte, nunca al Gestor detrás del Subgestor;
     *   - en la cadena, copia al Subgestor si la decisión fue del paso final
     *     (no la tomó él). Si el Subgestor rechazó, el Gestor no recibe nada.
     */
    private static function notifyFinalDecision(WasteServiceRequest $serviceRequest, string $fromCode, bool $approved): void
    {
        OrganizationNotifier::notify(
            $serviceRequest->organization_id,
            'service_requests.read',
            new ServiceRequestDecidedNotification(
                $serviceRequest,
                $serviceRequest->counterpartyOrganization?->legal_name ?? 'El destinatario',
                $approved,
                $serviceRequest->rejection_reason,
            ),
        );

        if ($serviceRequest->requiresIntermediaryApproval() && $fromCode === 'INTERMEDIARY_APPROVED') {
            OrganizationNotifier::notify(
                (int) $serviceRequest->counterparty_organization_id,
                'service_requests.evaluate',
                new ServiceRequestDecidedNotification(
                    $serviceRequest,
                    $serviceRequest->gestorOrganization?->legal_name ?? 'El Gestor',
                    $approved,
                    $serviceRequest->rejection_reason,
                    forIntermediary: true,
                ),
            );
        }
    }

    private static function itemStatusId(string $code): int
    {
        $id = ServiceItemStatus::query()->where('code', $code)->value('id');

        if ($id === null) {
            throw new \LogicException("Catálogo service_item_statuses sin el valor '{$code}' sembrado.");
        }

        return $id;
    }
}
