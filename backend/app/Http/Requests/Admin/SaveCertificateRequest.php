<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Policies\CertificatePolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 021 (T018; contracts §3, FR-005): `PUT certificates/{uuid}` con
 * `{expected_version, items: [{id, disposal_method, treated_from,
 * treated_until}]}`. Sin `certificates.manage`, 403 antes de validar. Las
 * fechas como `YYYY-MM-DD` (pueden quedar vacías en el borrador); el rango y
 * la fecha de recepción los valida `CertificateService` (errores
 * `items.N.campo`). La visibilidad (404), quién puede (403) y el estado (422
 * `NOT_DRAFT`), el controlador y el servicio.
 */
class SaveCertificateRequest extends FormRequest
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
            'items' => ['present', 'array', 'max:500'],
            'items.*' => ['array:id,disposal_method,treated_from,treated_until'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.disposal_method' => ['sometimes', 'nullable', 'string', 'max:500'],
            'items.*.treated_from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'items.*.treated_until' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'expected_version' => 'versión',
            'items.*.disposal_method' => 'método de disposición',
            'items.*.treated_from' => 'tratado desde',
            'items.*.treated_until' => 'tratado hasta',
        ];
    }
}
