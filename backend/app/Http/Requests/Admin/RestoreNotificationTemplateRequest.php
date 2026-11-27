<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\AuthorizesNotificationEvent;
use Illuminate\Foundation\Http\FormRequest;

/** Spec 023 (contracts §7, FR-013, FR-015): `POST …/versions/{version}/restore` con `{expected_version}`. */
class RestoreNotificationTemplateRequest extends FormRequest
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
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['expected_version' => 'versión'];
    }
}
