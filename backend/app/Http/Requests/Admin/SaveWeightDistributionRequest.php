<?php

namespace App\Http\Requests\Admin;

use App\Policies\WeightDistributionPolicy;
use App\Services\WeightDistribution\WeightDistributionService;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 020 (US1, T016; contracts §3, FR-007, FR-008): `PUT
 * weight-distributions/{uuid}`. Sin `weight_distributions.manage`, 403 antes
 * de validar. Cada celda: kg no negativo con hasta 3 decimales, o `null`
 * (celda vacía del borrador); el error va en `cells.{llave}`. Que estén todas
 * las llaves habilitadas y ninguna más lo verifica `WeightDistributionService`
 * (`UNKNOWN_CELL`, `MISSING_CELL`); la visibilidad (404) y la gestión (403),
 * el controlador.
 */
class SaveWeightDistributionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(WeightDistributionPolicy::MANAGE_PERMISSION) === true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'cells' => ['present', 'array'],
            'cells.*' => ['nullable', function (string $attribute, mixed $value, Closure $fail) {
                $error = WeightDistributionService::cellError($value);

                if ($error !== null) {
                    $fail($error);
                }
            }],
        ];
    }
}
