<?php

namespace App\Policies;

use App\Models\Branch;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Spec 027 (research R7; FR-022; SC-006): quién ve y quién opera el
 * inventario de almacenamiento de una sede. Misma visibilidad que el diseño
 * de la spec 026 ({@see StorageLayoutPolicy}): sede de gestor o subgestor,
 * actor de la organización dueña o staff; si no, el 404 idéntico.
 *
 *   - Ver exige `storage_areas.read` (ADMINISTRADOR, OPERACIONES,
 *     TECNICO_AMBIENTAL y el staff).
 *   - Operar (ubicar, trasladar, tratar, entregar, mermar) exige
 *     `storage_inventory.operate` (ADMINISTRADOR y OPERACIONES) y ser de la
 *     organización dueña: el staff de EcoLink solo lee (403), aunque su rol
 *     tenga el permiso.
 *
 * Una sede inactiva no se bloquea aquí: en ella solo hay salidas
 * (Clarification 21, en `StorageInventoryService`).
 */
class StorageInventoryPolicy
{
    public const READ_PERMISSION = StorageLayoutPolicy::READ_PERMISSION;

    public const OPERATE_PERMISSION = 'storage_inventory.operate';

    public const NOT_FOUND_MESSAGE = StorageLayoutPolicy::NOT_FOUND_MESSAGE;

    public static function view(User $actor, Branch $branch): Response
    {
        return StorageLayoutPolicy::view($actor, $branch);
    }

    public static function operate(User $actor, Branch $branch): Response
    {
        $view = StorageLayoutPolicy::view($actor, $branch);

        // Revisión B7: sin poder ver, la misma negación (404 o 403).
        if ($view->denied()) {
            return $view;
        }

        if (! $actor->hasPermission(self::OPERATE_PERMISSION) || $actor->isPlatformStaff()) {
            return Response::deny('Solo puede consultar el inventario de almacenamiento de esta sede.');
        }

        return Response::allow();
    }
}
