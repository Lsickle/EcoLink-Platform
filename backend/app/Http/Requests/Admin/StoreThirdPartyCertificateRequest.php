<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Concerns\FailsAuthorizationInSpanish;
use App\Policies\CertificatePolicy;
use App\Services\PdfDocumentRenderer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;

/**
 * Spec 021 (T039; contracts §8; FR-026, FR-027): subir el certificado del
 * tercero (multipart). Sin `certificates.manage`, 403 antes de validar.
 *
 *   - `file`: PDF por su tipo REAL (`mimes`/`mimetypes` miran el contenido
 *     con fileinfo, no el nombre), hasta 10 MB;
 *   - `external_issued_on`: fecha, no posterior a hoy en Colombia;
 *   - `replacement_reason`: opcional aquí; si ya hay uno vigente, el
 *     servicio lo exige (422 `REASON_REQUIRED`). Hasta 2000 caracteres.
 */
class StoreThirdPartyCertificateRequest extends FormRequest
{
    use FailsAuthorizationInSpanish;

    public const MAX_FILE_KB = 10240;

    public function authorize(): bool
    {
        return $this->user()?->hasPermission(CertificatePolicy::MANAGE_PERMISSION) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $today = Carbon::now(PdfDocumentRenderer::DISPLAY_TIMEZONE)->toDateString();

        return [
            'external_gestor_organization_id' => ['required', 'integer', 'min:1'],
            'file' => ['required', 'file', 'max:'.self::MAX_FILE_KB, 'mimes:pdf', 'mimetypes:application/pdf'],
            'external_certificate_number' => ['required', 'string', 'max:100'],
            'external_issued_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today],
            'external_gestor_name' => ['required', 'string', 'max:255'],
            'replacement_reason' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'external_gestor_organization_id' => 'gestor externo',
            'file' => 'archivo',
            'external_certificate_number' => 'número del certificado',
            'external_issued_on' => 'fecha de emisión',
            'external_gestor_name' => 'nombre del gestor externo',
            'replacement_reason' => 'motivo del reemplazo',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.mimes' => 'El archivo debe ser un PDF.',
            'file.mimetypes' => 'El archivo debe ser un PDF.',
            'file.max' => 'El archivo no puede superar 10 MB.',
            'external_issued_on.before_or_equal' => 'La fecha de emisión no puede ser futura.',
        ];
    }
}
