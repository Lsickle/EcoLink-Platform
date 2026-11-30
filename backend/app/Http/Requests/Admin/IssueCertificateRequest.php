<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Models\CertificateSignature;
use App\Policies\CertificatePolicy;
use App\Services\SignatureImageValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Spec 029 (contracts; FR-001 a FR-003; Clarifications 14 y 15): `POST
 * certificates/{uuid}/issue` con `{expected_version, slot, signature,
 * content_hash}` (`content_hash`: la huella del detalle, obligatoria): firma
 * una casilla (la última emite). Sin ninguno de los permisos de firma por
 * casilla, 403 antes de validar; el de la casilla lo exige después
 * `CertificatePolicy::signSlot()`. El nombre y el documento del firmante
 * salen de la persona del usuario, en el servidor: si el cuerpo trae
 * `signer_name`, `signer_document_type` o `signer_document_number`, se
 * ignoran (no se validan ni se usan). La imagen la valida
 * `SignatureImageValidator` en el servicio (422 `INVALID_SIGNATURE`).
 */
class IssueCertificateRequest extends FormRequest
{
    use FailsAuthorizationInSpanish;

    public function authorize(): bool
    {
        // Spec 029 (FR-001): alguno de los permisos de firma por casilla.
        $user = $this->user();

        return $user !== null && collect(CertificatePolicy::SLOT_PERMISSIONS)->contains(fn (string $permission) => $user->hasPermission($permission));
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            // Spec 029: la casilla que se firma.
            'slot' => ['required', 'string', Rule::in(array_keys(CertificateSignature::SLOTS))],
            'signature' => ['required', 'string', 'max:'.SignatureImageValidator::MAX_DATA_URI_LENGTH],
            // Spec 029 (Clarification 14, N1): la huella del detalle que vio el firmante.
            'content_hash' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_version' => 'versión',
            'slot' => 'casilla',
            'signature' => 'firma',
            'content_hash' => 'huella del contenido',
        ];
    }
}
