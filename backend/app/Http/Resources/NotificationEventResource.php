<?php

namespace App\Http\Resources;

use App\Models\NotificationEvent;
use App\Models\Role;
use App\Services\Notifications\NotificationTemplateService;
use App\Services\Notifications\TemplateRenderer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 023 (contracts §2): configuración de la bandeja de un aviso. Cargar
 * con `template.roles`. `template.invalid_variables` marca un texto vigente
 * que usa variables que el aviso ya no ofrece (edge case: sale con el texto
 * por defecto hasta corregirlo).
 *
 * @mixin NotificationEvent
 */
class NotificationEventResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $template = $this->template;
        $available = NotificationTemplateService::availableRoles();

        return [
            'code' => $this->code,
            'name' => $this->name,
            'category' => $this->category,
            'permission_code' => $this->permission_code,
            'permission_codes' => $this->permissionCodes(),
            'recipient_mode' => $this->recipient_mode,
            'is_active' => (bool) $this->is_active,
            'criticality' => $this->criticality,
            'template' => [
                'title' => $template?->title ?? $this->default_title,
                'body' => $template?->body ?? $this->default_body,
                'version' => $template?->version ?? 1,
                'invalid_variables' => $template === null ? [] : array_values(array_unique([
                    ...TemplateRenderer::validate($template->title, $this->variableNames()),
                    ...TemplateRenderer::validate($template->body, $this->variableNames()),
                ])),
            ],
            'defaults' => ['title' => $this->default_title, 'body' => $this->default_body],
            'variables' => array_map(fn (array $variable) => [
                'name' => $variable['name'],
                'description' => $variable['description'],
                'example' => $variable['example'],
            ], $this->exposed_variables ?? []),
            'roles' => $template === null ? [] : self::selectedRoles($template->roles, $available->pluck('id')->all()),
            'available_roles' => self::roles($available),
            'limits' => ['title' => TemplateRenderer::TITLE_MAX, 'body' => TemplateRenderer::BODY_MAX],
            'permissions' => ['manage' => Gate::forUser($request->user())->allows('manage', $this->resource)],
        ];
    }

    /**
     * Revisión de código 1: cada rol elegido con `is_available` (si sigue
     * entre los elegibles); uno que no, se muestra para poder quitarlo.
     *
     * @param  iterable<int, Role>  $roles
     * @param  list<int>  $availableIds
     * @return list<array{id: int, code: string, name: string, is_available: bool}>
     */
    private static function selectedRoles(iterable $roles, array $availableIds): array
    {
        return array_map(fn (array $role) => [...$role, 'is_available' => in_array($role['id'], $availableIds, true)], self::roles($roles));
    }

    /**
     * @param  iterable<int, Role>  $roles
     * @return list<array{id: int, code: string, name: string}>
     */
    private static function roles(iterable $roles): array
    {
        return collect($roles)->sortBy('name')->map(fn (Role $role) => ['id' => $role->id, 'code' => $role->code, 'name' => $role->name])->values()->all();
    }
}
