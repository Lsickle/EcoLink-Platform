<?php

namespace App\Policies;

use App\Models\User;
use App\Models\WasteBulkImport;

/**
 * Spec 018 (FR-010, aclaración 1, research R4): cargas masivas de Residuos en
 * segundo plano.
 *
 * `view()` decide la visibilidad: si no la ve, el controller responde el
 * mismo 404 que a un uuid inexistente (`WasteBulkImport::findVisibleOrFail()`).
 */
class WasteBulkImportPolicy
{
    /**
     * Permiso de declarar residuos (`WastePolicy::create()`): define quién de
     * cada organización ve las cargas (R4). En la spec 001 era `users.update`
     * porque allí la acción derivada era corregir correos.
     */
    public const DECLARE_WASTES_PERMISSION = 'wastes.create';

    /**
     * Aclaración 1: ven el historial y el resultado quien subió la carga, los
     * usuarios con `wastes.create` de la organización que la subió o de la
     * dueña de los residuos (aunque la haya subido otra), y el staff. Quien
     * la subió la sigue viendo aunque pierda el permiso (edge case de la spec).
     */
    public function view(User $actor, WasteBulkImport $bulkImport): bool
    {
        if ($actor->isPlatformStaff() || $actor->id === $bulkImport->created_by) {
            return true;
        }

        return $actor->tenant_organization_id !== null
            && in_array($actor->tenant_organization_id, [$bulkImport->uploader_organization_id, $bulkImport->acting_organization_id], true)
            && $actor->hasPermission(self::DECLARE_WASTES_PERMISSION);
    }
}
