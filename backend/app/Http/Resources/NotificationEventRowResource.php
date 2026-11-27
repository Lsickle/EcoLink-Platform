<?php

namespace App\Http\Resources;

use App\Models\NotificationEvent;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 023 (contracts §1, FR-001): una fila de la lista de avisos. Cargar con
 * `template.roles:id,name` y `template.updatedBy.person`. `updated_at` y
 * `updated_by` son del último cambio administrado (null si nadie lo editó).
 *
 * @mixin NotificationEvent
 */
class NotificationEventRowResource extends JsonResource
{
    public const RELATIONS = ['template.roles:id,name', 'template.updatedBy.person'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $template = $this->template;
        $editor = $template?->updatedBy;
        $roles = $template?->roles->sortBy('name')->values() ?? collect();

        return [
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category,
            'is_active' => (bool) $this->is_active,
            'criticality' => $this->criticality,
            'recipient_mode' => $this->recipient_mode,
            'permission_code' => $this->permission_code,
            'role_count' => $roles->count(),
            'roles' => $roles->map(fn (Role $role) => ['id' => $role->id, 'name' => $role->name])->all(),
            'updated_at' => $editor === null ? null : $template->updated_at?->toIso8601ZuluString(),
            'updated_by' => $editor === null ? null : ['name' => $editor->person?->full_name ?? $editor->username],
        ];
    }
}
