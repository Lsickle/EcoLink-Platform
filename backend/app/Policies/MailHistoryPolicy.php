<?php

namespace App\Policies;

use App\Models\MailNotification;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Spec 024 (research R7; FR-013, RN-NOT-129/158/165/172, Clarification 4):
 * historial de correos solo para el staff de EcoLink con los permisos
 * propios. El rol ADMINISTRADOR (que los tiene) también existe en las
 * organizaciones cliente, así que el permiso solo no basta: se exige además
 * `isPlatformStaff()`, como en `NotificationEventPolicy` (spec 023).
 *
 * Todo rechazo es `denyAsNotFound()` con el mismo mensaje que un correo
 * inexistente: para cualquier otro actor la pantalla "no existe".
 */
class MailHistoryPolicy
{
    public const READ_PERMISSION = 'notifications.history.read';

    public const RESEND_PERMISSION = 'notifications.history.resend';

    public const EXPORT_PERMISSION = 'notifications.history.export';

    public function viewAny(User $actor): Response
    {
        return self::decide($actor, self::READ_PERMISSION);
    }

    public function view(User $actor, MailNotification $mail): Response
    {
        return self::decide($actor, self::READ_PERMISSION);
    }

    /** El permiso de reenviar exige también el de consultar. */
    public function resend(User $actor, MailNotification $mail): Response
    {
        return self::decide($actor, self::READ_PERMISSION, self::RESEND_PERMISSION);
    }

    public function export(User $actor): Response
    {
        return self::decide($actor, self::READ_PERMISSION, self::EXPORT_PERMISSION);
    }

    private static function decide(User $actor, string ...$permissions): Response
    {
        $allowed = $actor->isPlatformStaff()
            && collect($permissions)->every(fn (string $permission) => $actor->hasPermission($permission));

        return $allowed ? Response::allow() : Response::denyAsNotFound(MailNotification::NOT_FOUND_MESSAGE);
    }
}
