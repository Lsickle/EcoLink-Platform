<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteTreatmentExecution;
use Illuminate\Auth\Access\Response;

/**
 * Spec 025 (research R5; FR-015, FR-017; Clarification 5): quién ve y quién
 * actúa sobre los tratamientos.
 *
 * Perspectivas: el **gestor dueño** — el actor pertenece (no es staff) a
 * la organización del tratamiento (`organization_id`, el gestor del grupo de
 * recepción, el mismo que emite el certificado), que está activa y tiene un
 * rol de negocio activo que trata residuos (`can_treat_waste`, GESTOR). Para
 * cualquier otro usuario (otro gestor, generador, Subgestor o transportador)
 * el contenido responde como inexistente: el 404 idéntico
 * (`denyAsNotFound`). El generador y el Subgestor ven solo el estado por
 * residuo en su solicitud (FR-016), sin pasar por aquí.
 *
 * Staff de EcoLink (decisión del usuario 2026-11-27, como en certificados):
 * **solo lectura** de todos los gestores con `treatments.executions.read`;
 * nunca registra, edita, finaliza, anula ni cierra saldo (403 sobre un
 * tratamiento que ve; 404 al crear o cerrar saldo, donde no opera como
 * gestor).
 *
 * Dentro del gestor: ver exige `treatments.executions.read`; registrar,
 * editar, finalizar y anular, `.manage` (el motor vuelve a validar el rol al
 * transicionar); cerrar saldo, `.close_balance`. Sin el permiso, 403. Los
 * controladores responden 403 sin el permiso del endpoint antes de buscar.
 */
class WasteTreatmentExecutionPolicy
{
    public const READ_PERMISSION = 'treatments.executions.read';

    public const MANAGE_PERMISSION = 'treatments.executions.manage';

    public const CLOSE_BALANCE_PERMISSION = 'treatments.executions.close_balance';

    public function view(User $actor, WasteTreatmentExecution $execution): Response
    {
        if ($actor->isPlatformStaff()) {
            return $actor->hasPermission(self::READ_PERMISSION) ? Response::allow() : Response::deny('No puede consultar tratamientos.');
        }

        return self::decide($actor, $execution, $actor->hasPermission(self::READ_PERMISSION));
    }

    public function manage(User $actor, WasteTreatmentExecution $execution): Response
    {
        if ($actor->isPlatformStaff()) {
            return Response::deny('El personal de EcoLink consulta los tratamientos en solo lectura.');
        }

        return self::decide($actor, $execution, $actor->hasPermission(self::MANAGE_PERMISSION));
    }

    /** Decisión 1 (2026-11-27): el staff con `.read` consulta los tratamientos de todos los gestores. */
    public static function readsAll(User $actor): bool
    {
        return $actor->isPlatformStaff() && $actor->hasPermission(self::READ_PERMISSION);
    }

    /**
     * FR-017: el actor opera como gestor (para pendientes, crear y cerrar
     * saldo, donde no hay un tratamiento que mirar todavía).
     */
    public static function actsAsGestor(User $actor): bool
    {
        return $actor->tenant_organization_id !== null && self::isOwner($actor, $actor->tenant_organization_id);
    }

    /** FR-010: cierra saldos de su organización. */
    public static function mayCloseBalance(User $actor): bool
    {
        return self::actsAsGestor($actor) && $actor->hasPermission(self::CLOSE_BALANCE_PERMISSION);
    }

    /** Miembro de la organización activa que trata residuos; nunca staff. Memo por petición. */
    public static function isOwner(User $actor, int $organizationId): bool
    {
        if ($actor->isPlatformStaff() || $actor->tenant_organization_id !== $organizationId) {
            return false;
        }

        $attributes = request()->attributes;
        $key = "treatment_executions.owner.{$actor->getKey()}.{$organizationId}";

        if (! $attributes->has($key)) {
            $organization = $actor->tenantOrganization;
            $attributes->set($key, $organization !== null && $organization->is_active === true && $organization->hasCapability('can_treat_waste'));
        }

        return $attributes->get($key);
    }

    private static function decide(User $actor, WasteTreatmentExecution $execution, bool $allowed): Response
    {
        if (! self::isOwner($actor, $execution->organization_id)) {
            return Response::denyAsNotFound(WasteTreatmentExecution::NOT_FOUND_MESSAGE);
        }

        return $allowed ? Response::allow() : Response::deny('No puede realizar esta acción sobre el tratamiento.');
    }
}
