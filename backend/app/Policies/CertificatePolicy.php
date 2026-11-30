<?php

namespace App\Policies;

use App\Models\Certificate;
use App\Models\CertificateSignature;
use App\Models\User;
use App\Services\Certificates\CertificateWorkflowService;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;

/**
 * Spec 021 (research R10; FR-017, FR-005, FR-007, FR-014, FR-015, FR-019,
 * FR-020; RN-188, D-CER-04): quién ve y quién actúa sobre un certificado.
 *
 * Perspectivas (sin mirar el permiso, deciden entre 403 y el 404 idéntico):
 *   - gestor emisor (`gestor_organization_id`): todos, incluidos borradores;
 *   - staff (organización plataforma): todos;
 *   - Subgestor (`subgestor_organization_id`): emitidos y revocados;
 *   - generador (`generator_organization_id`): emitidos o revocados que le
 *     quedaron disponibles alguna vez (`made_available_at` no nulo);
 *   - **matriz** (RN-188): lo mismo que el generador para sus hijas
 *     **directas** (`organizations.parent_organization_id` = la del actor),
 *     solo lectura. Primera implementación de RN-188 en el proyecto, limitada
 *     a certificados (no se generaliza aquí).
 *   - Un transportador sin rol Subgestor no es perspectiva: 404.
 * Ver exige además `certificates.read`.
 *
 * Acciones (403 a quien ve y no puede; organización activa, nunca staff,
 * salvo revocar):
 *   - `edit` (Clarification 29): gestor emisor, `certificates.manage` y
 *     uno de `EDITOR_ROLE_CODES` (ADMINISTRADOR, OPERACIONES,
 *     TECNICO_AMBIENTAL o LOGÍSTICA, que prepara el borrador sin firmar);
 *     en borrador. No depende del motor: un rol nuevo en DRAFT -> ISSUED
 *     no edita.
 *   - `issue` / `signSlot` (spec 029, FR-001 a FR-003): firmar una casilla
 *     (Operaciones, Dirección de planta, Logística) exige ser del gestor
 *     emisor y el permiso de esa casilla (`SLOT_PERMISSIONS`); sin roles del
 *     motor (Clarification 11; la última firma hace la transición). Ya no hay
 *     roles fijos de firma (reemplaza
 *     `SIGNER_ROLE_CODES` de la 021, T042 H9): el permiso decide, y cada
 *     organización lo reasigna. `issue` = puede firmar alguna casilla.
 *   - `enable`/`retain`/`requestCorrection`: el Subgestor,
 *     `certificates.manage`, rol ADMINISTRADOR, OPERACIONES o LOGÍSTICA
 *     (R10), emitido no revocado por habilitar o retenido.
 *   - `answerCorrection`: gestor emisor con los roles de `issue`
 *     (Clarification 29), con la corrección pedida.
 *   - `revoke`: `certificates.revoke` y un rol de ISSUED -> REVOKED, y ser
 *     ADMINISTRADOR del gestor emisor o ADMINISTRADOR de EcoLink; emitido y
 *     no revocado (spec 029: sin vencimiento, ya no aplica la Clarification 27).
 *   - `download`: quien ve un emitido; un borrador responde 404.
 * Los `may…IgnoringState()` dicen todo salvo el estado, para responder 422
 * (`NOT_DRAFT`, `INVALID_DELIVERY_STATE`, `NOT_ISSUED`) y no 403
 * a quien sí podría con el certificado en otro estado.
 */
class CertificatePolicy
{
    public const READ_PERMISSION = 'certificates.read';

    public const MANAGE_PERMISSION = 'certificates.manage';

    public const REVOKE_PERMISSION = 'certificates.revoke';

    /** Clarification 29: rol del gestor que prepara el borrador sin firmarlo. */
    public const DRAFT_PREPARER_ROLE_CODE = 'LOGÍSTICA';

    /**
     * Spec 029 (FR-001, Clarification 1): permiso de cada casilla de firma.
     *
     * @var array<string, string>
     */
    public const SLOT_PERMISSIONS = [
        CertificateSignature::OPERATIONS => 'certificates.sign_operations',
        CertificateSignature::PLANT_DIRECTION => 'certificates.sign_plant_direction',
        CertificateSignature::LOGISTICS => 'certificates.sign_logistics',
    ];

    /**
     * Clarification 29 (FR-005): los ÚNICOS roles del gestor emisor que editan
     * el borrador. Independiente del motor y de las casillas de firma (spec
     * 029: quien firma lo decide el permiso de la casilla).
     */
    public const EDITOR_ROLE_CODES = ['ADMINISTRADOR', 'OPERACIONES', 'TECNICO_AMBIENTAL', self::DRAFT_PREPARER_ROLE_CODE];

    /** Research R10: roles del Subgestor que habilitan, retienen y piden corrección. */
    public const DELIVERY_ROLE_CODES = ['ADMINISTRADOR', 'OPERACIONES', 'LOGÍSTICA'];

    /** Estados de entrega sobre los que actúa el Subgestor (FR-014). */
    private const DELIVERABLE_STATUSES = [Certificate::DELIVERY_PENDING_ENABLEMENT, Certificate::DELIVERY_RETAINED];

    public function view(User $actor, Certificate $certificate): bool
    {
        return self::isVisibleTo($actor, $certificate);
    }

    /** FR-005: guardar fechas y método del borrador. */
    public function edit(User $actor, Certificate $certificate): Response
    {
        return self::decide($actor, $certificate, $certificate->isDraft() && self::mayEditIgnoringState($actor, $certificate));
    }

    /** FR-007; spec 029: puede firmar alguna casilla del borrador. */
    public function issue(User $actor, Certificate $certificate): Response
    {
        return self::decide($actor, $certificate, $certificate->isDraft() && self::mayIssueIgnoringState($actor, $certificate));
    }

    /** Spec 029 (FR-002, FR-003): firmar la casilla `$slot` del borrador. */
    public function signSlot(User $actor, Certificate $certificate, string $slot): Response
    {
        return self::decide($actor, $certificate, $certificate->isDraft() && self::maySignSlotIgnoringState($actor, $certificate, $slot));
    }

    /** FR-014: habilitar para el generador. */
    public function enable(User $actor, Certificate $certificate): Response
    {
        return self::decide($actor, $certificate, self::isDeliverable($certificate) && self::mayDeliverIgnoringState($actor, $certificate));
    }

    /**
     * FR-014: retener con nota. Solo desde PENDING_ENABLEMENT (como
     * `CertificateDeliveryService`): uno ya retenido no se vuelve a retener.
     */
    public function retain(User $actor, Certificate $certificate): Response
    {
        $allowed = self::isDeliverable($certificate)
            && $certificate->delivery_status === Certificate::DELIVERY_PENDING_ENABLEMENT
            && self::mayDeliverIgnoringState($actor, $certificate);

        return self::decide($actor, $certificate, $allowed);
    }

    /** FR-014: pedir corrección al gestor. */
    public function requestCorrection(User $actor, Certificate $certificate): Response
    {
        return $this->enable($actor, $certificate);
    }

    /** FR-015, Clarification 26: el gestor responde la corrección sin revocar. */
    public function answerCorrection(User $actor, Certificate $certificate): Response
    {
        $allowed = $certificate->isIssued()
            && ! $certificate->isRevoked()
            && $certificate->delivery_status === Certificate::DELIVERY_CORRECTION_REQUESTED
            && self::mayAnswerCorrectionIgnoringState($actor, $certificate);

        return self::decide($actor, $certificate, $allowed);
    }

    /** FR-020, D-CER-04, Clarification 27. */
    public function revoke(User $actor, Certificate $certificate): Response
    {
        $allowed = $certificate->isIssued()
            && ! $certificate->isRevoked()
            && self::mayRevokeIgnoringState($actor, $certificate);

        return self::decide($actor, $certificate, $allowed);
    }

    /** FR-019: descargar el PDF de un emitido visible. */
    public function download(User $actor, Certificate $certificate): Response
    {
        if (! $certificate->isIssued() || ! self::isPerspectiveOf($actor, $certificate)) {
            return Response::denyAsNotFound(Certificate::NOT_FOUND_MESSAGE);
        }

        return $actor->hasPermission(self::READ_PERMISSION) ? Response::allow() : Response::deny('No puede descargar este certificado.');
    }

    /**
     * Todo lo de `edit` salvo el estado (422 `NOT_DRAFT`); Clarification 29:
     * uno de {@see self::EDITOR_ROLE_CODES}, sin consultar el motor.
     */
    public static function mayEditIgnoringState(User $actor, Certificate $certificate): bool
    {
        return self::isActiveMemberOf($actor, $certificate->gestor_organization_id)
            && $actor->hasPermission(self::MANAGE_PERMISSION)
            && self::hasAnyRole($actor, self::EDITOR_ROLE_CODES);
    }

    /** Todo lo de `issue` salvo el estado (422 `NOT_DRAFT`): alguna casilla. */
    public static function mayIssueIgnoringState(User $actor, Certificate $certificate): bool
    {
        foreach (array_keys(self::SLOT_PERMISSIONS) as $slot) {
            if (self::maySignSlotIgnoringState($actor, $certificate, $slot)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Spec 029: todo lo de `signSlot` salvo el estado: gestor emisor activo y
     * el permiso de la casilla (Clarification 11: sin roles del motor).
     */
    public static function maySignSlotIgnoringState(User $actor, Certificate $certificate, string $slot): bool
    {
        return isset(self::SLOT_PERMISSIONS[$slot])
            && self::isActiveMemberOf($actor, $certificate->gestor_organization_id)
            && $actor->hasPermission(self::SLOT_PERMISSIONS[$slot]);
    }

    /** @param  list<string>  $roleCodes */
    private static function hasAnyRole(User $actor, array $roleCodes): bool
    {
        foreach ($roleCodes as $roleCode) {
            if ($actor->hasRole($roleCode)) {
                return true;
            }
        }

        return false;
    }

    /** Todo lo de `enable`/`retain`/`requestCorrection` salvo el estado (422 `INVALID_DELIVERY_STATE`). */
    public static function mayDeliverIgnoringState(User $actor, Certificate $certificate): bool
    {
        return $certificate->hasSubgestor()
            && self::isActiveMemberOf($actor, $certificate->subgestor_organization_id)
            && $actor->hasPermission(self::MANAGE_PERMISSION)
            && self::hasAnyRole($actor, self::DELIVERY_ROLE_CODES);
    }

    /**
     * Todo lo de `answerCorrection` salvo el estado (422
     * `INVALID_DELIVERY_STATE`). Spec 029 (Clarification 12): el gestor emisor
     * activo con alguno de los tres permisos de firma ("quien pueda firmar");
     * sin `certificates.manage` ni roles del motor.
     */
    public static function mayAnswerCorrectionIgnoringState(User $actor, Certificate $certificate): bool
    {
        return self::mayIssueIgnoringState($actor, $certificate);
    }

    /** Todo lo de `revoke` salvo el estado (422 `NOT_ISSUED`). Spec 029: sin vencimiento. */
    public static function mayRevokeIgnoringState(User $actor, Certificate $certificate): bool
    {
        if (! $actor->hasPermission(self::REVOKE_PERMISSION) || ! CertificateWorkflowService::actorMayRevoke($actor)) {
            return false;
        }

        // D-CER-04: el ADMINISTRADOR de EcoLink revoca cualquiera. El motor deja
        // pasar a todo el staff; aquí se exige el rol.
        if ($actor->isPlatformStaff()) {
            return $actor->hasRole('ADMINISTRADOR');
        }

        return self::isActiveMemberOf($actor, $certificate->gestor_organization_id);
    }

    /** Contracts §1 y §2: perspectivas de un actor sobre un certificado. */
    public const PERSPECTIVE_GESTOR = 'GESTOR';

    public const PERSPECTIVE_SUBGESTOR = 'SUBGESTOR';

    public const PERSPECTIVE_GENERATOR = 'GENERATOR';

    public const PERSPECTIVE_PARENT = 'PARENT';

    public const PERSPECTIVE_STAFF = 'STAFF';

    /**
     * Contracts §1/§2 (Clarification 28): desde dónde ve el actor este
     * certificado, en orden de prioridad (staff, gestor emisor, Subgestor,
     * generador, matriz); null si no lo ve por ninguna.
     */
    public static function perspectiveOf(User $actor, Certificate $certificate): ?string
    {
        if (! self::isPerspectiveOf($actor, $certificate)) {
            return null;
        }

        $organizationId = $actor->tenant_organization_id;

        return match (true) {
            $actor->isPlatformStaff() => self::PERSPECTIVE_STAFF,
            $certificate->gestor_organization_id === $organizationId => self::PERSPECTIVE_GESTOR,
            $certificate->subgestor_organization_id === $organizationId => self::PERSPECTIVE_SUBGESTOR,
            $certificate->generator_organization_id === $organizationId => self::PERSPECTIVE_GENERATOR,
            default => self::PERSPECTIVE_PARENT,
        };
    }

    /**
     * Clarification 28: las notas de retención/corrección y el motivo de
     * revocación solo los ven el gestor emisor, el Subgestor y el staff.
     */
    public static function seesDeliveryNotes(?string $perspective): bool
    {
        return in_array($perspective, [self::PERSPECTIVE_GESTOR, self::PERSPECTIVE_SUBGESTOR, self::PERSPECTIVE_STAFF], true);
    }

    /**
     * Research R10: espejo en memoria de {@see self::applyVisibility()};
     * `CertificatePolicyTest` cruza los dos.
     */
    public static function isVisibleTo(User $actor, Certificate $certificate): bool
    {
        return $actor->hasPermission(self::READ_PERMISSION) && self::isPerspectiveOf($actor, $certificate);
    }

    /**
     * Si el actor tiene alguna perspectiva sobre el certificado, sin mirar el
     * permiso: decide entre el 403 y el 404 idéntico.
     */
    public static function isPerspectiveOf(User $actor, Certificate $certificate): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        $organizationId = $actor->tenant_organization_id;

        if ($organizationId === null) {
            return false;
        }

        if ($certificate->gestor_organization_id === $organizationId) {
            return true;
        }

        if (! $certificate->isIssued()) {
            return false;
        }

        if ($certificate->subgestor_organization_id === $organizationId) {
            return true;
        }

        if ($certificate->made_available_at === null) {
            return false;
        }

        return $certificate->generator_organization_id === $organizationId
            || $certificate->generatorOrganization?->parent_organization_id === $organizationId;
    }

    /**
     * Research R10: definición ÚNICA, del lado SQL, de quién ve un
     * certificado. Sin `certificates.read` o sin organización, nada; el staff
     * con el permiso, todo; los demás, por perspectiva.
     *
     * @param  Builder<covariant \Illuminate\Database\Eloquent\Model>  $query  sobre `certificates`
     */
    public static function applyVisibility(Builder $query, User $actor): void
    {
        if (! $actor->hasPermission(self::READ_PERMISSION)) {
            $query->whereRaw('1 = 0');

            return;
        }

        if ($actor->isPlatformStaff()) {
            return;
        }

        $organizationId = $actor->tenant_organization_id;

        if ($organizationId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $table = $query->getModel()->getTable();

        $query->where(fn (Builder $visible) => $visible
            ->where("{$table}.gestor_organization_id", $organizationId)
            ->orWhere(fn (Builder $subgestor) => $subgestor
                ->where("{$table}.subgestor_organization_id", $organizationId)
                ->whereNotNull("{$table}.issued_at"))
            ->orWhere(fn (Builder $generator) => $generator
                ->whereNotNull("{$table}.issued_at")
                ->whereNotNull("{$table}.made_available_at")
                ->where(fn (Builder $owner) => $owner
                    ->where("{$table}.generator_organization_id", $organizationId)
                    // RN-188: hijas directas de la organización del actor.
                    ->orWhereIn("{$table}.generator_organization_id", fn ($children) => $children
                        ->select('id')
                        ->from('organizations')
                        ->where('parent_organization_id', $organizationId)))));
    }

    private static function isDeliverable(Certificate $certificate): bool
    {
        return $certificate->isIssued()
            && ! $certificate->isRevoked()
            && in_array($certificate->delivery_status, self::DELIVERABLE_STATUSES, true);
    }

    /** 404 idéntico a quien no tiene perspectiva; 403 a quien la tiene y no puede. */
    private static function decide(User $actor, Certificate $certificate, bool $allowed): Response
    {
        if (! self::isPerspectiveOf($actor, $certificate)) {
            return Response::denyAsNotFound(Certificate::NOT_FOUND_MESSAGE);
        }

        return $allowed ? Response::allow() : Response::deny('No puede realizar esta acción sobre el certificado.');
    }

    /** Miembro de la organización, que está activa; nunca staff. */
    private static function isActiveMemberOf(User $actor, ?int $organizationId): bool
    {
        return ! $actor->isPlatformStaff()
            && $organizationId !== null
            && $actor->tenant_organization_id === $organizationId
            && $actor->tenantOrganization?->is_active === true;
    }
}
