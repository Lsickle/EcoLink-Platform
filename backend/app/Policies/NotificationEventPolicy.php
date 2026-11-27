<?php

namespace App\Policies;

use App\Models\NotificationEvent;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Spec 023 (research R8; FR-016, Clarification 1 y 9): administración de la
 * bandeja de notificaciones, solo para el staff de EcoLink con los permisos
 * propios. El rol ADMINISTRADOR (que los tiene) también existe en las
 * organizaciones cliente, así que el permiso solo no basta: se exige además
 * `isPlatformStaff()`, como en los catálogos globales.
 *
 * Todo rechazo es `denyAsNotFound()` con el mismo mensaje que un aviso
 * inexistente: para cualquier otro actor la pantalla "no existe".
 */
class NotificationEventPolicy
{
    public const READ_PERMISSION = 'notifications.templates.read';

    public const MANAGE_PERMISSION = 'notifications.templates.manage';

    public function viewAny(User $actor): Response
    {
        return self::decide($actor, self::READ_PERMISSION);
    }

    public function view(User $actor, NotificationEvent $event): Response
    {
        return self::decide($actor, self::READ_PERMISSION);
    }

    public function manage(User $actor, NotificationEvent $event): Response
    {
        return self::decide($actor, self::MANAGE_PERMISSION);
    }

    private static function decide(User $actor, string $permission): Response
    {
        return $actor->isPlatformStaff() && $actor->hasPermission($permission)
            ? Response::allow()
            : Response::denyAsNotFound(NotificationEvent::NOT_FOUND_MESSAGE);
    }
}
