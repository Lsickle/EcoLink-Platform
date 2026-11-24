<?php

namespace App\Http\Requests\Admin;

use App\Policies\WeightDistributionPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 020 (US2, T033; contracts §6): `POST weight-distributions/{uuid}/import`
 * (multipart `file`). Sin `weight_distributions.manage`, 403 antes de validar.
 * Tamaño, tipo, zip bomb y topes los valida `WeightDistributionImporter`, que
 * responde `INVALID_FILE` con código (no el 422 genérico de Laravel); la
 * visibilidad (404) y la gestión (403), el controlador.
 */
class ImportWeightDistributionRequest extends FormRequest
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
            'file' => ['required', 'file'],
        ];
    }
}
