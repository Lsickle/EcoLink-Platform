<?php

namespace App\Http\Resources;

use App\Models\InboxNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 022 (contracts §1–§3): una notificación de la bandeja. Solo lo ya
 * renderizado al crearla; nada del elemento enlazado (R5). Cargar con
 * `event:id,code,category`.
 *
 * @mixin InboxNotification
 */
class InboxNotificationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'event' => $this->event?->code,
            'category' => $this->event?->category,
            'title' => $this->title,
            'body' => $this->body,
            'href' => $this->href,
            // Spec 023 (contracts §8, R7): notificación de prueba del administrador.
            'is_test' => (bool) $this->is_test,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'read_at' => $this->read_at?->toIso8601ZuluString(),
            'archived_at' => $this->archived_at?->toIso8601ZuluString(),
        ];
    }
}
