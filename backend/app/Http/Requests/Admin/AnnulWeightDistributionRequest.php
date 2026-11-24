<?php

namespace App\Http\Requests\Admin;

use App\Policies\WeightDistributionPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 020 (US5, T055; contracts §4b, FR-025, Clarification 21):
 * `POST weight-distributions/{uuid}/annul` con `{expected_version, reason}`.
 * Sin `weight_distributions.annul`, 403 antes de validar. El motivo es
 * obligatorio, de 1 a 2000 caracteres (un motivo en blanco llega como null por
 * `TrimStrings`/`ConvertEmptyStringsToNull` y falla `required`); el error va en
 * `errors.reason`. La visibilidad (404), quién puede (403) y el estado (422 con
 * código), el controlador y el servicio.
 */
class AnnulWeightDistributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(WeightDistributionPolicy::ANNUL_PERMISSION) === true;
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
