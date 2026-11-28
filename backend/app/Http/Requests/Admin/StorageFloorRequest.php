<?php

namespace App\Http\Requests\Admin;

use App\Policies\StorageLayoutPolicy;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Spec 026 (contracts §2, FR-001, FR-010): crear (`POST
 * branches/{branch}/storage-floors`) o renombrar y reordenar (`PUT
 * storage-floors/{floor}`, con `expected_version`) un piso. Sin
 * `storage_areas.manage`, 403 antes de validar; la visibilidad (404) la
 * decide el controlador.
 */
class StorageFloorRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasPermission(StorageLayoutPolicy::MANAGE_PERMISSION) === true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        $updating = $this->isMethod('PUT');

        return [
            'name' => ['required', 'string', 'max:100'],
            'sort_order' => [$updating ? 'required' : 'sometimes', 'integer', 'min:0', 'max:10000'],
            'expected_version' => [$updating ? 'required' : 'prohibited', 'integer', 'min:1'],
        ];
    }
}
