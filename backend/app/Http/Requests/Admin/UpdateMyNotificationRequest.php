<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Spec 022 (contracts §3, FR-011): `read` y/o `archived`, booleanos. Cuerpo
 * vacío o con otras claves: 422. Lo propio del usuario lo resuelve el
 * controlador por `InboxQuery` (404 idéntico), no la autorización.
 */
class UpdateMyNotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'read' => ['sometimes', 'boolean'],
            'archived' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'read' => 'leída',
            'archived' => 'archivada',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (! $this->has('read') && ! $this->has('archived')) {
                    $validator->errors()->add('read', 'Indique si la notificación queda leída o archivada.');
                }

                if (array_diff(array_keys($this->all()), ['read', 'archived']) !== []) {
                    $validator->errors()->add('read', 'Solo se puede cambiar si está leída o archivada.');
                }
            },
        ];
    }
}
