<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\AuthorizesNotificationEvent;
use App\Models\NotificationEvent;
use App\Rules\InboxPlainText;
use App\Services\Notifications\TemplateRenderer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Spec 023 (contracts §3; FR-002, FR-003, FR-005, FR-010, FR-015): `PUT
 * notification-events/{code}`. Solo `expected_version` es obligatorio; se
 * envía lo que cambia. Título y cuerpo en texto plano (`InboxPlainText`:
 * UTF-8 válido, sin caracteres de control ni de dirección, sin direcciones
 * web, correos ni dominios), con los límites de la bandeja.
 */
class UpdateNotificationEventRequest extends FormRequest
{
    use AuthorizesNotificationEvent;

    protected function notificationEventAbility(): string
    {
        return 'manage';
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'title' => ['sometimes', 'required', 'string', new InboxPlainText, 'max:'.TemplateRenderer::TITLE_MAX],
            'body' => ['sometimes', 'required', 'string', new InboxPlainText, 'max:'.TemplateRenderer::BODY_MAX],
            'is_active' => ['sometimes', 'required', 'boolean'],
            'criticality' => ['sometimes', 'required', 'string', Rule::in([NotificationEvent::NORMAL, NotificationEvent::CRITICAL])],
            'role_ids' => ['sometimes', 'array', 'max:20'],
            'role_ids.*' => ['integer', 'distinct', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_version' => 'versión',
            'title' => 'título',
            'body' => 'cuerpo',
            'is_active' => 'activo',
            'criticality' => 'criticidad',
            'role_ids' => 'roles',
        ];
    }
}
