<?php

namespace App\Http\Resources;

use App\Models\MailNotification;
use App\Models\MailNotificationDelivery;
use App\Services\MailHistory\MailHistoryRecorder;
use App\Services\MailHistory\MailResender;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 024 (contracts §2; FR-008): detalle de un correo con su cuerpo
 * (enmascarado si es de cuenta), adjuntos (sin `file_id`, que es interno),
 * línea de tiempo (`unconfirmed` = fallo puesto por el cierre de intentos),
 * original, reenvíos y, para el reenvío, la dirección efectiva y el motivo
 * del bloqueo (revisión de seguridad M1).
 *
 * @mixin MailNotification
 */
class MailHistoryDetailResource extends MailHistoryRowResource
{
    /** @var list<string> */
    public const DETAIL_RELATIONS = ['deliveries', 'parent:id,uuid,created_at', 'resends:id,uuid,parent_notification_id,created_at,status'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $actor = $request->user();
        $mail = $this->resource;
        $canResend = Gate::forUser($actor)->allows('resend', $this->resource);
        $blocked = MailResender::evaluate($this->resource, verifyBytes: false);

        return [
            ...parent::toArray($request),
            'text_body' => $this->text_body,
            'html_available' => $this->html_body !== null,
            'attachments' => collect($this->attachments ?? [])->map(fn (array $attachment) => [
                'name' => (string) ($attachment['name'] ?? ''),
                'mime' => (string) ($attachment['mime'] ?? ''),
                'size' => (int) ($attachment['size'] ?? 0),
                'sha256' => (string) ($attachment['sha256'] ?? ''),
            ])->values()->all(),
            'deliveries' => $this->deliveries->sortBy('id')->values()->map(fn (MailNotificationDelivery $delivery) => [
                'event_type' => $delivery->event_type,
                'attempt' => $delivery->attempt,
                'occurred_at' => $delivery->occurred_at?->toIso8601String(),
                'external_message_id' => $delivery->external_message_id,
                'error_message' => $delivery->error_message,
                'unconfirmed' => $delivery->event_type === MailNotificationDelivery::TYPE_FAILED && $delivery->error_message === MailHistoryRecorder::STALE_REASON,
            ])->all(),
            'parent' => $this->parent === null ? null : ['uuid' => $this->parent->uuid, 'created_at' => $this->parent->created_at?->toIso8601String()],
            'resends' => $this->resends->sortBy('id')->values()->map(fn (MailNotification $resend) => [
                'uuid' => $resend->uuid,
                'created_at' => $resend->created_at?->toIso8601String(),
                'status' => $resend->status,
            ])->all(),
            'last_error' => $this->last_error,
            'permissions' => [
                'resend' => $canResend,
                'export' => Gate::forUser($actor)->allows('export', MailNotification::class),
            ],
            'can_resend' => $canResend && $blocked['code'] === null,
            'resend_blocked_reason' => $blocked['code'],
            'resend_blocked_message' => $blocked['message'],
            'resend_address' => $mail->isBusiness() ? $blocked['address'] : null,
        ];
    }
}
