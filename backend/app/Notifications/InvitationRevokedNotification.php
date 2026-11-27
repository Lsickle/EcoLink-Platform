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
 * Spec 001 (FR-023, aclaración 7 de la sesión 2026-11-20; revisión de
 * seguridad H4): aviso al correo ANTERIOR cuando una corrección desde la carga
 * masiva le redirige la invitación a otro correo. Se envía por
 * `Notification::route('mail', ...)` (no hay un usuario con ese correo).
 *
 * No lleva token ni enlace de activación, y nunca menciona el correo nuevo.
 * Mismo tratamiento de cola que `UserInvitationNotification` (cifrado y solo
 * después del commit). La razón social, el NIT y la organización vienen de un
 * archivo de otra organización: van escapados (`MailBlock`), nunca como
 * Markdown.
 */
class InvitationRevokedNotification extends Notification implements MasksMailHistory, ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly string $generatorLegalName,
        private readonly string $generatorTaxId,
        private readonly string $revokedBy,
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
        return (new MailMessage)
            ->subject('Tu invitación a '.config('app.name').' fue anulada')
            ->greeting('Hola,')
            ->line(MailBlock::paragraph(sprintf(
                'Tu invitación a %s como administrador de %s (NIT %s) fue anulada por %s. Si crees que es un error, avisa a soporte.',
                config('app.name'),
                $this->generatorLegalName,
                $this->generatorTaxId,
                $this->revokedBy,
            )));
    }

    /** Spec 024 (FR-003): no lleva token, enlace ni código. */
    public function mailSecrets(): array
    {
        return [];
    }
}
