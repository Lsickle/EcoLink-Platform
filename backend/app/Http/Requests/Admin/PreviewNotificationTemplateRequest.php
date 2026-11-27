<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\AuthorizesNotificationEvent;
use App\Rules\InboxPlainText;
use App\Services\Notifications\TemplateRenderer;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 023 (contracts §4 y §5; FR-007): texto (aún sin guardar) para la
 * vista previa (`preview`, basta `.read`: no muta nada) o la notificación
 * de prueba (`test`, exige `.manage`; sin texto usa el vigente).
 */
class PreviewNotificationTemplateRequest extends FormRequest
{
    use AuthorizesNotificationEvent;

    protected function notificationEventAbility(): string
    {
        return $this->routeIs('admin.notification-events.preview') ? 'view' : 'manage';
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $presence = $this->routeIs('admin.notification-events.preview') ? 'required' : 'sometimes';

        return [
            'title' => [$presence, 'required', 'string', new InboxPlainText, 'max:'.TemplateRenderer::TITLE_MAX],
            'body' => [$presence, 'required', 'string', new InboxPlainText, 'max:'.TemplateRenderer::BODY_MAX],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['title' => 'título', 'body' => 'cuerpo'];
    }
}
