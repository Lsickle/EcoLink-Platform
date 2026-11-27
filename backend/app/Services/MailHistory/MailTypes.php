<?php

namespace App\Services\MailHistory;

use App\Models\MailNotification;
use App\Models\NotificationEvent;
use App\Notifications\InvitationRevokedNotification;
use App\Notifications\PasswordRecoveryCodeNotification;
use App\Notifications\PasswordResetConfirmationNotification;
use App\Notifications\UserInvitationNotification;
use Illuminate\Support\Str;

/**
 * Spec 024 (data-model §3, T002): tipos de correo del historial. Los avisos de
 * negocio usan el código de su `notification_events` (el `eventCode` de
 * `toInbox()`); los de cuenta y seguridad, una clave fija por clase.
 */
final class MailTypes
{
    public const OTHER = 'other';

    /** @var array<class-string, string> */
    public const ACCOUNT_BY_CLASS = [
        UserInvitationNotification::class => 'account.user_invitation',
        InvitationRevokedNotification::class => 'account.invitation_revoked',
        PasswordRecoveryCodeNotification::class => 'account.password_recovery_code',
        PasswordResetConfirmationNotification::class => 'account.password_reset_confirmation',
    ];

    /** @var array<string, string> */
    public const ACCOUNT_LABELS = [
        'account.user_invitation' => 'Invitación a la plataforma',
        'account.invitation_revoked' => 'Invitación anulada',
        'account.password_recovery_code' => 'Código de recuperación de contraseña',
        'account.password_reset_confirmation' => 'Confirmación de cambio de contraseña',
        self::OTHER => 'Otro correo',
    ];

    public static function forAccountClass(?string $class): string
    {
        return self::ACCOUNT_BY_CLASS[$class] ?? self::OTHER;
    }

    /** Clave de respaldo de un aviso de negocio sin código: el nombre de la clase. */
    public static function fallbackForClass(?string $class): string
    {
        return $class === null ? self::OTHER : Str::limit(Str::snake(class_basename($class)), 80, '');
    }

    /**
     * Contracts §1 (`meta.mail_types`): los avisos del catálogo y los de cuenta.
     *
     * @return list<array{key: string, label: string, category: string}>
     */
    public static function catalog(): array
    {
        $business = NotificationEvent::query()->orderBy('name')->get(['code', 'name'])
            ->map(fn (NotificationEvent $event) => ['key' => $event->code, 'label' => $event->name, 'category' => MailNotification::CATEGORY_BUSINESS]);

        $account = collect(self::ACCOUNT_LABELS)
            ->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'category' => MailNotification::CATEGORY_ACCOUNT])
            ->values();

        return $business->concat($account)->values()->all();
    }

    /** Nombre legible del tipo: el del aviso del catálogo o el de cuenta y seguridad. */
    public static function label(string $mailType): string
    {
        $eventNames = once(fn () => NotificationEvent::query()->pluck('name', 'code')->all());

        return $eventNames[$mailType] ?? self::ACCOUNT_LABELS[$mailType] ?? $mailType;
    }
}
