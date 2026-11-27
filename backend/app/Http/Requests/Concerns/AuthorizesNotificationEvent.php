<?php

namespace App\Http\Requests\Concerns;

use App\Models\NotificationEvent;
use Illuminate\Support\Facades\Gate;

/**
 * Spec 023 (research R8, FR-016): el aviso de la ruta (`{code}`) y la
 * autorización de la policy ANTES de validar el cuerpo. Un aviso
 * inexistente y un actor sin acceso responden el mismo 404, así que quien
 * no es staff nunca ve un 422 que delate la ruta.
 */
trait AuthorizesNotificationEvent
{
    private ?NotificationEvent $resolvedNotificationEvent = null;

    abstract protected function notificationEventAbility(): string;

    public function authorize(): bool
    {
        $event = $this->notificationEvent();

        return $event !== null && Gate::forUser($this->user())->allows($this->notificationEventAbility(), $event);
    }

    public function notificationEvent(): ?NotificationEvent
    {
        return $this->resolvedNotificationEvent ??= NotificationEvent::query()->where('code', (string) $this->route('code'))->first();
    }

    protected function failedAuthorization(): never
    {
        abort(404, NotificationEvent::NOT_FOUND_MESSAGE);
    }
}
