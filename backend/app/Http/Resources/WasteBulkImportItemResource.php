<?php

namespace App\Http\Resources;

use App\Models\WasteBulkImportItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Spec 018 (contrato, `items` del recurso `WasteBulkImport`; FR-006): un
 * residuo creado por la carga, con los campos del `wastes[]` de la carga
 * síncrona (`id` pasa a ser `waste_id`). `branch_name` null = "Todas las
 * sedes". Los datos son copias tomadas al crear el residuo.
 *
 * @mixin WasteBulkImportItem
 */
class WasteBulkImportItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'row' => $this->excel_row,
            'waste_id' => $this->waste_id,
            'name' => $this->waste_name,
            'code' => $this->waste_code,
            'branch_name' => $this->branch_name,
            'waste_danger_name' => $this->waste_danger_name,
        ];
    }
}
