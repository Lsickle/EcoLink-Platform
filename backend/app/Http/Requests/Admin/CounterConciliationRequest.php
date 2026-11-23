<?php

namespace App\Http\Requests\Admin;

use App\Policies\ConciliationPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 019 (contracts §6, T014): `POST conciliations/{uuid}/counter`
 * (multipart). Sin `conciliations.manage`, 403 antes de validar (FR-015).
 * La visibilidad (404), la parte y el turno los resuelven el controlador y
 * `ConciliationService`.
 */
class CounterConciliationRequest extends FormRequest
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
            'proposal_uuid' => ['required', 'uuid'],
            ...ConciliationProposalRules::rules(),
        ];
    }
}
