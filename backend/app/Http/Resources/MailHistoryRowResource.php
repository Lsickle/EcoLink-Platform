<?php

namespace App\Http\Resources;

use App\Models\MailNotification;
use App\Services\MailHistory\MailTypes;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 024 (contracts §1; FR-007): fila del historial de correos.
 *
 * @mixin MailNotification
 */
class MailHistoryRowResource extends JsonResource
{
    /** @var list<string> */
    public const RELATIONS = ['event:id,code,name', 'recipientUser:id,username,person_id', 'recipientUser.person:id,full_name', 'organization:id,legal_name'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $user = $this->recipientUser;

        return [
            'uuid' => $this->uuid,
            'created_at' => $this->created_at?->toIso8601String(),
            'status' => $this->status,
            'category' => $this->category,
            'mail_type' => $this->mail_type,
            'mail_type_label' => $this->event?->name ?? MailTypes::label($this->mail_type),
            'recipient_email' => $this->recipient_email,
            'recipient_user' => $user === null ? null : ['name' => $user->person?->full_name ?? $user->username],
            'organization' => $this->organization === null ? null : ['id' => $this->organization->id, 'name' => $this->organization->legal_name],
            'subject' => $this->subject,
            'attempts' => $this->attempts,
            'is_resend' => $this->parent_notification_id !== null,
        ];
    }
}
