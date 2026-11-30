<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Policies\CertificatePolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 021 (T026; contracts §6, FR-014, FR-015): `POST certificates/{uuid}/
 * retain | request-correction | answer-correction` con `{expected_version,
 * note}`. Sin `certificates.manage` (o, para responder la corrección,
 * sin un permiso de firma, spec 029 Clarification 12), 403 antes de validar. La nota es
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
        $user = $this->user();

        if ($user === null) {
            return false;
        }

        // Spec 029 (Clarification 12): responder una corrección lo hace quien puede firmar alguna casilla.
        if ($this->routeIs('admin.certificates.answer-correction')) {
            return collect(CertificatePolicy::SLOT_PERMISSIONS)->contains(fn (string $permission) => $user->hasPermission($permission));
        }

        return $user->hasPermission(CertificatePolicy::MANAGE_PERMISSION);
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
