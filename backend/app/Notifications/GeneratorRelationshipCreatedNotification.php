<?php

namespace App\Notifications;

use App\Models\Organization;
use App\Notifications\Concerns\EscapesMarkdown;
use App\Notifications\Support\MailBlock;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Hallazgo de `especialista-seguridad`, 2026-08-12: hoy un Gestor/Subgestor
 * puede vincularse a un Generador (`GeneratorGestorRelationship`/
 * `GeneratorSubgestorRelationship`) de forma unilateral -- sin aviso. Este
 * vínculo es la llave que da acceso de lectura a los residuos declarados del
 * Generador (ver `Waste::isForwardableByGestor()`/`isForwardableBySubgestor()`).
 * Decisión confirmada por el usuario: se le da VISIBILIDAD al Generador
 * (este correo), NO control -- no se le da capacidad de revocar el vínculo.
 * Mismo criterio `ShouldQueue` + un solo canal `mail` que
 * `UserInvitationNotification`.
 *
 * Hallazgo del /code-review de la spec 001 (2026-11-21): se encola solo
 * DESPUÉS del commit (`afterCommit()`). Con una cola real (Redis, SQS) un
 * grupo de la carga masiva que se revierte mandaba igual el aviso de un
 * vínculo que nunca quedó. Vale para su único punto de envío,
 * `createOrReactivate()` de los dos controllers de relaciones (usado por
 * `store()` y por la carga masiva): fuera de una transacción se encola en el
 * acto, como antes.
 */
class GeneratorRelationshipCreatedNotification extends Notification implements ShouldQueue
{
    // Revisión de seguridad T031 (B3): nombres escritos por otra organización.
    use EscapesMarkdown, Queueable;

    public function __construct(
        private readonly Organization $linkingOrganization,
        private readonly string $linkingRoleLabel,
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
            ->subject('Nuevo vínculo comercial en '.config('app.name').": {$this->linkingOrganization->legal_name}")
            ->greeting('Hola,')
            ->line('La organización "'.$this->escapeMarkdown($this->linkingOrganization->legal_name)."\" se registró como su {$this->linkingRoleLabel} en ".config('app.name').'.')
            ->line(MailBlock::details([
                'Organización' => $this->linkingOrganization->legal_name,
                'Se vinculó como' => $this->linkingRoleLabel,
            ], 'Nuevo vínculo'))
            ->line('Esto le da acceso de lectura a los residuos que su organización declare, para evaluarlos u ofrecer tratamiento sobre ellos según corresponda.')
            ->line(MailBlock::note('Si no reconoce esta relación comercial, contacte a soporte de '.config('app.name').'.'));
    }
}
