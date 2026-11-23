<?php

namespace App\Http\Requests\Admin;

use App\Policies\ConciliationPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 019 (contracts §3, T014): `POST conciliations` (multipart). Sin
 * `conciliations.manage`, 403 antes de validar (FR-015). La parte, el modo,
 * el staff y la organización activa los decide `ConciliationPolicy` en el
 * controlador, después de resolver el grupo con el 404 idéntico (FR-016):
 * por eso `unload_reception_group_id` no lleva `exists`.
 *
 * `evidence[]` admite de 0 a 5 aquí; el mínimo de 1 en una sola parte
 * (FR-011, 422 `EVIDENCE_REQUIRED`) lo aplica `ConciliationService::open()`,
 * porque depende del modo y el modo exige resolver el grupo después del 404
 * y del 403 (el staff recibe 403 antes que el 422).
 */
class StoreConciliationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(ConciliationPolicy::MANAGE_PERMISSION) === true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'unload_reception_group_id' => ['required', 'integer', 'min:1'],
            ...ConciliationProposalRules::rules(),
        ];
    }
}
