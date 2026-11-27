<?php

namespace App\Notifications;

use App\Notifications\Contracts\MasksMailHistory;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * CU-009.1: correo con el código OTP de 6 dígitos para recuperar
 * contraseña. El código llega en texto plano solo aquí (por correo) -- en
 * BD se persiste hasheado (ver PasswordRecoveryController::forgot()).
 *
 * Hallazgo Media (especialista-seguridad, 2026-07-13, revisión de
 * PasswordRecoveryController): `ShouldQueue` saca el envío (y el coste de
 * red/SMTP que implica) del ciclo de vida de la request HTTP -- parte de la
 * mitigación del canal lateral por tiempo entre la rama "correo existe" y
 * "correo no existe" de forgot() (ver aviso en el controller sobre por qué
 * esto NO cierra el hallazgo por completo con QUEUE_CONNECTION=database).
 *
 * Spec 024 (decisión del usuario, revisión de seguridad 2026-11-26):
 * `ShouldBeEncrypted` -- el código viaja cifrado en la tabla `jobs`, igual
 * que el token de `UserInvitationNotification`.
 */
class PasswordRecoveryCodeNotification extends Notification implements MasksMailHistory, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $code,
        private readonly int $expirationMinutes,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Código de verificación para recuperar tu contraseña')
            ->greeting('Hola,')
            ->line('Recibimos una solicitud para restablecer la contraseña de tu cuenta en '.config('app.name').'.')
            ->line('Ingresa este código de verificación en la pantalla de recuperación:')
            ->line(MailBlock::code($this->code, 'Código de verificación'))
            ->line(MailBlock::note("Este código vence en {$this->expirationMinutes} minutos. No lo compartas con nadie."))
            ->line('Si no solicitaste este cambio, puedes ignorar este mensaje -- tu contraseña seguirá siendo la misma.');
    }

    /** Spec 024 (FR-003): el código de verificación nunca queda en el historial. */
    public function mailSecrets(): array
    {
        return [$this->code];
    }
}
