<?php

namespace App\Policies;

use App\Models\GeneratorBulkImport;
use App\Models\User;

/**
 * Spec 001 (FR-008, FR-023, research R7, R10.3): cargas masivas de
 * Generadores en segundo plano.
 *
 * `view()` decide la visibilidad: si no la ve, el controller responde el
 * mismo 404 que a un uuid inexistente (`GeneratorBulkImport::findVisibleOrFail()`).
 * Las demás reglas deciden el 403 sobre una carga visible.
 */
class GeneratorBulkImportPolicy
{
    /**
     * Permiso de gestión de usuarios con el que `UserPolicy::update()`
     * autoriza editar un usuario (incluido su correo).
     */
    public const MANAGE_USERS_PERMISSION = 'users.update';

    /**
     * FR-023 (aclaración 4): staff de EcoLink, o un usuario de la
     * organización que ejecutó la carga con permiso de gestión de usuarios.
     *
     * El administrador invitado vive en el tenant del Generador (R10.1), no
     * en el del actor: por eso no se delega en `UserPolicy::update()`, que
     * exige el mismo tenant. La frontera es la carga: solo los administradores
     * creados por ESA carga, y solo mientras sigan pendientes (lo comprueba el
     * controller).
     */
    public function correctInvitedEmail(User $actor, GeneratorBulkImport $bulkImport): bool
    {
        if ($actor->isPlatformStaff()) {
            return true;
        }

        return $actor->tenant_organization_id === $bulkImport->acting_organization_id
            && $actor->hasPermission(self::MANAGE_USERS_PERMISSION);
    }

    /**
     * FR-008 (aclaración 6, research R7): ven el historial y el resultado
     * quien subió la carga, los usuarios de la organización que la ejecutó con
     * permiso de gestión de usuarios, y el staff. No exige los permisos de
     * vínculo: son datos que el propio usuario subió (R7).
     */
    public function view(User $actor, GeneratorBulkImport $bulkImport): bool
    {
        if ($actor->isPlatformStaff() || $actor->id === $bulkImport->created_by) {
            return true;
        }

        return $actor->tenant_organization_id !== null
            && $actor->tenant_organization_id === $bulkImport->acting_organization_id
            && $actor->hasPermission(self::MANAGE_USERS_PERMISSION);
    }
}
