<?php

namespace App\Http\Requests\Admin;

use App\Models\BranchLocation;
use App\Models\StorageArea;
use App\Policies\StorageLayoutPolicy;
use App\Services\Storage\StorageGeometry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Spec 026 (contracts §3 y §4; FR-002 a FR-004): crear un área (`POST
 * storage-floors/{floor}/areas`) o guardarla completa (`PUT
 * storage-areas/{area}`). Sin `storage_areas.manage`, 403 antes de validar.
 *
 * Aquí solo los tipos, estrictos (`integer:strict`, /code-review 026
 * hallazgo 1): "70" o 20.5 son errores del campo, no de negocio. Que las
 * medidas sean coherentes por forma, y el árbol de cortes, lo decide `StorageLayoutService` con
 * `StorageGeometry` (422 `INVALID_GEOMETRY`); los umbrales, también el
 * servicio (422 `INVALID_THRESHOLDS`). Así esos errores llevan su `code`.
 *
 * Revisión de seguridad 026 (R4): antes de que Laravel expanda las reglas
 * `spaces.*`, se rechazan una lista de más de 100 espacios y `spaces`,
 * `layout` o `points` de otro tipo, para no validar miles de entradas.
 */
class StorageAreaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(StorageLayoutPolicy::MANAGE_PERMISSION) === true;
    }

    protected function prepareForValidation(): void
    {
        // Corre antes de `authorize()`: sin el permiso se deja seguir para que responda 403.
        if (! $this->authorize()) {
            return;
        }

        $errors = [];
        $spaces = $this->input('spaces');

        if ($this->has('spaces') && (! is_array($spaces) || ! array_is_list($spaces))) {
            $errors['spaces'] = 'Los espacios deben enviarse como una lista.';
        } elseif (is_array($spaces) && count($spaces) > StorageGeometry::MAX_SPACES_PER_AREA) {
            $errors['spaces'] = 'Un área no puede tener más de '.StorageGeometry::MAX_SPACES_PER_AREA.' espacios.';
        }

        $layout = $this->input('layout');

        if ($layout !== null && (! is_array($layout) || array_is_list($layout))) {
            $errors['layout'] = 'El árbol de divisiones debe ser un objeto.';
        }

        $points = $this->input('points');

        if ($points !== null && (! is_array($points) || ! array_is_list($points))) {
            $errors['points'] = 'Los vértices deben enviarse como una lista.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $geometry = [
            'x' => ['required', 'integer:strict'],
            'y' => ['required', 'integer:strict'],
            'length' => ['nullable', 'integer:strict'],
            'width' => ['nullable', 'integer:strict'],
            'radius_x' => ['nullable', 'integer:strict'],
            'radius_y' => ['nullable', 'integer:strict'],
            'points' => ['nullable', 'array'],
        ];

        $space = [
            'height_m' => ['required', 'integer:strict', 'min:1', 'max:'.StorageGeometry::MAX_SIZE_M],
            'max_capacity' => ['required', 'numeric', 'gt:0', 'max:99999999999', 'decimal:0,3'],
            'capacity_unit' => ['required', 'string', Rule::in(BranchLocation::UNITS)],
            'warn_pct' => ['required', 'integer:strict'],
            'crit_pct' => ['required', 'integer:strict'],
        ];

        if ($this->isMethod('POST')) {
            return [
                'name' => ['required', 'string', 'max:150'],
                'shape' => ['required', 'string', Rule::in(StorageArea::SHAPES)],
                ...$geometry,
                ...$space,
            ];
        }

        return [
            'expected_version' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:150'],
            ...$geometry,
            'layout' => ['nullable', 'array'],
            'spaces' => ['required', 'array', 'min:1', 'max:'.StorageGeometry::MAX_SPACES_PER_AREA],
            'spaces.*' => ['array'],
            'spaces.*.id' => ['nullable', 'integer', 'min:1'],
            'spaces.*.key' => ['nullable', 'string', 'max:40'],
            'spaces.*.name' => ['required', 'string', 'max:150'],
            ...collect($space)->mapWithKeys(fn (array $rules, string $field) => ["spaces.*.{$field}" => $rules])->all(),
        ];
    }
}
