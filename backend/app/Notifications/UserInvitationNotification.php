<?php

namespace App\Notifications;

use App\Notifications\Contracts\MasksMailHistory;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Carbon;

/**
 * Mecanismo de invitación de usuarios (reemplaza el registro público
 * eliminado -- CU-006.1 modificado): correo con el enlace de activación.
 * Mismo criterio que PasswordRecoveryCodeNotification: `ShouldQueue`, un
 * solo canal `mail`, el token en TEXTO PLANO solo viaja aquí (en BD se
 * persiste hasheado, ver UserInvitation::issueFor()).
 *
 * Spec 001 (research R4, R10.4, FR-026): el job va CIFRADO en la cola
 * (`ShouldBeEncrypted`), para que el enlace no quede legible en `jobs` ni en
 * `failed_jobs` (que se purgan a las 168 h, ver routes/console.php), y se
 * encola solo DESPUÉS del commit (`afterCommit()`): si la transacción que
 * emitió la invitación se revierte (p. ej. un grupo de la carga masiva), el
 * correo nunca sale.
 */
class UserInvitationNotification extends Notification implements MasksMailHistory, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    /**
     * Spec 014 (T061a, M9): el vencimiento se muestra en hora de Bogotá; el
     * instante guardado (UTC) no cambia.
     */
    private const DISPLAY_TIMEZONE = 'America/Bogota';

    /**
     * Spec 001 (research R10.10, aclaración 3, FR-022): `$generatorContext`
     * solo lo pasa la carga masiva de Generadores. Si viene, el correo dice a
     * qué empresa da acceso, quién la registró y qué hacer si no la reconoce;
     * si no, la invitación es la de siempre.
     *
     * @param  array{generator_legal_name: string, generator_tax_id: string, registered_by: string}|null  $generatorContext
     */
    public function __construct(
        private readonly string $token,
        private readonly Carbon $expiresAt,
        private readonly ?array $generatorContext = null,
    ) {
        $this->afterCommit();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $url = rtrim((string) config('app.frontend_url'), '/')."/accept-invitation?token={$this->token}";

        $mail = (new MailMessage)
            ->subject('Has sido invitado a '.config('app.name'))
            ->greeting('Hola,')
            ->line('Un administrador te ha invitado a crear tu cuenta en '.config('app.name').'.');

        if ($this->generatorContext !== null) {
            // La razón social, el NIT y la organización vienen de un archivo
            // de otra organización: van escapados (MailBlock), nunca como
            // Markdown.
            $mail->line(MailBlock::paragraph(sprintf(
                'Esta invitación te da acceso como administrador de %s (NIT %s), registrada en EcoLink por %s.',
                $this->generatorContext['generator_legal_name'],
                $this->generatorContext['generator_tax_id'],
                $this->generatorContext['registered_by'],
            )))
                ->line(MailBlock::note('Si no reconoces esta empresa, no aceptes la invitación y avisa a soporte.'));
        }

        return $mail
            ->action('Activar mi cuenta', $url)
            ->line(MailBlock::note('Este enlace vence el '.$this->expiresAt->copy()->timezone(self::DISPLAY_TIMEZONE)->format('d/m/Y H:i').'.'))
            ->line('Si no esperabas esta invitación, puedes ignorar este mensaje.');
    }

    /** Spec 024 (FR-003): el token del enlace de activación nunca queda en el historial. */
    public function mailSecrets(): array
    {
        return [$this->token];
    }
}
