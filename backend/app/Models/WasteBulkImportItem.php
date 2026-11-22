<?php

namespace App\Models;

use Database\Factories\WasteBulkImportItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Spec 018 (data-model, research R1, FR-006): resultado de una fila válida de
 * una carga masiva de Residuos. UNIQUE (carga, row_index): una fila nunca se
 * registra dos veces al reanudar.
 *
 * `waste_name`, `waste_code`, `branch_name` (NULL = "Todas las sedes") y
 * `waste_danger_name` son copias tomadas al crear el residuo. Solo tiene
 * `created_at`.
 */
#[Fillable([
    'waste_bulk_import_id', 'row_index', 'excel_row', 'outcome', 'waste_id',
    'waste_name', 'waste_code', 'branch_name', 'waste_danger_name', 'error_message',
])]
class WasteBulkImportItem extends Model
{
    /** @use HasFactory<WasteBulkImportItemFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    public const OUTCOME_CREATED = 'CREATED';

    public const OUTCOME_ERROR = 'ERROR';

    protected function casts(): array
    {
        return [
            'row_index' => 'integer',
            'excel_row' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<WasteBulkImport, $this>
     */
    public function bulkImport(): BelongsTo
    {
        return $this->belongsTo(WasteBulkImport::class, 'waste_bulk_import_id');
    }

    /**
     * @return BelongsTo<Waste, $this>
     */
    public function waste(): BelongsTo
    {
        return $this->belongsTo(Waste::class);
    }
}
