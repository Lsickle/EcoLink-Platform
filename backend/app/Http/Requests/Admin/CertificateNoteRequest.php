<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Policies\CertificatePolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 021 (T026; contracts §6, FR-014, FR-015): `POST certificates/{uuid}/
 * retain | request-correction | answer-correction` con `{expected_version,
 * note}`. Sin `certificates.manage`, 403 antes de validar. La nota es
 * obligatoria, de 1 a 2000 caracteres (una nota en blanco llega como null por
 * `TrimStrings`/`ConvertEmptyStringsToNull` y falla `required`). Puede traer
 * datos personales: vive solo en `certificate_delivery_events`, nunca en la
 * auditoría ni en los correos (Clarification 28).
 */
class CertificateNoteRequest extends FormRequest
{
    use FailsAuthorizationInSpanish;

    public function authorize(): bool
    {
        return $this->user()?->hasPermission(CertificatePolicy::MANAGE_PERMISSION) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'note' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_version' => 'versión',
            'note' => 'nota',
        ];
    }
}
