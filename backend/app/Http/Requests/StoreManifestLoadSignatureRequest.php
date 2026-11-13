<?php

namespace App\Http\Requests;

use App\Models\ManifestLoad;
use App\Models\ManifestLoadSignature;
use App\Services\SignatureImageValidator;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Spec 013 (contracts "POST /manifest-loads/{id}/signatures"; FR-006, FR-007,
 * research R3.3). El encargado llega con `person_id` (contacto registrado o,
 * en la firma remota, la persona del propio usuario) o con nombre, tipo y
 * número de documento libres. El conductor solo trae el trazo: su nombre y
 * documento salen de su ficha. `capture_mode` NO se acepta: lo fija el
 * servidor por la organización del actor (P9). La autorización por rol vive
 * en `ManifestLoadPolicy::recordSignature()` (el servicio la aplica antes que
 * todo lo demás).
 *
 * `signer_document_type`: lista cerrada (decisión del usuario 2026-11-10), sin
 * tabla de catálogo.
 */
class StoreManifestLoadSignatureRequest extends FormRequest
{
    /** Tipos de documento del firmante (decisión del usuario 2026-11-10). */
    public const DOCUMENT_TYPES = ['CC', 'CE', 'TI', 'PA', 'PEP', 'PPT', 'NIT'];

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $isRepresentative = $this->input('role') === ManifestLoadSignature::ROLE_REPRESENTATIVE;
        $manifest = $this->route('manifestLoad');

        // Quinta ronda (decisión del usuario): la firma remota es solo a nombre
        // propio. Nombre y documento salen de la persona del usuario; lo que
        // llegue a mano se IGNORA (`exclude`) y `person_id` es opcional (si
        // llega, debe ser la persona del usuario: lo valida el servicio).
        if ($isRepresentative && $manifest instanceof ManifestLoad && $this->user() !== null
            && $manifest->captureModeFor($this->user(), ManifestLoadSignature::ROLE_REPRESENTATIVE) === ManifestLoadSignature::CAPTURE_REMOTE) {
            return [
                'role' => ['required', 'string', Rule::in(ManifestLoadSignature::ROLES)],
                'expected_version' => ['required', 'integer', 'min:1'],
                'signature_png' => ['required', 'string', 'max:'.SignatureImageValidator::MAX_DATA_URI_LENGTH],
                'content_hash' => ['sometimes', 'nullable', 'string', 'size:64'],
                'person_id' => ['nullable', 'integer'],
                'signer_name' => ['exclude'],
                'signer_document_type' => ['exclude'],
                'signer_document_number' => ['exclude'],
            ];
        }

        return [
            'role' => ['required', 'string', Rule::in(ManifestLoadSignature::ROLES)],
            'expected_version' => ['required', 'integer', 'min:1'],
            'signature_png' => ['required', 'string', 'max:'.SignatureImageValidator::MAX_DATA_URI_LENGTH],
            'content_hash' => ['sometimes', 'nullable', 'string', 'size:64'],
            'person_id' => $isRepresentative ? ['nullable', 'integer', 'required_without_all:signer_name,signer_document_type,signer_document_number'] : ['exclude'],
            'signer_name' => $isRepresentative ? ['nullable', 'string', 'min:3', 'max:200', 'required_without:person_id', 'prohibits:person_id'] : ['exclude'],
            'signer_document_type' => $isRepresentative ? ['nullable', 'string', Rule::in(self::DOCUMENT_TYPES), 'required_without:person_id'] : ['exclude'],
            'signer_document_number' => $isRepresentative ? ['nullable', 'string', 'min:3', 'max:20', 'regex:/^[A-Za-z0-9]+$/', 'required_without:person_id'] : ['exclude'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'signature_png.required' => 'Dibuje la firma dentro del recuadro.',
            'signature_png.max' => 'La imagen de la firma es demasiado grande.',
            'person_id.required_without_all' => 'Elija el contacto del Generador o escriba el nombre y el documento de quien firma.',
            'signer_name.required_without' => 'Escriba el nombre de quien firma.',
            'signer_name.prohibits' => 'Elija un contacto o escriba los datos, no ambos.',
            'signer_document_type.in' => 'El tipo de documento debe ser CC, CE, TI, PA, PEP, PPT o NIT.',
            'signer_document_type.required_without' => 'Indique el tipo de documento de quien firma.',
            'signer_document_number.required_without' => 'Escriba el número de documento de quien firma.',
            'signer_document_number.regex' => 'El número de documento solo admite letras y números, sin espacios.',
        ];
    }
}
