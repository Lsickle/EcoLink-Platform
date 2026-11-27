<?php

namespace App\Http\Resources;

use App\Models\NotificationTemplateVersion;
use App\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * Spec 023 (contracts §6, FR-013): una versión del aviso. `changed_fields`
 * se calcula contra la versión anterior (vacío en la primera). Construir con
 * `NotificationTemplateVersionResource::list()`.
 *
 * @mixin NotificationTemplateVersion
 */
class NotificationTemplateVersionResource extends JsonResource
{
    private const COMPARED = ['title', 'body', 'is_active', 'criticality', 'role_ids'];

    /** @var Collection<int, Role> */
    public Collection $rolesById;

    public ?NotificationTemplateVersion $previous = null;

    /**
     * @param  Collection<int, NotificationTemplateVersion>  $versions  cargadas con `createdBy.person`
     * @return list<array<string, mixed>>
     */
    public static function list(Collection $versions, Request $request): array
    {
        $ordered = $versions->sortBy('version')->values();
        $rolesById = Role::withTrashed()->whereIn('id', $ordered->flatMap(fn (NotificationTemplateVersion $version) => $version->role_ids ?? [])->unique()->all())->get(['id', 'code', 'name'])->keyBy('id');

        return $ordered->map(function (NotificationTemplateVersion $version, int $index) use ($ordered, $rolesById, $request) {
            $resource = new self($version);
            $resource->rolesById = $rolesById;
            $resource->previous = $index > 0 ? $ordered[$index - 1] : null;

            return $resource->resolve($request);
        })->reverse()->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $roleIds = $this->role_ids ?? [];
        $user = $this->createdBy;

        return [
            'version' => $this->version,
            'reason' => $this->reason,
            'title' => $this->title,
            'body' => $this->body,
            'is_active' => (bool) $this->is_active,
            'criticality' => $this->criticality,
            'roles' => collect($roleIds)->map(fn (int $id) => $this->rolesById->get($id))->filter()
                ->map(fn (Role $role) => ['id' => $role->id, 'code' => $role->code, 'name' => $role->name])->values()->all(),
            'changed_fields' => $this->previous === null ? [] : array_values(array_filter(
                self::COMPARED,
                fn (string $field) => $this->comparable($this->resource, $field) !== $this->comparable($this->previous, $field),
            )),
            'restored_from_version' => $this->restored_from_version,
            'created_by' => $user === null ? null : ['name' => $user->person?->full_name ?? $user->username],
            'created_at' => $this->created_at?->toIso8601ZuluString(),
        ];
    }

    private function comparable(NotificationTemplateVersion $version, string $field): mixed
    {
        if ($field !== 'role_ids') {
            return $version->{$field};
        }

        $ids = array_map('intval', $version->role_ids ?? []);
        sort($ids);

        return $ids;
    }
}
