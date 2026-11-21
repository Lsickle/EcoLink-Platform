<?php

namespace App\Http\Requests\Admin;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 001 (FR-023, contrato `PUT …/items/{row}/invited-email`): correo nuevo
 * del administrador invitado. Aquí solo el formato; que esté libre (FR-013,
 * con el mensaje único de FR-014) lo valida el controller dentro de la
 * transacción. La autorización (404/403) también es del controller, para
 * responder a una carga ajena igual que a una inexistente.
 */
class CorrectInvitedEmailRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => trim($this->input('email'))]);
        }
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'Escribe el correo nuevo del administrador.',
            'email.email' => 'Escribe un correo válido.',
        ];
    }
}
