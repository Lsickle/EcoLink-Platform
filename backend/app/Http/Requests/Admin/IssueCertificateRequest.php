<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Http\Requests\StoreManifestLoadSignatureRequest;
use App\Policies\CertificatePolicy;
use App\Services\SignatureImageValidator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Spec 021 (T018; contracts §4, FR-007): `POST certificates/{uuid}/issue`
 * con `{expected_version, signature, signer_name, signer_document_type,
 * signer_document_number}`. Sin `certificates.manage`, 403 antes de validar.
 * El tipo de documento es uno de los del firmante de los manifiestos
 * (`MANIFEST_SIGNER_DOCUMENT_TYPES` del frontend =
 * `StoreManifestLoadSignatureRequest::DOCUMENT_TYPES`). La imagen la valida
 * `SignatureImageValidator` en el servicio (422 `INVALID_SIGNATURE`).
 */
class IssueCertificateRequest extends FormRequest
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
            'signature' => ['required', 'string', 'max:'.SignatureImageValidator::MAX_DATA_URI_LENGTH],
            'signer_name' => ['required', 'string', 'max:200'],
            'signer_document_type' => ['required', 'string', Rule::in(StoreManifestLoadSignatureRequest::DOCUMENT_TYPES)],
            'signer_document_number' => ['required', 'string', 'max:50', 'regex:/^[A-Za-z0-9.\-]+$/'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_version' => 'versión',
            'signature' => 'firma',
            'signer_name' => 'nombre del firmante',
            'signer_document_type' => 'tipo de documento',
            'signer_document_number' => 'número de documento',
        ];
    }
}
