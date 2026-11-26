<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Policies\CertificatePolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 021 (T033; contracts §7; FR-020, RN-133): `POST certificates/{uuid}/
 * revoke` con `{expected_version, reason}`. Sin `certificates.revoke`, 403
 * antes de validar. El motivo es obligatorio, de 1 a 2000 caracteres (en
 * blanco llega como null por `TrimStrings`/`ConvertEmptyStringsToNull`).
 * Puede traer datos personales: vive solo en `certificates.revocation_reason`,
 * nunca en la auditoría ni en lo que ve el generador (Clarification 28).
 */
class RevokeCertificateRequest extends FormRequest
{
    use FailsAuthorizationInSpanish;

    public function authorize(): bool
    {
        return $this->user()?->hasPermission(CertificatePolicy::REVOKE_PERMISSION) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_version' => 'versión',
            'reason' => 'motivo',
        ];
    }
}
